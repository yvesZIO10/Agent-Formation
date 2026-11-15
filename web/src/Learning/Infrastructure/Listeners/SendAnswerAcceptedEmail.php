<?php

declare(strict_types=1);

namespace Learning\Infrastructure\Listeners;

use Learning\Domain\Events\AnswerAcceptedEvent;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;

/** A short e-mail for an answer kept: which question, in which course, the link. Best effort: the bell has told it already. */
class SendAnswerAcceptedEmail
{
    public function __construct(
        private EmailService $emails,
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function __invoke(AnswerAcceptedEvent $event): void
    {
        $this->emails->sendTemplate($event->email, '@emails/answer-accepted.twig', [
            'locale' => $event->language,
            'first_name' => $event->firstName,
            'course' => $event->course,
            'title' => $event->title,
            'url' => $this->urls->forPath($event->path),
        ]);
    }
}
