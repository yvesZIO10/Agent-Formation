<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

/**
 * submitted > exploring > proposed > validated > recording_queued > recording > completed.
 *
 * A correction sends a proposed or validated request to rehearsal_queued, then
 * rehearsing, and back to proposed. Only a person validates, rejects or starts
 * the recording: two separate clicks, validating films nothing.
 *
 * A completed request can go to retouch_queued, then retouching, and back to
 * completed (23/11): the workstation that filmed it retouches its OpenScreen
 * project and sends the video again.
 */
enum TrainingRequestStatus: string
{
    /** Lot 15, PR 15.1 (Criteria 14): draft submitted by external MCP client, awaiting human validation (never picked up by agents). */
    case DRAFT = 'draft';
    case SUBMITTED = 'submitted';
    case EXPLORING = 'exploring';
    case PROPOSED = 'proposed';
    case REHEARSAL_QUEUED = 'rehearsal_queued';
    case REHEARSING = 'rehearsing';
    case VALIDATED = 'validated';
    case RECORDING_QUEUED = 'recording_queued';
    case RECORDING = 'recording';
    case COMPLETED = 'completed';
    case REJECTED = 'rejected';
    case FAILED = 'failed';
    case RETOUCH_QUEUED = 'retouch_queued';
    case RETOUCHING = 'retouching';
    case CHECK_QUEUED = 'check_queued';
    case CHECKING = 'checking';
    case REPLAY_QUEUED = 'replay_queued';
    case REPLAYING = 'replaying';
    /** Lot 11, PR 11.4 (C18): agent paused waiting for an OTP/verification code from a human. */
    case NEEDS_CODE = 'needs_code';
    /** Lot 11, PR 11.4 (C18): agent paused waiting for a human decision before continuing. */
    case NEEDS_DECISION = 'needs_decision';

    /** The kind of run that can start from here, if any. */
    public function nextRun(): ?AgentRunKind
    {
        return match ($this) {
            self::SUBMITTED => AgentRunKind::EXPLORATION,
            self::REHEARSAL_QUEUED => AgentRunKind::REHEARSAL,
            self::RECORDING_QUEUED => AgentRunKind::RECORDING,
            self::RETOUCH_QUEUED => AgentRunKind::RETOUCH,
            self::CHECK_QUEUED => AgentRunKind::REPLAY_CHECK,
            self::REPLAY_QUEUED => AgentRunKind::REPLAY_CHAPTERS,
            default => null,
        };
    }

    /** @return list<self> What a workstation picks up. */
    public static function waitingForARun(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $s): bool => $s->nextRun() !== null));
    }

    /** Filmed, refused or failed: its scenario no longer changes, a retouch or chapter replay included. */
    public function isFinished(): bool
    {
        return in_array($this, [
            self::COMPLETED,
            self::REJECTED,
            self::FAILED,
            self::RETOUCH_QUEUED,
            self::RETOUCHING,
            self::CHECK_QUEUED,
            self::CHECKING,
            self::REPLAY_QUEUED,
            self::REPLAYING,
        ], true);
    }

    /** Whether the scenario can still be corrected: never while a run works on it. */
    public function isCorrectable(): bool
    {
        return in_array($this, [self::PROPOSED, self::VALIDATED], true);
    }

    /** Whether the request is paused waiting for a human intervention (C18). */
    public function isPaused(): bool
    {
        return in_array($this, [self::NEEDS_CODE, self::NEEDS_DECISION], true);
    }
}
