<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

enum AccountOrigin: string
{
    case LOCAL = 'local';
}
