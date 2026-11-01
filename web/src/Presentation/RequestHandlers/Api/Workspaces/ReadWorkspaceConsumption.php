<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\CreditConsumption;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\ConsumptionResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * What the workspace spent over a period, by member and by kind (t29), for its owner and the admins. What no element
 * accounts for (inline AI, PromptKit assistant, trainings, creations deleted for good) is « unattributed », so the
 * lines add up to what the workspace recorded.
 */
#[Route(path: '/[uuid:wid]/consumption', method: RequestMethod::GET)]
final class ReadWorkspaceConsumption extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $workspaceAccessControl,
        private CreditConsumption $consumption,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->workspaceAccessControl->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, (string) $request->getAttribute('wid'));
        if (!ConsumptionResource::seesMembers($workspace, $user)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $period = (string) ($request->getQueryParams()['period'] ?? 'month');
        [$from, $to] = CreditConsumption::period($period);
        $entries = $this->consumption->entries((string) $workspace->getId(), $from, $to);
        if (($request->getQueryParams()['format'] ?? '') === 'csv') {
            return ConsumptionResource::csv($entries, $workspace, true, $this->consumption->folderNames((string) $workspace->getId()), (string) $user->getId());
        }
        $report = ConsumptionResource::build($entries, $period, $workspace, true, (string) $user->getId());
        $report['workspace_total'] = round($this->consumption->workspaceTotal((string) $workspace->getId(), $from, $to), 2);
        $report['unattributed'] = round(max(0, $report['workspace_total'] - $report['total']), 2);

        return new JsonResponse($report);
    }
}
