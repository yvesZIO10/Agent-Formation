<?php

declare(strict_types=1);

namespace Workspace\Domain\Exceptions;

/** Every seat of that type is taken: the owner adds seats, as in Claude Team. */
class SeatsExhaustedException extends MemberCapExceededException
{
    /** @param bool $capped The plan allows no more: change plan, no seat can be added. */
    public function __construct(public readonly bool $creator, public readonly bool $capped = false)
    {
        parent::__construct();
    }

    public function errorCode(): string
    {
        return $this->capped ? 'creator_cap_reached' : 'seats_exhausted';
    }
}
