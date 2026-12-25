<?php

declare(strict_types=1);

namespace Conversation\Domain\ValueObjects;

/** Where a work of the agent stands. */
enum WorkStatus: string
{
    /** Asked for, no process has it yet. */
    case QUEUED = 'queued';
    case RUNNING = 'running';
    /** Its helpers are at work, no process has it until they are all over: the last one wakes it. */
    case DELEGATED = 'delegated';
    /** A card waits for the click of the creator. */
    case WAITING = 'waiting';
    case PAUSED = 'paused';
    /** Its budget is spent: the creator may give it more. */
    case BUDGET = 'budget';
    case DONE = 'done';
    case STOPPED = 'stopped';
    case FAILED = 'failed';

    /** What comes next in the thread goes on with it, instead of opening another. */
    public function isOpen(): bool
    {
        return !in_array($this, [self::DONE, self::STOPPED, self::FAILED], true);
    }
}
