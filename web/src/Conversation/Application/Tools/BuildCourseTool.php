<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A course made from tutorials of the library, a draft: runs only on the
 * click of its card (ConversationToolbox::CONFIRMED).
 */
final class BuildCourseTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Courses $courses,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'build_course';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Propose d'assembler une formation, en brouillon, à partir de tutos de la bibliothèque : chaque tuto devient une leçon, dans l'ordre donné. "
                . "Prends les identifiants avec find_tutorials. Une carte apparaît dans le fil : seul le clic du créateur la crée, jamais une réponse écrite. "
                . "La formation n'est pas publiée : c'est une autre décision (publish_course). Le créateur peut ensuite y ajouter d'autres leçons dans le constructeur.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Le titre de la formation, ' . CourseEntity::TITLE_MAX . ' caractères au plus.'],
                'subtitle' => ['type' => 'string', 'description' => 'Une phrase qui dit pour qui et pourquoi.'],
                'description' => ['type' => 'string', 'description' => 'Ce dont parle la formation, en texte simple.'],
                'objectives' => ['type' => 'array', 'maxItems' => CourseEntity::LINES_MAX, 'items' => ['type' => 'string'], 'description' => 'Ce que la personne saura faire, une ligne courte chacun.'],
                'level' => ['type' => 'string', 'enum' => CourseEntity::LEVELS],
                'sections' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => Courses::SECTIONS_MAX,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'tutorials' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string'], 'description' => 'Les identifiants des tutos (id de find_tutorials), dans leur ordre.'],
                        ],
                        'required' => ['title', 'tutorials'],
                    ],
                ],
            ], ['title', 'sections']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $sections = [];
        foreach (is_array($input['sections'] ?? null) ? $input['sections'] : [] as $s) {
            if (!is_array($s) || !is_string($s['title'] ?? null) || !is_array($s['tutorials'] ?? null)) {
                throw new RuntimeException('Chaque section a un titre et la liste de ses tutos.');
            }
            $sections[] = ['title' => $s['title'], 'tutorials' => array_values($s['tutorials'])];
        }
        $course = $this->courses->assemble($conversation->getWorkspace(), $user, (string) ($input['title'] ?? ''), $input, $sections);

        return [
            'built' => true,
            'course' => ['id' => $course['id'], 'title' => $course['title'], 'status' => $course['status'], 'lessons' => $course['lessons_count']],
            'url' => "/app/courses/{$course['id']}",
            'next' => "La formation est créée en brouillon. Dis au créateur qu'il peut l'ouvrir pour la compléter (image, autres leçons) ou la voir comme un apprenant ; "
                . 'propose publish_course quand il veut la mettre à disposition des salariés.',
        ];
    }
}
