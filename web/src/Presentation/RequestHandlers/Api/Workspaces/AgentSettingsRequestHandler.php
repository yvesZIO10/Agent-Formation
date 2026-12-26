<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AgentLimits;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/** What the company allows its agents: the credits one work may take (`budget`, null: the one of the platform), and its emergency stop. */
#[Route(path: '/[uuid:id]/agent-settings', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/agent-settings', method: RequestMethod::PUT)]
class AgentSettingsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private AgentLimits $limits,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        if ($request->getMethod() === RequestMethod::PUT->value) {
            $asked = array_intersect_key((array) $request->getParsedBody(), ['budget' => 1, 'stopped' => 1]);
            $budget = $asked['budget'] ?? null;
            if ($budget !== null && (!is_int($budget) || $budget < AgentLimits::LEAST_BUDGET || $budget > AgentLimits::MOST_BUDGET)) {
                throw new HttpException(
                    message: sprintf('La limite est un nombre entier de crédits, de %d à %d.', AgentLimits::LEAST_BUDGET, AgentLimits::MOST_BUDGET),
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    param: 'budget',
                    errorCode: 'invalid_budget',
                );
            }
            if ($asked === [] || !is_bool($asked['stopped'] ?? false)) {
                throw new HttpException(message: 'Dites ce qui change : la limite, ou l\'arrêt.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_agent_settings');
            }
            if (array_key_exists('budget', $asked)) {
                $workspace->setAgentBudget($budget);
            }
            if (isset($asked['stopped'])) {
                $workspace->stopAgents($asked['stopped']);
            }
            $this->em->flush();
            $this->audit->recordBestEffort('workspace.agent.updated', 'success', 'user', (string) $user->getId(), 'workspace', (string) $workspace->getId(), (string) $workspace->getId(), $asked);
        }

        return new JsonResponse(['data' => [
            'budget' => $workspace->getAgentBudget(),
            'default_budget' => (int) $this->limits->ofPlatform(),
            'least_budget' => AgentLimits::LEAST_BUDGET,
            'most_budget' => AgentLimits::MOST_BUDGET,
            'stopped_at' => $workspace->getAgentStoppedAt()?->format(DATE_ATOM),
            'stopped_by' => $this->limits->stoppedBy($workspace->getId()),
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
