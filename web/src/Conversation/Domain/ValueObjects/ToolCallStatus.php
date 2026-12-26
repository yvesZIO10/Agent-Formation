<?php

declare(strict_types=1);

namespace Conversation\Domain\ValueObjects;

/** A call of Claude to a tool. PENDING: it needs the click of the creator before it runs. */
enum ToolCallStatus: string
{
    case PENDING = 'pending';
    /** Written before the tool runs: found later with no process on it, it was interrupted, never silently run twice. */
    case RUNNING = 'running';
    /** Helpers do it, each in a thread of its own: their reports are its result (SubAgents). */
    case DELEGATED = 'delegated';
    case DONE = 'done';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
}
