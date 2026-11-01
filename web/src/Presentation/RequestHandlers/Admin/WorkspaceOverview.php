<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Admin\AbstractAdminViewRequestHandler;
use Presentation\Resources\Admin\Api\WorkspaceResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

#[Route(path: '/workspaces/[uuid:id]', method: RequestMethod::GET)]
class WorkspaceOverview extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private RagControlPlaneService $controlPlane,
        private ?\AgentWork\Infrastructure\Persistence\MissionStore $missions = null,
        private ?\AgentWork\Infrastructure\RuntimeProfile $agentProfile = null,
    ) {}

    /**
     * Exécutions agent de cet espace : états et dates, sans le contenu des
     * demandes. L'inspection détaillée reste un outil d'exploitation.
     *
     * @return null|array{enabled: bool, total: int, running: int, rows: list<array<string,mixed>>}
     */
    private function executions(string $workspace): ?array
    {
        if ($this->missions === null || $this->agentProfile === null) {
            return null;
        }

        if (!$this->agentProfile->enabled($workspace)) {
            return ['enabled' => false, 'total' => 0, 'running' => 0, 'rows' => []];
        }

        $live = ['queued', 'running', 'waiting_user', 'waiting_approval', 'waiting_budget'];
        $rows = [];
        $total = 0;
        $running = 0;

        foreach ($this->missions->all('mission', $workspace) as $mission) {
            $total++;
            $status = (string) ($mission['payload']['execution_status'] ?? $mission['status']);
            if (in_array($status, $live, true)) {
                $running++;
            }

            if (count($rows) < 20) {
                $rows[] = [
                    'id' => (string) $mission['id'],
                    'status' => $status,
                    'financial_status' => (string) ($mission['payload']['financial_status'] ?? 'reserved'),
                    'credit_cap' => $mission['payload']['credit_cap'] ?? null,
                    'charged_credits' => $mission['payload']['charged_credits'] ?? null,
                    'created_at' => (int) $mission['created_at'],
                ];
            }
        }

        return ['enabled' => true, 'total' => $total, 'running' => $running, 'rows' => $rows];
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');

        $cmd = new ReadWorkspaceCommand($id);

        try {
            $ws = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException $th) {
            return new RedirectResponse('/admin/workspaces');
        }

        return new ViewResponse(
            '/templates/admin/workspace.twig',
            [
                'current_workspace' => new WorkspaceResource($ws, ['user', 'subscription.order']),
                'knowledge_status' => $this->controlPlane->workspaceActivationStatus($ws),
                // Les exécutions agent de cet espace se lisent ici, avec sa
                // consommation de crédits et ses assistants personnalisés.
                'agent_executions' => $this->executions((string) $ws->getId()),
            ]
        );
    }
}
