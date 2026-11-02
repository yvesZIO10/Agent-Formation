<?php

declare(strict_types=1);

namespace User\Application\Services;

final readonly class PasswordResetResult
{
    public const SUCCESS = 'success';
    public const INVALID = 'invalid';
    public const THROTTLED = 'throttled';

    public function __construct(
        public string $outcome,
        public int $retryAfter = 0,
    ) {
    }
}
