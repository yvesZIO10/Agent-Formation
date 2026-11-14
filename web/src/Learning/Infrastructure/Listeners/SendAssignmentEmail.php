<?php

declare(strict_types=1);

namespace Learning\Infrastructure\Listeners;

use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Events\AssignmentReceivedEvent;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;

/** A short e-mail to whoever is given a course or a path: what, by when, the link. Best effort: the bell has told it already. */
class SendAssignmentEmail
{
    public function __construct(
        private EmailService $emails,
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function __invoke(AssignmentReceivedEvent $event): void
    {
        $assignment = $event->assignment;
        $user = $event->user;
        $email = $user->getEmail()?->value;
        if ($email === null) {
            return;
        }
        $item = $assignment->getItem();
        $course = $item instanceof CourseEntity;

        $this->emails->sendTemplate($email, '@emails/assignment.twig', [
            'locale' => $user->getLanguage()->value,
            'first_name' => $user->getFirstName()->value,
            'title' => $item->getTitle(),
            'path' => !$course,
            'company' => $assignment->getWorkspace()->getName()->value,
            'due' => $assignment->getDueOn()?->format('d/m/Y'),
            'mandatory' => $assignment->isMandatory(),
            'url' => $this->urls->forPath($course ? "/app/learn/{$item->getId()}" : "/app/learn/paths/{$item->getId()}"),
        ]);
    }
}
