<?php

declare(strict_types=1);

namespace Learning\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;
use Learning\Infrastructure\Listeners\SendAnswerAcceptedEmail;

/** An answer kept under a question, for the author of the question. */
#[Listener(SendAnswerAcceptedEmail::class)]
final class AnswerAcceptedEvent
{
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $language,
        public readonly string $course,
        public readonly string $title,
        public readonly string $path,
    ) {
    }
}
