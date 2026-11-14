<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Application\ConfirmedWhen;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * The rules of a course (lot 6, palier 3): progressive unlocking, on or off.
 * On a published course its learners feel it at once: it waits for the
 * click of its card; on a draft, it runs.
 */
final class SetCourseRulesTool extends TrainingTool implements ConfirmedWhen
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
        return 'set_course_rules';
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $conversation->getWorkspace());

        return $course !== null && $course->getStatus() === CourseEntity::PUBLISHED;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Active ou coupe le déblocage progressif d'une formation : activé, une leçon ne s'ouvre qu'une fois la précédente terminée, et un quiz qu'une fois réussi. "
                . "Sur une formation publiée, une carte apparaît : seul le clic du créateur l'applique, jamais une réponse écrite. Sur un brouillon, c'est fait tout de suite. "
                . "L'identifiant de la formation vient de find_tutorials.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation."],
                'progressive' => ['type' => 'boolean', 'description' => 'true : déblocage progressif ; false : toutes les leçons ouvertes.'],
            ], ['course', 'progressive']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $conversation->getWorkspace())
            ?? throw new RuntimeException("Cette formation n'existe pas : reprends son identifiant avec find_tutorials.");
        if (!is_bool($input['progressive'] ?? null)) {
            throw new RuntimeException('Dis si le déblocage progressif est activé (true) ou coupé (false).');
        }
        $view = $this->courses->edit($course, $user, ['progressive' => $input['progressive']]);

        return [
            'progressive' => $view['progressive'],
            'course' => ['id' => $view['id'], 'title' => $view['title'], 'status' => $view['status']],
            'url' => "/app/courses/{$view['id']}",
            'applied' => $view['status'] === CourseEntity::PUBLISHED
                ? 'Appliqué après le clic du créateur sur la carte : les apprenants de la formation publiée le vivent déjà.'
                : 'Appliqué au brouillon : aucun apprenant ne le voit avant la publication.',
        ];
    }
}
