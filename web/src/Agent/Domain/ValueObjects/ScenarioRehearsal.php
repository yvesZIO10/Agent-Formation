<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

/** Whether a version of a scenario was played through once. Only a rehearsed one is validated. */
enum ScenarioRehearsal: string
{
    case PENDING = 'pending';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
}
