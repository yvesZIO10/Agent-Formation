<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/**
 * Live task checklist & focus indicator (Antigravity-style progress UI across every creator surface).
 * Never requires confirmation and runs instantly in-process; streams a dedicated `progress` SSE event
 * so the UI shows live steps + shimmering focus line + timer.
 */
class UpdateProgressTool implements ConversationTool, AgentToolInterface
{
    private const STATUSES = ['pending', 'in_progress', 'done', 'skipped', 'failed'];

    public function name(): string
    {
        return 'update_progress';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Met à jour le suivi visuel en direct affiché au créateur pendant une tâche en plusieurs étapes (checklist d\'étapes + phrase de focus en cours). Appelle-le EN PARALLÈLE de ton premier outil dès qu\'une demande comporte 3 étapes ou plus (vidéo avec plans/scènes, formation complète, série d\'actions dans l\'application), puis à chaque changement d\'étape. Envoie toujours la liste complète des étapes (2 à 8 étapes courtes à l\'infinitif, sans jargon technique).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'focus' => [
                        'type' => 'string',
                        'description' => 'Courte phrase au participe présent ou nom d\'action (3 à 9 mots) décrivant ce que tu fais maintenant, ex. "Génération des 3 plans vidéo réalistes" ou "Vérification des équipes de l\'entreprise".',
                    ],
                    'steps' => [
                        'type' => 'array',
                        'description' => 'Liste ordonnée complète des étapes (2 à 8 étapes max). Remplace la liste précédente.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'title' => [
                                    'type' => 'string',
                                    'description' => 'Titre court et clair en français (2 à 8 mots, sans jargon technique).',
                                ],
                                'status' => [
                                    'type' => 'string',
                                    'enum' => self::STATUSES,
                                ],
                            ],
                            'required' => ['title', 'status'],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $clean = self::sanitize($input);

        return ['ok' => true] + $clean;
    }

    public function execute(AgentContext $context, array $input): array
    {
        $clean = self::sanitize($input);
        $context->emit('progress', $clean);

        return ['ok' => true] + $clean;
    }

    /**
     * Normalizes steps & focus input so stored/streamed payloads are always clean and bounded.
     *
     * @param array<string,mixed> $input
     * @return array{focus?: string, steps?: list<array{title: string, status: string}>}
     */
    public static function sanitize(array $input): array
    {
        $out = [];
        if (is_string($input['focus'] ?? null)) {
            $focus = trim($input['focus']);
            if ($focus !== '') {
                $out['focus'] = mb_substr($focus, 0, 140);
            }
        }
        if (is_array($input['steps'] ?? null)) {
            $steps = [];
            foreach (array_slice($input['steps'], 0, 10) as $step) {
                if (!is_array($step)) {
                    continue;
                }
                $title = trim((string) ($step['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $status = strtolower(trim((string) ($step['status'] ?? 'pending')));
                if (!in_array($status, self::STATUSES, true)) {
                    $status = 'pending';
                }
                $steps[] = [
                    'title' => mb_substr($title, 0, 120),
                    'status' => $status,
                ];
            }
            if ($steps !== []) {
                $out['steps'] = $steps;
            }
        }

        return $out;
    }
}
