<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use RuntimeException;
use Throwable;

/** The answer did not come to its end, through no fault of the request: the same request may succeed in a moment. */
final class AnswerInterrupted extends RuntimeException
{
    /** @param ?float $after The seconds the provider asks to wait, when it says so. */
    public function __construct(string $message, public readonly ?float $after = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
