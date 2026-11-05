<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

/**
 * submitted > exploring > proposed > validated > recording > completed.
 * Only a person moves a request from proposed: to validated, or to rejected.
 */
enum TrainingRequestStatus: string
{
    case SUBMITTED = 'submitted';
    case EXPLORING = 'exploring';
    case PROPOSED = 'proposed';
    case VALIDATED = 'validated';
    case RECORDING = 'recording';
    case COMPLETED = 'completed';
    case REJECTED = 'rejected';
    case FAILED = 'failed';

    /** The kind of run that can start from here, if any. */
    public function nextRun(): ?AgentRunKind
    {
        return match ($this) {
            self::SUBMITTED => AgentRunKind::EXPLORATION,
            self::VALIDATED => AgentRunKind::RECORDING,
            default => null,
        };
    }
}
