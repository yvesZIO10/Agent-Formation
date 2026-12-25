<?php

declare(strict_types=1);

namespace Conversation\Application;

use RuntimeException;

/**
 * A refusal in two parts: what the creator reads on the card, and what the
 * model is told to do next, with the names of its tools (seen on 10/11).
 */
final class ToolRefusal extends RuntimeException
{
    public function __construct(public readonly string $shown, string $hint = '')
    {
        parent::__construct(trim($shown . ' ' . $hint));
    }
}
