<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/** A question or an answer asked of someone not enrolled, or an answer kept by someone else than allowed. */
final class QuestionRefused extends RuntimeException
{
    public function __construct(string $message = 'Only the author of the question, or who builds the courses, keeps an answer.')
    {
        parent::__construct($message);
    }
}
