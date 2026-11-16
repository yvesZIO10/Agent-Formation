<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

enum AccountOrigin: string
{
    case LOCAL = 'local';
    /** A buyer of the market place (lot 6, palier 6, PR 3): an account with no company of its own. */
    case BUYER = 'buyer';
}
