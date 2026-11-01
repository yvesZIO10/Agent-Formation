<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\WatchReadMarker;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Stamps the moment the signed in user caught up with a watch, so the interface
 * can answer "what is new since your last visit" — the one thing a stateless
 * answer engine cannot do.
 */
#[Route(path: '/[uuid:watch_id]/read', method: RequestMethod::POST)]
final class MarkWatchReadRequestHandler extends WatchesApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private WatchRepositoryInterface $watches,
        private WatchReadMarker $readMarker,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));

        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $watch = $this->findWatch($request, $this->watches, Permission::WORK_FOLDER_READ);
        return new JsonResponse($this->readMarker->mark($user, $watch));
    }
}
