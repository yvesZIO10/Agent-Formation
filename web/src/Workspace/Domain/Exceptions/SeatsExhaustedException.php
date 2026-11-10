<?php

declare(strict_types=1);

namespace Workspace\Domain\Exceptions;

/** Every seat of that type is taken: the owner adds seats, as in Claude Team. */
class SeatsExhaustedException extends MemberCapExceededException
{
    public function __construct(public readonly bool $creator)
    {
        parent::__construct();
    }
}
