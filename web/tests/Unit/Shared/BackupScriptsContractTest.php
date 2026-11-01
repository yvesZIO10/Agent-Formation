<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-080 to US-083: what the backup scripts promise, read from their source.
 * Their behaviour is proven by the restoration test (US-084).
 */
final class BackupScriptsContractTest extends TestCase
{
    private const DIRECTORY = 'scripts/backup';

    /** Variables of the scripts themselves, not of their configuration. */
    private const INTERNAL = [
        'BACKUP_CONFIG',
        'BACKUP_ALERTED',
        'BACKUP_ALERT_MESSAGE',
        'BACKUP_GNUPGHOME',
        'BACKUP_STAMP_PATTERN',
    ];

    /** Written in clear on purpose: they hold no data of the application. */
    private const CLEAR_ARTIFACTS = ['manifest.json', 'SHA256SUMS'];

    public function testScriptsCanBeRun(): void
    {
        foreach (['backup.sh', 'restore.sh', 'check.sh'] as $script) {
            self::assertTrue(
                is_executable($this->path($script)),
                $script . ' must be executable (git update-index --chmod=+x)',
            );
            self::assertStringStartsWith("#!/usr/bin/env bash\n", $this->read($script));
        }

        self::assertStringContainsString('set -euo pipefail', $this->read('lib.sh'));
        self::assertStringContainsString('umask 077', $this->read('lib.sh'));
    }

    public function testDatabaseDumpIsOneConsistentSnapshot(): void
    {
        self::assertStringContainsString('--single-transaction', $this->read('backup.sh'));
        self::assertStringContainsString('-- Dump completed', $this->read('backup.sh'));
    }

    public function testNoArtifactLeavesTheServerInClear(): void
    {
        $written = [];
        foreach (explode("\n", $this->read('backup.sh')) as $line) {
            if (preg_match('#>\s*"\$WORK/([A-Za-z0-9._-]+)"#', $line, $match) !== 1) {
                continue;
            }

            $written[] = $match[1];
            if (in_array($match[1], self::CLEAR_ARTIFACTS, true)) {
                continue;
            }

            self::assertStringContainsString('| encrypt >', $line, $match[1] . ' must be encrypted');
            self::assertStringEndsWith('.gpg', $match[1]);
        }

        self::assertContains('database.sql.gz.gpg', $written);
        self::assertContains('files.tar.gz.gpg', $written);
        self::assertContains('integrity.tar.gz.gpg', $written);
        self::assertStringContainsString('a backup is never written in clear', $this->read('lib.sh'));
    }

    public function testNoDurationIsDecidedByTheTemplate(): void
    {
        $template = $this->read('backup.env.example');

        // Retention and maximum age follow from decisions of the acquirer
        // (US-086): the template carries no default.
        self::assertMatchesRegularExpression('/^BACKUP_RETENTION_DAYS=$/m', $template);
        self::assertMatchesRegularExpression('/^BACKUP_MAX_AGE_HOURS=$/m', $template);
        self::assertDoesNotMatchRegularExpression(
            '/BACKUP_(RETENTION_DAYS|MAX_AGE_HOURS):-[^}]/',
            $this->scripts(),
            'The scripts must not fall back to a duration of their own.',
        );
    }

    public function testTemplateContainsNoSecret(): void
    {
        $template = $this->read('backup.env.example');

        self::assertMatchesRegularExpression('/^BACKUP_S3_SECRET_ACCESS_KEY=$/m', $template);
        self::assertMatchesRegularExpression('/^BACKUP_S3_ACCESS_KEY_ID=$/m', $template);
        self::assertMatchesRegularExpression('/^BACKUP_ALERT_COMMAND=$/m', $template);
        self::assertMatchesRegularExpression('/^BACKUP_INCLUDE_CONFIGURATION=false$/m', $template);
    }

    public function testEveryVariableReadByTheScriptsIsDocumented(): void
    {
        preg_match_all('/\$\{?(BACKUP_[A-Z0-9_]+)/', $this->scripts(), $read);
        preg_match_all('/^#?\s*(BACKUP_[A-Z0-9_]+)=/m', $this->read('backup.env.example'), $documented);

        $missing = array_diff(array_unique($read[1]), $documented[1], self::INTERNAL);

        self::assertSame([], array_values($missing), 'Undocumented variables: ' . implode(', ', $missing));
    }

    public function testEveryVaultVariableReachesTheCommand(): void
    {
        $container = (string) file_get_contents($this->root() . '/bootstrap/container.php');
        preg_match_all('/[\'"](BACKUP_S3_[A-Z0-9_]+)[\'"]/', $container, $configured);
        self::assertNotEmpty($configured[1]);

        foreach (array_unique($configured[1]) as $variable) {
            self::assertMatchesRegularExpression(
                '/-e ' . $variable . '\b/',
                $this->read('lib.sh'),
                $variable . ' is read by the application but not given to app:backup:vault',
            );
        }
    }

    public function testScheduledUnitsRunTheScripts(): void
    {
        $units = [
            'avatawork-backup' => 'backup.sh',
            'avatawork-backup-check' => 'check.sh',
        ];

        foreach ($units as $unit => $script) {
            $service = $this->read('systemd/' . $unit . '.service');
            $timer = $this->read('systemd/' . $unit . '.timer');

            self::assertMatchesRegularExpression('#^ExecStart=\S+/scripts/backup/' . $script . '$#m', $service);
            self::assertMatchesRegularExpression('/^Environment=BACKUP_CONFIG=\S+$/m', $service);
            self::assertMatchesRegularExpression('/^OnCalendar=.+$/m', $timer);
            self::assertMatchesRegularExpression('/^Persistent=true$/m', $timer);
            self::assertStringContainsString('EXAMPLE VALUE', $timer);
        }
    }

    private function scripts(): string
    {
        $source = '';
        foreach (['lib.sh', 'backup.sh', 'restore.sh', 'check.sh'] as $script) {
            $source .= $this->read($script);
        }

        return $source;
    }

    private function read(string $name): string
    {
        $contents = file_get_contents($this->path($name));
        self::assertIsString($contents, $name);

        return $contents;
    }

    private function path(string $name): string
    {
        return $this->root() . '/' . self::DIRECTORY . '/' . $name;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
