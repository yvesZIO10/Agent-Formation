<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\Tools\MemoryTool;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Creator UI panel for the persistent workspace memory (`/memories/...`) used by Claude across threads.
 */
#[Route(path: '/[uuid:id]/memories', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/memories', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/memories', method: RequestMethod::DELETE)]
class WorkspaceMemoriesRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private MemoryTool $memory,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $method = $request->getMethod();

        try {
            if ($method === RequestMethod::GET->value) {
                $path = trim((string) ($request->getQueryParams()['path'] ?? ''));
                if ($path !== '') {
                    $content = $this->memory->readWorkspaceFile($workspace, $path);
                    if ($content === null) {
                        throw new NotFoundException(param: 'path');
                    }

                    return new JsonResponse(['path' => $path, 'content' => $content]);
                }

                return new JsonResponse(['data' => $this->memory->listWorkspaceFiles($workspace)]);
            }

            $body = $this->payload($request);
            if ($method === RequestMethod::PUT->value) {
                $path = trim((string) ($body['path'] ?? ''));
                $content = (string) ($body['content'] ?? '');
                if ($path !== '' && !str_starts_with($path, '/memories/')) {
                    $path = '/memories/' . ltrim($path, '/');
                }
                $saved = $this->memory->writeWorkspaceFile($workspace, $path, $content);

                return new JsonResponse(['data' => $saved], StatusCode::OK);
            }

            $path = trim((string) ($request->getQueryParams()['path'] ?? ($body['path'] ?? '')));
            if ($path === '' || !$this->memory->deleteWorkspaceFile($workspace, $path)) {
                throw new NotFoundException(param: 'path');
            }

            return new EmptyResponse();
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_memory',
            );
        }
    }
}
