<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Services\WatchOverviewAction;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\Services\WatchFeatureGate;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
final class ListWatchesRequestHandler extends WatchesApi implements RequestHandlerInterface
{
    private const DEFAULT_LIMIT = 50;

    public function __construct(
        private WatchFeatureGate $feature,
        private WatchOverviewAction $overview,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled(
            $request->getAttribute(WorkspaceEntity::class),
        );

        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $user = $request->getAttribute(UserEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $this->denyUnlessWorkFolderGranted(
            Permission::WORK_FOLDER_READ,
            $request,
            $workspace,
        );

        return $this->overview->respond(
            $request,
            $workspace,
            $user,
            $this->pagination($request, self::DEFAULT_LIMIT),
        );
    }
}
