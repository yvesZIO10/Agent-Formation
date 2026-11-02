<?php

declare(strict_types=1);

namespace User\Application\Services;

use RuntimeException;

/**
 * Raised when the ADMIN_* environment variables cannot be used safely.
 * Messages never include the configured password.
 */
final class DefaultAdminConfigurationException extends RuntimeException
{
}
