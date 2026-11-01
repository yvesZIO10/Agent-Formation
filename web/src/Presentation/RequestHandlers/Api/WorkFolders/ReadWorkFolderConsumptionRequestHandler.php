<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Billing\Application\Services\CreditConsumption;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\ConsumptionResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a folder and the folders under it cost over a period (t29). Whoever reads the folder sees its total; what each
 * member spent in it, only the workspace's owner and the admins.
 */
#[Route(path: '/[uuid:id]/consumption', method: RequestMethod::GET)]
final class ReadWorkFolderConsumptionRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private CreditConsumption $consumption,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_READ);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $period = (string) ($request->getQueryParams()['period'] ?? 'month');
        [$from, $to] = CreditConsumption::period($period);
        $tree = $this->consumption->folderTree((string) $workspace->getId(), (string) $folder->getId());
        $entries = array_values(array_filter(
            $this->consumption->entries((string) $workspace->getId(), $from, $to),
            fn (array $entry): bool => in_array($entry['folder_id'], $tree, true),
        ));

        if (($request->getQueryParams()['format'] ?? '') === 'csv') {
            return ConsumptionResource::csv($entries, $workspace, ConsumptionResource::seesMembers($workspace, $user), $this->consumption->folderNames((string) $workspace->getId()), (string) $user->getId());
        }
        $report = ConsumptionResource::build($entries, $period, $workspace, ConsumptionResource::seesMembers($workspace, $user), (string) $user->getId());
        // A client's monthly budget (t29): what this calendar month spent against it, whatever period is shown.
        $budget = $folder->getMonthlyCreditBudget();
        if ($budget !== null) {
            $month = $period === 'month' ? $report['total'] : CreditConsumption::summary(array_values(array_filter(
                $this->consumption->entries((string) $workspace->getId(), ...CreditConsumption::period('month')),
                fn (array $entry): bool => in_array($entry['folder_id'], $tree, true),
            )))['total'];
            $report['budget'] = ['monthly' => $budget, 'spent' => round($month, 2), 'share' => (int) floor($month * 100 / $budget)];
        }

        return new JsonResponse($report);
    }
}
