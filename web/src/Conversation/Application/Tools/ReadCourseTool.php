<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Application\Quizzes;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The programme of a course for Claude: its sections and lessons with their
 * identifiers, and the questions of its quizzes, right answers in. Read in
 * the thread of a creator only (TrainingTool): a learner never has it.
 */
final class ReadCourseTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Courses $courses,
        private Quizzes $quizzes,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'read_course';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lit le programme d'une formation : ses sections et ses leçons avec leurs identifiants, et les questions de ses quiz avec leurs bonnes réponses. "
                . "Appelle-le avant write_quiz, pour prendre l'identifiant d'une section ou d'une leçon et les questions déjà écrites. "
                . "L'identifiant de la formation vient de find_tutorials.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation."],
            ], ['course']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $workspace)
            ?? throw new RuntimeException("Cette formation n'existe pas : reprends son identifiant avec find_tutorials.");
        $view = $this->courses->view($course);

        return [
            'id' => $view['id'],
            'title' => $view['title'],
            'status' => $view['status'],
            'progressive' => $view['progressive'],
            'planned_count' => (int) ($view['planned_count'] ?? 0),
            'sections' => array_map(fn(array $s): array => [
                'id' => $s['id'],
                'title' => $s['title'],
                'lessons' => array_map(function (array $l) use ($workspace): array {
                    $lesson = ['id' => $l['id'], 'type' => $l['type'], 'title' => $l['title']];
                    if ($l['type'] === LessonEntity::PLANNED) {
                        return $lesson + ['planned' => true, 'brief' => (string) ($l['brief'] ?? '')];
                    }
                    $entity = $l['type'] === LessonEntity::QUIZ ? $this->courses->find(LessonEntity::class, $l['id'], $workspace) : null;

                    return $entity === null ? $lesson : $lesson + ['quiz' => $this->quizzes->view($entity)];
                }, $s['lessons']),
            ], $view['sections']),
        ];
    }
}
