<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/** A lesson of a course unlocked progressively, still closed to this person: the one before is not finished. */
final class LessonLocked extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This lesson opens once the one before is finished.');
    }
}
