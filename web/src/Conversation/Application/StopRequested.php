<?php

declare(strict_types=1);

namespace Conversation\Application;

use RuntimeException;

/** The creator pressed stop: the turn ends where Claude was. */
final class StopRequested extends RuntimeException
{
}
