<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Application\Library;
use Learning\Application\Webinars;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The library of the company, read: its tutorials with a video ready, its live
 * agents (onboarding/webinars), and its courses. What build_course,
 * manage_course_lessons, and publish_course name comes from here.
 */
final class FindTutorialsTool extends TrainingTool implements AgentToolInterface
{
    private const LIMIT = 60;

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Library $library,
        private Courses $courses,
        private Webinars $webinars,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'find_tutorials';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Cherche dans l'entreprise les tutos/vidéos prêts de la bibliothèque, les Agents Live (onboarding guidé / webinaires) intégrables en leçons, et les formations existantes (avec leur nombre de leçons « à produire »). "
                . 'Appelle-le avant build_course ou manage_course_lessons pour prendre les identifiants exacts, et avant publish_course pour celui de la formation. '
                . "Sans mots, il rend les plus récents. N'invente jamais un identifiant.",
            'input_schema' => $this->schema([
                'query' => ['type' => 'string', 'description' => 'Des mots du titre, du logiciel ou de la description : « Word tableau ». Vide : tout.'],
            ]),
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if (!$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut explorer la bibliothèque de formation.');
        }

        return $this->search($context->workspace, $input);
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->search($conversation->getWorkspace(), $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function search(WorkspaceEntity $workspace, array $input): array
    {
        $words = array_filter(preg_split('/\s+/', self::folded((string) ($input['query'] ?? ''))) ?: []);
        $matches = static function (string $said) use ($words): bool {
            $said = self::folded($said);
            foreach ($words as $word) {
                if (!str_contains($said, $word)) {
                    return false;
                }
            }

            return true;
        };

        $tutorials = [];
        foreach ($this->library->items() as $t) {
            if (!$t['archived'] && $matches("{$t['title']} " . ($t['software']['name'] ?? $t['software_kind']) . ' ' . ($t['description'] ?? ''))) {
                $tutorials[] = [
                    'id' => $t['request_id'],
                    'title' => $t['title'],
                    'software' => $t['software']['name'] ?? $t['software_kind'],
                    'minutes' => round(((int) $t['duration_ms']) / 60000, 1),
                ];
            }
        }
        $courses = [];
        foreach ($this->courses->all() as $c) {
            if ($c['status'] !== 'archived' && $matches($c['title'])) {
                $courses[] = [
                    'id' => $c['id'],
                    'title' => $c['title'],
                    'status' => $c['status'],
                    'lessons' => $c['lessons_count'],
                    'planned_count' => (int) ($c['planned_count'] ?? 0),
                ];
            }
        }
        $liveAgents = [];
        foreach ($this->webinars->list($workspace) as $w) {
            $mode = (string) ($w['agent_mode'] ?? 'sales');
            if ($matches("{$w['title']} {$mode} " . ((string) ($w['subtitle'] ?? '')))) {
                $liveAgents[] = [
                    'id' => $w['id'],
                    'title' => $w['title'],
                    'agent_mode' => $mode,
                    'status' => $w['status'],
                ];
            }
        }

        return [
            'tutorials' => array_slice($tutorials, 0, self::LIMIT),
            'tutorials_found' => count($tutorials),
            'webinars' => array_slice($liveAgents, 0, self::LIMIT),
            'courses' => array_slice($courses, 0, self::LIMIT),
        ];
    }

    private static function folded(string $text): string
    {
        // ponytail: lower case only; accents matter (« écran » ≠ « ecran »), fold them if creators miss tutorials.
        return mb_strtolower($text);
    }
}
