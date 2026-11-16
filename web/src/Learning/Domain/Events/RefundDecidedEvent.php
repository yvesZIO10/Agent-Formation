<?php

declare(strict_types=1);

namespace Learning\Domain\Events;

use Easy\EventDispatcher\Attributes\Listener;
use Learning\Infrastructure\Listeners\SendRefundDecidedEmail;

/** A refund granted or refused by the super-admin, for the buyer who asked it. */
#[Listener(SendRefundDecidedEmail::class)]
final class RefundDecidedEvent
{
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $language,
        public readonly string $course,
        public readonly int $price,
        public readonly bool $granted,
        public readonly ?string $reason,
    ) {
    }
}
