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
 * A course put before the employees, with the checks of the builder: runs
 * only on the click of its card (ConversationToolbox::CONFIRMED).
 */
final class PublishCourseTool extends TrainingTool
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
        return 'publish_course';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Propose de publier une formation : elle entre dans le catalogue de l'entreprise, que ses salariés voient. "
                . "Une carte apparaît dans le fil : seul le clic du créateur publie, jamais une réponse écrite. "
                . "L'identifiant vient de build_course ou de find_tutorials (courses). Une formation sans leçon, contenant des leçons « à produire », un quiz sans question ou une vidéo non prête ne se publie pas.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation."],
            ], ['course']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $conversation->getWorkspace())
            ?? throw new RuntimeException("Cette formation n'existe pas : reprends son identifiant avec find_tutorials.");
        $published = $this->courses->edit($course, $user, ['status' => CourseEntity::PUBLISHED]);

        return [
            'published' => true,
            'course' => ['id' => $published['id'], 'title' => $published['title'], 'lessons' => $published['lessons_count']],
            'url' => "/app/courses/{$published['id']}",
            'next' => "La formation est publiée : les salariés de l'entreprise la voient dans leur catalogue.",
        ];
    }
}
