<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Security;

final readonly class RateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public int $retryAfter,
        public int $attempts,
    ) {
    }
}
