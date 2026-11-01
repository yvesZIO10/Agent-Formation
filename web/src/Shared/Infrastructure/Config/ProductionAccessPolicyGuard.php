<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use Access\Domain\ValueObjects\AccessPolicyMode;
use DateTimeImmutable;

/**
 * In production, ACCESS_POLICY_MODE=shadow lets every workspace member read
 * and edit every folder, whatever its sharing says. It stays possible for a
 * rollback, but it is reported once a day, in the PHP error log (the
 * container's start shows it) and in a dated file of the log directory.
 * A server whose .env was copied from the former .env.example still carries
 * the explicit line: the new default does not protect it.
 */
final class ProductionAccessPolicyGuard
{
    public function warning(string $environment, AccessPolicyMode $mode): ?string
    {
        if (strtolower(trim($environment)) !== 'prod' || $mode === AccessPolicyMode::ENFORCE) {
            return null;
        }

        return 'ACCESS_POLICY_MODE=shadow in production: every workspace member reads and edits '
            . 'every folder, whatever its sharing. Remove the line or set it to enforce.';
    }

    public function trace(string $message, string $logDirectory, DateTimeImmutable $today): void
    {
        $marker = rtrim($logDirectory, '/') . '/production-access-shadow-'
            . $today->format('Y-m-d') . '.log';
        if (is_file($marker)) {
            return;
        }

        $line = sprintf('[%s] security.WARNING: %s', $today->format(DATE_ATOM), $message);
        error_log($line);

        if (is_dir($logDirectory) && is_writable($logDirectory)) {
            file_put_contents($marker, $line . PHP_EOL, LOCK_EX);
        }
    }
}
