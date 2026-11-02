<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

enum AgentRunKind: string
{
    case EXPLORATION = 'exploration';
    case RECORDING = 'recording';

    /** The status of the request while such a run works on it. */
    public function requestStatus(): TrainingRequestStatus
    {
        return match ($this) {
            self::EXPLORATION => TrainingRequestStatus::EXPLORING,
            self::RECORDING => TrainingRequestStatus::RECORDING,
        };
    }
}
