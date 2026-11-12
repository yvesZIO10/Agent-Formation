<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Application\Library;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The library of the company, read: its tutorials with a video ready, and its
 * courses. What build_course and publish_course name comes from here. It
 * changes nothing, so it needs no click.
 */
final class FindTutorialsTool extends TrainingTool
{
    private const LIMIT = 60;

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Library $library,
        private Courses $courses,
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
            'description' => "Cherche dans la bibliothèque de l'entreprise les tutos dont la vidéo est prête, et les formations. "
                . 'Appelle-le avant build_course pour prendre les identifiants des tutos, et avant publish_course pour celui de la formation. '
                . "Sans mots, il rend les plus récents. N'invente jamais un identifiant.",
            'input_schema' => $this->schema([
                'query' => ['type' => 'string', 'description' => 'Des mots du titre, du logiciel ou de la description : « Word tableau ». Vide : tout.'],
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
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
                $courses[] = ['id' => $c['id'], 'title' => $c['title'], 'status' => $c['status'], 'lessons' => $c['lessons_count']];
            }
        }

        return [
            'tutorials' => array_slice($tutorials, 0, self::LIMIT),
            'tutorials_found' => count($tutorials),
            'courses' => array_slice($courses, 0, self::LIMIT),
        ];
    }

    private static function folded(string $text): string
    {
        // ponytail: lower case only; accents matter (« écran » ≠ « ecran »), fold them if creators miss tutorials.
        return mb_strtolower($text);
    }
}
