<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\CourseFileRefused;
use Learning\Application\Catalogue;
use Learning\Application\CourseFiles;
use Learning\Application\CourseVideos;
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
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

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
#[Route(path: '/[uuid:id]/course-files/[uuid:zid]/hls/[:name]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/course-files/[uuid:zid]/key', method: RequestMethod::GET)]
class CourseFilesRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    use ServesCourseFiles;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private CourseFiles $files,
        private CourseVideos $videos,
        private Catalogue $catalogue,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();

        // Reading a file is open to a learner, through a lesson they may follow; the rest is for creators.
        $reads = $method === RequestMethod::GET->value;
        $workspace = $reads
            ? $this->ac->getLearningWorkspace($user, $request->getAttribute('id'))
            : $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        // A buyer of the market place, with no role in the company, reads as a learner (lot 6, palier 6, PR 3).
        if ($reads && in_array($this->ac->roleOf($user, $workspace), [null, WorkspaceMembershipRole::LEARNER], true)) {
            $file = $this->files->find($request->getAttribute('zid'), $workspace);
            if ($file === null || !$this->catalogue->shows($file, $user)) {
                throw new NotFoundException(param: 'zid');
            }
            $away = $file->getKind() === CourseFileEntity::ATTACHMENT || isset($request->getQueryParams()['download']);
            if ($away && !$this->catalogue->downloadable($file, $user)) {
                throw new HttpException(message: 'This file is read in the page only.', statusCode: StatusCode::FORBIDDEN, errorCode: 'not_downloadable');
            }
        }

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
            if ($request->getAttribute('name') !== null || str_ends_with($path, '/key')) {
                return $this->stream($file, $request);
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
}
