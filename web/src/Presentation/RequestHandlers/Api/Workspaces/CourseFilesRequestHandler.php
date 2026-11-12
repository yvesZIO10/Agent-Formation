<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Response;
use Learning\Application\CourseFileRefused;
use Learning\Application\CourseFiles;
use Learning\Domain\Entities\CourseFileEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The files of the courses (lot 6, palier 1): announced, sent piece by piece
 * through the platform, put together, read back, removed. For who builds the
 * courses: a learner reads the file of a published lesson in its own space
 * (palier 2). What is read back is served under the address of the platform,
 * never by a link of the storage.
 */
#[Route(path: '/[uuid:id]/course-files', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/course-files/[uuid:zid]/parts/[i:part]', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/course-files/[uuid:zid]/complete', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/course-files/[uuid:zid]/content', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/course-files/[uuid:zid]', method: RequestMethod::DELETE)]
class CourseFilesRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CourseFiles $files,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        try {
            if ($request->getAttribute('zid') === null) {
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $body = is_array($body) ? $body : [];

                return new JsonResponse(['data' => $this->files->start(
                    $workspace,
                    $user,
                    is_string($body['kind'] ?? null) ? $body['kind'] : '',
                    is_string($body['name'] ?? null) ? $body['name'] : '',
                    $body['size'] ?? null,
                    $body['duration_ms'] ?? null,
                )], StatusCode::CREATED);
            }

            $file = $this->files->find($request->getAttribute('zid'), $workspace) ?? throw new NotFoundException(param: 'zid');

            if ($request->getAttribute('part') !== null) {
                $this->files->part($file, (int) $request->getAttribute('part'), (string) $request->getBody());

                return new EmptyResponse();
            }
            if (str_ends_with($path, '/complete')) {
                return new JsonResponse(['data' => $this->files->complete($file)]);
            }
            if ($method === RequestMethod::DELETE->value) {
                if ($this->files->isUsed($file)) {
                    throw new InvalidArgumentException('This file is in a lesson: remove the lesson, or replace its file.');
                }
                $this->files->remove($file);

                return new EmptyResponse();
            }

            return $this->content($file, $request);
        } catch (CourseFileRefused $full) {
            throw new HttpException(message: $full->getMessage(), statusCode: StatusCode::CONFLICT, errorCode: 'storage_full');
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_file',
            );
        }
    }

    /**
     * The bytes of a file, whole or the range a player asks for. An audio and
     * a PDF are shown in the page; anything else is a download, shut in a
     * sandbox should a browser open it all the same.
     */
    private function content(CourseFileEntity $file, ServerRequestInterface $request): ResponseInterface
    {
        if (!$file->isReady()) {
            throw new NotFoundException(param: 'zid');
        }
        $range = $request->getHeaderLine('Range');
        $range = preg_match('/^bytes=\d*-\d*$/', $range) === 1 && $range !== 'bytes=-' ? $range : null;
        $object = $this->files->read($file, $range);
        if ($object === null) {
            throw new HttpException(message: 'No such range.', statusCode: StatusCode::from(416));
        }

        $inline = $file->getKind() !== CourseFileEntity::ATTACHMENT && !isset($request->getQueryParams()['download']);
        $name = rawurlencode($file->getName());
        $headers = [
            'Content-Type' => $file->getKind() === CourseFileEntity::ATTACHMENT ? 'application/octet-stream' : (string) $file->getMime(),
            'Content-Length' => (string) $object['length'],
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''$name",
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            // A file of a course runs nothing and calls nothing; only this site may frame it.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'" . ($inline ? '' : '; sandbox'),
        ];
        if ($object['range'] !== null) {
            $headers['Content-Range'] = $object['range'];
        }

        return new Response($object['body'], $object['range'] !== null ? 206 : 200, $headers);
    }
}
