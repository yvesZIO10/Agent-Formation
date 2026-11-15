<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/** A review asked of someone who has not finished a lesson of the course yet. */
final class ReviewRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Finish a lesson of this course before giving your review.');
    }
}
