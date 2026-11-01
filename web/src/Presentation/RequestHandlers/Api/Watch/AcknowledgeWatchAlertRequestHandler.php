<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WatchAlertResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:alert_id]/acknowledge', method: RequestMethod::POST)]
final class AcknowledgeWatchAlertRequestHandler extends WatchAlertsApi implements RequestHandlerInterface
{
    public function __construct(private WatchFeatureGate $feature, private WatchAlertRepositoryInterface $alerts)
    {
    }
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $alert = $this->findAlert($request, $this->alerts, Permission::WORK_FOLDER_EDIT)->acknowledge();
        $this->alerts->flush();
        return new JsonResponse(new WatchAlertResource($alert));
    }
}
