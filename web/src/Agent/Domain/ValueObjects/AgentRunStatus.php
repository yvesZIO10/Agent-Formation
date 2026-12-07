<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

enum AgentRunStatus: string
{
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    /** Stopped by a person, with the emergency stop. */
    case STOPPED = 'stopped';
    /** « Reporter » clicked on the workstation before the agent took its mouse: the request waits again. */
    case POSTPONED = 'postponed';
    /** Lot 11, PR 11.4 (C18): paused mid-run awaiting human code or decision. */
    case PAUSED = 'paused';
}
