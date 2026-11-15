<?php

declare(strict_types=1);

namespace Learning\Infrastructure\Listeners;

use Learning\Domain\Events\AnnouncementPostedEvent;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;

/** A short e-mail for an announcement: who wrote it, in which course, the link. Best effort: the bell has told it already. */
class SendAnnouncementEmail
{
    public function __construct(
        private EmailService $emails,
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function __invoke(AnnouncementPostedEvent $event): void
    {
        $this->emails->sendTemplate($event->email, '@emails/announcement.twig', [
            'locale' => $event->language,
            'first_name' => $event->firstName,
            'author' => $event->author,
            'course' => $event->course,
            'title' => $event->title,
            'url' => $this->urls->forPath($event->path),
        ]);
    }
}
