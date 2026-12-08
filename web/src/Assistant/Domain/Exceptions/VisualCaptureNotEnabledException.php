<?php

declare(strict_types=1);

namespace Assistant\Domain\Exceptions;

use RuntimeException;

/**
 * Lot 16, PR 16.3: Thrown when a Copilot resolution request attempts explicit visual capture
 * on a web channel (always forbidden) or on a desktop channel without enterprise opt-in.
 */
final class VisualCaptureNotEnabledException extends RuntimeException
{
}
