<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

enum AgentRunKind: string
{
    case EXPLORATION = 'exploration';
    /** The corrected scenario played once, never filmed, stopping before an irreversible step. */
    case REHEARSAL = 'rehearsal';
    case RECORDING = 'recording';
    /** The OpenScreen project of a filmed tutorial retouched on the workstation that filmed it (23/11). */
    case RETOUCH = 'retouch';
    /** Dry check of a filmed tutorial against an updated software to detect which chapters changed (Lot 8). */
    case REPLAY_CHECK = 'replay_check';
    /** Selective re-recording of only the changed chapters of a filmed tutorial (Lot 8). */
    case REPLAY_CHAPTERS = 'replay_chapters';

    /** The status of the request while such a run works on it. */
    public function requestStatus(): TrainingRequestStatus
    {
        return match ($this) {
            self::EXPLORATION => TrainingRequestStatus::EXPLORING,
            self::REHEARSAL => TrainingRequestStatus::REHEARSING,
            self::RECORDING => TrainingRequestStatus::RECORDING,
            self::RETOUCH => TrainingRequestStatus::RETOUCHING,
            self::REPLAY_CHECK => TrainingRequestStatus::CHECKING,
            self::REPLAY_CHAPTERS => TrainingRequestStatus::REPLAYING,
        };
    }
}
