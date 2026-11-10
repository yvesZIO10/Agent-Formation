<?php

declare(strict_types=1);

namespace Agent\Application;

use RuntimeException;

/** The request is not where the action needs it. `code` is what the API and the tools tell apart. */
final class TrainingRequestConflict extends RuntimeException
{
    public const NOT_PROPOSED = 'request_not_proposed';
    public const NOT_REHEARSED = 'scenario_not_rehearsed';
    public const NOT_VALIDATED = 'request_not_validated';
    public const BUSY = 'request_busy';
    /** Filmed, refused or failed: its scenario no longer changes; a new request does. */
    public const FINISHED = 'request_finished';
    /** The scenario changed since the page read it: Claude or another tab wrote a version. */
    public const STALE = 'scenario_changed';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
