<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\ValueDashboard;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 14, PR 14.2 (Brief C1): Creator/manager-only read-only chat tool `get_value_report`.
 * Returns the workspace Value & Governance report (hours saved, compliance rate, certificates,
 * freshness & overdue reviews) strictly scoped to the current workspace.
 */
final class GetValueReportTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ValueDashboard $dashboard,
    ) {
    }

    public function name(): string
    {
        return 'get_value_report';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Donne ce que la formation rapporte à l'entreprise : heures économisées (production et support), taux de conformité, attestations délivrées et à renouveler, formations à jour ou à revoir, approbations en attente. "
                . 'Pour les personnes en retard, utilise who_is_late.',
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'period' => [
                        'type' => 'string',
                        'enum' => ValueDashboard::PERIODS,
                        'description' => 'Période d’analyse : 30d, 90d (par défaut), 365d ou all.',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur ou responsable peut consulter le rapport de valeur.');
        }
        $period = is_string($input['period'] ?? null) ? $input['period'] : '90d';

        return $this->dashboard->report($context->workspace, $period) + ['url' => '/app/value'];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if (!$conversation->isOwnedBy($user) || $role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur ou responsable peut consulter le rapport de valeur.');
        }
        $period = is_string($input['period'] ?? null) ? $input['period'] : '90d';

        return $this->dashboard->report($conversation->getWorkspace(), $period) + ['url' => '/app/value'];
    }
}
