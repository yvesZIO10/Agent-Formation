<?php

declare(strict_types=1);

namespace Assistant\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/**
 * Learner-safe personal progress lookup tool (`learner_check_progress`).
 * Strictly scoped to `$context->user` and `$context->metadata['readable_courses']` —
 * never reads or exposes any other employee's learning progress.
 */
final class LearnerCheckProgressTool implements AgentToolInterface
{
    public function __construct(
        private Connection $db,
    ) {
    }

    public function name(): string
    {
        return 'learner_check_progress';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Consulte la progression personnelle de l'apprenant connecté dans ses formations accessibles : formations commencées ou terminées, pourcentage d'avancement et prochaine leçon à suivre.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'course_id' => [
                        'type' => 'string',
                        'description' => 'UUID optionnel pour cibler une seule formation.',
                    ],
                ],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            return ['courses' => [], 'message' => 'Utilisateur non identifié.'];
        }

        /** @var list<string> $readableCourses */
        $readableCourses = is_array($context->metadata['readable_courses'] ?? null)
            ? array_values(array_filter(array_map('strtolower', array_filter($context->metadata['readable_courses'], 'is_string'))))
            : [];
        if ($readableCourses === []) {
            return ['courses' => [], 'summary' => "Vous n'avez actuellement aucune formation ouverte dans cet espace."];
        }

        $filterCourse = is_string($input['course_id'] ?? null) ? strtolower(trim($input['course_id'])) : '';
        if ($filterCourse !== '' && Uuid::isValid($filterCourse)) {
            $readableCourses = in_array($filterCourse, $readableCourses, true) ? [$filterCourse] : [];
            if ($readableCourses === []) {
                return ['courses' => [], 'message' => "Cette formation n'est pas dans vos formations accessibles."];
            }
        }

        $wsBytes = $context->workspace->getId()->getValue()->getBytes();
        $userBytes = $context->user->getId()->getValue()->getBytes();
        $courseBins = array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), array_slice($readableCourses, 0, 50));

        $courseRows = $this->db->fetchAllAssociative(
            'SELECT c.id, c.title, c.status, e.started_at, e.completed_at, e.last_lesson_id'
            . ' FROM course c'
            . ' LEFT JOIN enrollment e ON e.course_id = c.id AND e.workspace_id = c.workspace_id AND e.user_id = ?'
            . ' WHERE c.workspace_id = ? AND c.id IN (?)'
            . ' ORDER BY (e.started_at IS NOT NULL) DESC, c.title ASC',
            [$userBytes, $wsBytes, $courseBins],
            [ParameterType::BINARY, ParameterType::BINARY, ArrayParameterType::BINARY],
        );

        $lessonRows = $this->db->fetchAllAssociative(
            'SELECT l.id, l.title, l.type, s.course_id, lp.completed_at'
            . ' FROM lesson l'
            . ' INNER JOIN course_section s ON s.id = l.course_section_id'
            . ' LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.workspace_id = l.workspace_id AND lp.user_id = ?'
            . ' WHERE l.workspace_id = ? AND s.course_id IN (?)'
            . ' ORDER BY s.position ASC, l.position ASC',
            [$userBytes, $wsBytes, $courseBins],
            [ParameterType::BINARY, ParameterType::BINARY, ArrayParameterType::BINARY],
        );

        $lessonsByCourse = [];
        foreach ($lessonRows as $lr) {
            $cid = Uuid::fromBytes((string) $lr['course_id'])->toString();
            $lessonsByCourse[$cid][] = [
                'id' => Uuid::fromBytes((string) $lr['id'])->toString(),
                'title' => (string) $lr['title'],
                'type' => (string) $lr['type'],
                'completed' => $lr['completed_at'] !== null,
            ];
        }

        $items = [];
        $inProgressCount = 0;
        $completedCount = 0;
        foreach ($courseRows as $cr) {
            $cid = Uuid::fromBytes((string) $cr['id'])->toString();
            $lessons = $lessonsByCourse[$cid] ?? [];
            $total = count($lessons);
            $done = count(array_filter($lessons, static fn(array $l): bool => $l['completed']));
            $percent = $total > 0 ? (int) round(($done / $total) * 100) : 0;
            $enrolled = $cr['started_at'] !== null;
            $completed = $cr['completed_at'] !== null || ($enrolled && $total > 0 && $done >= $total);
            $state = $completed ? 'completed' : ($enrolled || $done > 0 ? 'in_progress' : 'not_started');

            if ($state === 'completed') {
                $completedCount++;
            } elseif ($state === 'in_progress') {
                $inProgressCount++;
            }

            $nextLesson = null;
            foreach ($lessons as $l) {
                if (!$l['completed']) {
                    $nextLesson = [
                        'id' => $l['id'],
                        'title' => $l['title'],
                        'type' => $l['type'],
                        'url' => "/app/learn/{$cid}?lesson={$l['id']}",
                    ];
                    break;
                }
            }

            $items[] = [
                'course_id' => $cid,
                'title' => (string) $cr['title'],
                'state' => $state,
                'done_lessons' => $done,
                'total_lessons' => $total,
                'percent' => $percent,
                'url' => "/app/learn/{$cid}",
                'next_lesson' => $nextLesson,
            ];
        }

        return [
            'total_accessible_courses' => count($items),
            'in_progress_count' => $inProgressCount,
            'completed_count' => $completedCount,
            'courses' => $items,
        ];
    }
}
