<?php

declare(strict_types=1);

namespace Assistant\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Learning\Application\Webinars;
use Ramsey\Uuid\Uuid;

/**
 * Learner-safe discovery tool for Live 24/7 Onboarding & Demo Agents (`learner_find_onboarding_agent`).
 * Internal workspace members see ONLY active agents explicitly shared with them via
 * `Webinars::canMemberLaunch()`; external marketplace buyers see ONLY agents attached to purchased courses.
 */
final class LearnerFindOnboardingAgentTool implements AgentToolInterface
{
    public function __construct(
        private Connection $db,
        private Webinars $webinars,
    ) {
    }

    public function name(): string
    {
        return 'learner_find_onboarding_agent';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Trouve les Agents Live d'onboarding ou sessions interactives 24h/24 disponibles pour accompagner l'apprenant en direct sur un logiciel ou un sujet précis, avec leur lien direct d'accès.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Mots-clés optionnels (nom du logiciel, thème ou objectif de prise en main).',
                    ],
                ],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        $wsBytes = $context->workspace->getId()->getValue()->getBytes();
        $isInternalMember = $context->role !== null;
        $query = trim((string) ($input['query'] ?? ''));

        if ($isInternalMember) {
            $sql = "SELECT id, slug, title, subtitle, agent_mode, presenter_name, visibility, status, course_id"
                . " FROM webinar"
                . " WHERE workspace_id = ? AND status IN ('scheduled', 'live')";
            $params = [$wsBytes];
            $types = [ParameterType::BINARY];
        } else {
            /** @var list<string> $readableCourses */
            $readableCourses = is_array($context->metadata['readable_courses'] ?? null)
                ? array_values(array_filter(array_map('strtolower', array_filter($context->metadata['readable_courses'], 'is_string'))))
                : [];
            if ($readableCourses === []) {
                return ['found' => false, 'agents' => []];
            }
            $courseBins = array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), array_slice($readableCourses, 0, 50));
            $sql = "SELECT id, slug, title, subtitle, agent_mode, presenter_name, visibility, status, course_id"
                . " FROM webinar"
                . " WHERE workspace_id = ? AND status IN ('scheduled', 'live') AND course_id IN (?)";
            $params = [$wsBytes, $courseBins];
            $types = [ParameterType::BINARY, ArrayParameterType::BINARY];
        }

        if ($query !== '') {
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $sql .= ' AND (title LIKE ? OR subtitle LIKE ? OR description LIKE ? OR presenter_name LIKE ?)';
            array_push($params, $like, $like, $like, $like);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }

        $sql .= " ORDER BY (agent_mode = 'onboarding') DESC, updated_at DESC LIMIT 30";
        $rows = $this->db->fetchAllAssociative($sql, $params, $types);

        $wsRole = $context->role?->value ?? 'learner';
        $agents = [];
        foreach ($rows as $r) {
            $id = Uuid::fromBytes((string) $r['id'])->toString();
            if ($isInternalMember && !$this->webinars->canMemberLaunch($context->workspace, $id, $context->user, $wsRole)) {
                continue;
            }
            $agents[] = [
                'id' => $id,
                'title' => (string) $r['title'],
                'subtitle' => $r['subtitle'] !== null ? (string) $r['subtitle'] : null,
                'mode' => (string) ($r['agent_mode'] ?? 'onboarding'),
                'presenter_name' => (string) ($r['presenter_name'] ?? 'Alex'),
                'url' => '/w/' . (string) $r['slug'],
            ];
            if (count($agents) >= 10) {
                break;
            }
        }

        return [
            'found' => $agents !== [],
            'count' => count($agents),
            'agents' => $agents,
        ];
    }
}
