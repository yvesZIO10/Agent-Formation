<?php

declare(strict_types=1);

namespace Agent\Domain\ValueObjects;

/** The software the agent opens for a request. `WEB` needs an address. */
enum TrainingSoftware: string
{
    case WORD = 'word';
    case EXCEL = 'excel';
    case POWERPOINT = 'powerpoint';
    case ACCESS = 'access';
    case WEB = 'web';
}
