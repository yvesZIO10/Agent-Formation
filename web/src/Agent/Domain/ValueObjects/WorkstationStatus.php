<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

enum WorkstationStatus: string
{
    case ACTIVE = 'active';
    case REVOKED = 'revoked';
}
