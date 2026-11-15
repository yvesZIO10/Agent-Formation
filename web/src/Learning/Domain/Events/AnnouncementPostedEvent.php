<?php

declare(strict_types=1);

namespace Learning\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;
use Learning\Infrastructure\Listeners\SendAnnouncementEmail;

/** An announcement of a course, for one person enrolled in it. */
#[Listener(SendAnnouncementEmail::class)]
final class AnnouncementPostedEvent
{
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $language,
        public readonly string $author,
        public readonly string $course,
        public readonly string $title,
        public readonly string $path,
    ) {
    }
}
