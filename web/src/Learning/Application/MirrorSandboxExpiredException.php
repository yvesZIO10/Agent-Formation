<?php

declare(strict_types=1);

namespace Learning\Application;

use RuntimeException;

/**
 * Thrown when an ephemeral DemoBox Mirror Niveau 2 sandbox session has reached
 * its hard 10-minute (600 s) duration cap or has already been closed.
 */
final class MirrorSandboxExpiredException extends RuntimeException
{
}
