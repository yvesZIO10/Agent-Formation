<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use DateTimeImmutable;
use RuntimeException;

/**
 * Production runs on MySQL (US-056). With ENVIRONMENT=prod, startup is
 * refused unless DB_DRIVER is "mysql". SQLite is tolerated only through a
 * dated and approved exception, which is traced once a day.
 */
final class ProductionDatabaseGuard
{
    public const EXCEPTION_VARIABLE = 'PRODUCTION_SQLITE_EXCEPTION';

    private const EXPECTED_FORMAT = 'reference=<ticket>; approver=<name>; expires=YYYY-MM-DD';

    /**
     * @return string|null The exception in force, to be traced by the
     * caller; null when the configuration needs none.
     */
    public function assertSafe(
        string $environment,
        string $driver,
        string $exception,
        DateTimeImmutable $today,
    ): ?string {
        if (strtolower(trim($environment)) !== 'prod') {
            return null;
        }

        $driver = strtolower(trim($driver));
        if ($driver === 'mysql') {
            return null;
        }

        if ($driver !== 'sqlite' || trim($exception) === '') {
            throw new RuntimeException(
                'Unsafe production configuration: DB_DRIVER must be "mysql" '
                . '(SQLite is reserved for development, tests and installation).'
            );
        }

        $fields = $this->parse($exception);
        if ($fields['expires'] < $today->format('Y-m-d')) {
            throw new RuntimeException(sprintf(
                'Unsafe production configuration: the SQLite exception %s expired on %s.',
                $fields['reference'],
                $fields['expires'],
            ));
        }

        return sprintf(
            'SQLite is used in production under exception %s, approved by %s, valid until %s.',
            $fields['reference'],
            $fields['approver'],
            $fields['expires'],
        );
    }

    /**
     * Records the exception once a day: in the PHP error log and in a dated
     * file of the log directory.
     */
    public function trace(string $message, string $logDirectory, DateTimeImmutable $today): void
    {
        $marker = rtrim($logDirectory, '/') . '/production-sqlite-exception-'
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

    /** @return array{reference: string, approver: string, expires: string} */
    private function parse(string $exception): array
    {
        $fields = ['reference' => '', 'approver' => '', 'expires' => ''];

        foreach (explode(';', $exception) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = strtolower(trim($parts[0]));
            if (isset($fields[$name], $parts[1])) {
                $fields[$name] = trim($parts[1]);
            }
        }

        if (in_array('', $fields, true) || !$this->isDate($fields['expires'])) {
            throw new RuntimeException(sprintf(
                'Unsafe production configuration: %s is invalid, expected "%s".',
                self::EXCEPTION_VARIABLE,
                self::EXPECTED_FORMAT,
            ));
        }

        return $fields;
    }

    private function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) !== 1) {
            return false;
        }

        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
    }
}
