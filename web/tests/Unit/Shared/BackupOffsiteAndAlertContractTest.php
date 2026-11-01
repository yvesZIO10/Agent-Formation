<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * Lot 2 of the backup scripts: C2-07 (user files of a bucket copied into the
 * off-site bucket, versioned or not), C2-08 (alert and retention required,
 * dump encrypted on the fly, restoration failure alerted) and C2-09 (the CI
 * really runs a backup then a restoration).
 */
final class BackupOffsiteAndAlertContractTest extends TestCase
{
    private const DIRECTORY = 'scripts/backup';

    /** C2-08: a backup nobody hears about and sets that pile up for ever are refused by the configuration. */
    public function testAlertCommandAndRetentionAreRequired(): void
    {
        $base = [
            'BACKUP_PROJECT_DIR=' . $this->root(),
            'BACKUP_DIR=/nonexistent/backups',
            'BACKUP_PASSPHRASE_FILE=/nonexistent/passphrase',
        ];

        $none = $this->loadConfiguration($base);
        self::assertSame(2, $none['code']);
        self::assertStringContainsString('BACKUP_ALERT_COMMAND is required', $none['output']);

        $noRetention = $this->loadConfiguration([...$base, "BACKUP_ALERT_COMMAND='true'"]);
        self::assertSame(2, $noRetention['code']);
        self::assertStringContainsString('BACKUP_RETENTION_DAYS is required', $noRetention['output']);

        $zero = $this->loadConfiguration([...$base, "BACKUP_ALERT_COMMAND='true'", 'BACKUP_RETENTION_DAYS=0']);
        self::assertSame(2, $zero['code'], 'a retention of zero days keeps nothing');

        $complete = $this->loadConfiguration([...$base, "BACKUP_ALERT_COMMAND='true'", 'BACKUP_RETENTION_DAYS=30']);
        self::assertSame(0, $complete['code'], $complete['output']);
    }

    /** C2-08: the dump streams into GnuPG; no file in clear, not even in the database container. */
    public function testTheDumpIsEncryptedOnTheFlyAndARestorationFailureAlerts(): void
    {
        $backup = $this->read('backup.sh');
        self::assertMatchesRegularExpression(
            '/mysqldump[^\n]*\n(?:[^\n]*\n){0,6}\s*\| gzip -6 \\\\\n(?:[^\n]*\n){0,1}\s*\| encrypt >/s',
            $backup,
        );
        self::assertDoesNotMatchRegularExpression('/mysqldump[^\n]*> *\/?tmp/', $backup);
        self::assertStringNotContainsString('DUMP=', $backup, 'no dump file is written anywhere');
        // The scratch load reads the dump through a pipe before encryption, so it
        // works with a public key too; a passphrase set is also read back.
        self::assertStringContainsString('mkfifo "$INTEGRITY/verify.pipe"', $backup);
        self::assertStringContainsString('wait "$VERIFY_JOB" || fail', $backup);
        self::assertStringContainsString('decrypt < "$WORK/database.sql.gz.gpg" | gzip --test', $backup);
        self::assertStringContainsString('vault prune "$BACKUP_RETENTION_DAYS"', $backup);
        self::assertStringContainsString('rm -rf "${BACKUP_DIR:?}/$stamp"', $backup);

        $restore = $this->read('restore.sh');
        // Every failure alerts, inside a function or by an explicit exit.
        self::assertStringContainsString("set -E\n", $restore);
        self::assertStringContainsString('trap finish EXIT', $restore);
        $trap = '/finish\(\) \{\n(?:.*\n){0,5}.*alert "Avatawork restore: /';
        self::assertMatchesRegularExpression($trap, $restore);
        // The data is decrypted on its way to the database, never into a file.
        self::assertStringContainsString('decrypt < "$SET/database.sql.gz.gpg" | gzip --decompress --stdout |', $restore);
        self::assertDoesNotMatchRegularExpression('/decrypt < [^\n]*> "\$PLAIN/', $restore);
    }

    /** C2-07: with the object storage, the user files are copied into the off-site bucket, versioned or not. */
    public function testObjectStorageFilesAreMirroredOffSiteWithoutRequiringVersioning(): void
    {
        $backup = $this->read('backup.sh');
        self::assertStringContainsString('vault mirror-files "$STAMP"', $backup);
        self::assertStringContainsString('FILES_PROTECTION="offsite-mirror"', $backup);
        foreach (['lib.sh', 'backup.sh', 'restore.sh', 'check.sh', 'backup.env.example'] as $file) {
            self::assertStringNotContainsString('REQUIRE_BUCKET_VERSIONING', $this->read($file), $file);
        }
        self::assertStringContainsString('vault restore-files "$STAMP"', $this->read('restore.sh'));
        self::assertStringContainsString('files_protection": "none"', $this->read('check.sh'));
    }

    /** C2-09: the CI really runs a backup then a restoration on a throwaway stack and compares them. */
    public function testTheCiRunsABackupThenARestoration(): void
    {
        $workflow = (string) file_get_contents($this->root() . '/.github/workflows/ci.yml');
        $start = strpos($workflow, "\n  docker-stack:\n");
        self::assertIsInt($start, 'the docker-stack job is missing');
        $job = substr($workflow, $start);

        self::assertStringContainsString('scripts/first-start.sh --production', $job);
        self::assertStringContainsString('scripts/backup/backup.sh', $job);
        self::assertStringContainsString('scripts/backup/check.sh', $job);
        self::assertStringContainsString('DROP DATABASE', $job);
        self::assertStringContainsString('scripts/backup/restore.sh --latest --yes --replace-existing', $job);
        self::assertStringContainsString('grep -q "identical to the backup"', $job);
        self::assertStringContainsString('cmp - "$RUNNER_TEMP/ci-proof.txt"', $job);
        self::assertStringContainsString('/api/auth/basic', $job);
    }

    /**
     * Sources lib.sh with a configuration file and runs load_configuration.
     *
     * @param list<string> $lines
     * @return array{code: int, output: string}
     */
    private function loadConfiguration(array $lines): array
    {
        $file = tempnam(sys_get_temp_dir(), 'backup-env');
        self::assertIsString($file);
        file_put_contents($file, implode("\n", $lines) . "\n");
        chmod($file, 0600);
        $command = sprintf(
            'BACKUP_CONFIG=%s bash -c %s 2>&1',
            escapeshellarg($file),
            escapeshellarg('. ' . $this->path('lib.sh') . ' && load_configuration'),
        );
        exec($command, $output, $code);
        unlink($file);

        return ['code' => $code, 'output' => implode("\n", $output)];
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
