<?php

declare(strict_types=1);

namespace Ai\Application\Voice;

use RuntimeException;

/** The provider did not speak: its message for the back office, never its key. */
final class VoiceUnavailable extends RuntimeException
{
}
