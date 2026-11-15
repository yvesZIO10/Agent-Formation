<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Announcements;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * An announcement of a course, from the thread (lot 6, palier 5, PR 1): always on the click of its card
 * (ConversationToolbox::CONFIRMED), since everyone enrolled is told at once, by the bell and by e-mail.
 */
final class PostAnnouncementTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Courses $courses,
        private Announcements $announcements,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'post_announcement';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Publie une annonce dans une formation : tous ses inscrits la reçoivent par la cloche et par un e-mail. "
                . "Une carte apparaît toujours : seul le clic du créateur publie, jamais une réponse écrite. "
                . "Le texte est en Markdown, court et clair ; pas de réponse sous une annonce. La formation vient de find_tutorials.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation."],
                'title' => ['type' => 'string', 'description' => "Le titre de l'annonce, 200 caractères au plus."],
                'body' => ['type' => 'string', 'description' => "Le texte de l'annonce, en Markdown."],
            ], ['course', 'title', 'body']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $conversation->getWorkspace());
        if (!$course instanceof CourseEntity) {
            throw new RuntimeException("Cette formation n'existe pas dans l'entreprise.");
        }
        $done = $this->announcements->post($course, $user, $input);

        return [
            'announcement' => $done,
            'url' => "/app/courses/{$course->getId()}",
            'applied' => "Publiée après le clic du créateur : {$done['told']} personne(s) prévenue(s) par la cloche et par e-mail.",
        ];
    }
}
