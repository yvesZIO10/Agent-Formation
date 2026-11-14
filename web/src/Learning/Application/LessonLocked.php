<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/**
 * A lesson still closed to this person: the one before is not finished, in a course unlocked
 * progressively; or the whole course waits for the one before it in an ordered path.
 */
final class LessonLocked extends RuntimeException
{
    public const LESSON = 'This lesson opens once the one before is finished.';
    public const COURSE = 'This course opens once the one before it in the path is finished.';

    public function __construct(string $message = self::LESSON)
    {
        parent::__construct($message);
    }
}
