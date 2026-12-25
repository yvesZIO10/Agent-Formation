<?php

declare(strict_types=1);

namespace Conversation\Application;

use RuntimeException;

/** The card was already clicked, here or in another tab: nothing runs twice. */
final class AlreadyDecided extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This action was already decided.');
    }
}
