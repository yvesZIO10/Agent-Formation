<?php

declare(strict_types=1);

namespace Agent\Application;

use RuntimeException;

/** Why the platform refuses a video right now; the reason is the error code the agent reads. */
final class MediaConflict extends RuntimeException
{
    public const NOT_A_RECORDING = 'not_a_recording';
    public const ANOTHER_FILE = 'another_file';
    public const QUOTA = 'video_quota_exceeded';
    public const PARTS_MISSING = 'parts_missing';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::NOT_A_RECORDING => 'Only the video of a recording is sent.',
            self::ANOTHER_FILE => 'Another file was announced for this recording.',
            self::QUOTA => 'The plan of this company has no room left for this video.',
            default => 'Some parts of the video are missing or incomplete.',
        });
    }
}
