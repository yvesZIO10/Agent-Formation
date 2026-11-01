<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version44200;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\FileSystem\FileRemovalOutcome;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

/**
 * US-026: valid path, invalid path, traversal attempt, file outside the
 * allowed area, missing file, symbolic links, directories, logging and audit.
 */
final class SafeFileRemoverTest extends TestCase
{
    private string $sandbox;
    private string $root;
    private string $outside;

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version44200.php';
        $this->sandbox = sys_get_temp_dir() . '/portia-remover-' . bin2hex(random_bytes(4));
        $this->root = $this->sandbox . '/allowed';
        $this->outside = $this->sandbox . '/outside';
        mkdir($this->root . '/nested', 0700, true);
        mkdir($this->outside, 0700, true);
        $this->logs = [];
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->sandbox);
    }

    public function testValidPathInsideTheRootIsRemoved(): void
    {
        $file = $this->touch($this->root . '/nested/report.tmp');

        $outcome = $this->remover()->removeFile($file, FileRemovalPurpose::TEMPORARY);

        self::assertSame(FileRemovalOutcome::REMOVED, $outcome);
        self::assertFileDoesNotExist($file);
        self::assertSame([], $this->logs, 'a successful temporary removal is not logged');
    }

    public function testMissingFileIsReportedNotFailed(): void
    {
        $outcome = $this->remover()->removeFile($this->root . '/nested/absent.tmp', FileRemovalPurpose::TEMPORARY);

        self::assertSame(FileRemovalOutcome::MISSING, $outcome);
        self::assertSame([], $this->logs);
    }

    /**
     * @dataProvider traversalAttempts
     */
    public function testTraversalSequencesAreRefusedEvenWhenTheyWouldResolveInside(string $path): void
    {
        $victim = $this->touch($this->outside . '/victim.txt');
        $inside = $this->touch($this->root . '/nested/inside.txt');

        $outcome = $this->remover()->removeFile(
            str_replace(['{root}', '{outside}'], [$this->root, $this->outside], $path),
            FileRemovalPurpose::TEMPORARY,
        );

        self::assertSame(FileRemovalOutcome::REFUSED_TRAVERSAL, $outcome);
        self::assertFileExists($victim);
        self::assertFileExists($inside);
        self::assertSame('warning', $this->logs[0]['level']);
        self::assertSame('refused_traversal', $this->logs[0]['context']['outcome']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traversalAttempts(): iterable
    {
        yield 'climb out of the root' => ['{root}/nested/../../outside/victim.txt'];
        yield 'climb but stay inside' => ['{root}/nested/../nested/inside.txt'];
        yield 'nul byte' => ["{root}/nested/inside.txt\0.jpg"];
        yield 'directory only' => ['{root}/nested/'];
        yield 'dot' => ['{root}/nested/.'];
        yield 'empty' => [''];
    }

    public function testFileOutsideEveryAllowedRootIsRefusedAndUntouched(): void
    {
        $victim = $this->touch($this->outside . '/victim.txt');

        $outcome = $this->remover()->removeFile($victim, FileRemovalPurpose::TEMPORARY);

        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $outcome);
        self::assertFileExists($victim);
    }

    public function testMissingFileOutsideTheRootIsStillARefusal(): void
    {
        $outcome = $this->remover()->removeFile($this->outside . '/nothing/here.txt', FileRemovalPurpose::TEMPORARY);

        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $outcome);
    }

    public function testSymbolicLinkIsRefusedAndItsTargetPreserved(): void
    {
        $victim = $this->touch($this->outside . '/victim.txt');
        $link = $this->root . '/nested/link.txt';
        symlink($victim, $link);

        $outcome = $this->remover()->removeFile($link, FileRemovalPurpose::TEMPORARY);

        self::assertSame(FileRemovalOutcome::REFUSED_NOT_A_FILE, $outcome);
        self::assertFileExists($victim);
        self::assertTrue(is_link($link));
    }

    public function testSymlinkedParentDirectoryDoesNotEscapeTheRoot(): void
    {
        $victim = $this->touch($this->outside . '/victim.txt');
        symlink($this->outside, $this->root . '/nested/escape');

        $outcome = $this->remover()->removeFile(
            $this->root . '/nested/escape/victim.txt',
            FileRemovalPurpose::TEMPORARY,
        );

        self::assertSame(FileRemovalOutcome::REFUSED_OUTSIDE_ROOT, $outcome);
        self::assertFileExists($victim);
    }

    public function testDirectoryGivenToRemoveFileIsRefused(): void
    {
        $outcome = $this->remover()->removeFile($this->root . '/nested', FileRemovalPurpose::TEMPORARY);

        self::assertSame(FileRemovalOutcome::REFUSED_NOT_A_FILE, $outcome);
        self::assertDirectoryExists($this->root . '/nested');
    }

    public function testRestrictedRootOnlyAllowsTheListedFileNames(): void
    {
        $env = $this->touch($this->root . '/.env');
        $other = $this->touch($this->root . '/composer.json');
        $deep = $this->touch($this->root . '/nested/.env');
        $remover = SafeFileRemover::forRoots(['project' => [$this->root, ['.env']]], $this->logger());

        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            $remover->removeFile($other, FileRemovalPurpose::INSTALLER),
        );
        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            $remover->removeFile($deep, FileRemovalPurpose::INSTALLER),
        );
        self::assertSame(FileRemovalOutcome::REMOVED, $remover->removeFile($env, FileRemovalPurpose::INSTALLER));
        self::assertFileExists($other);
        self::assertFileExists($deep);
    }

    public function testDirectoryTreeIsRemovedWithoutFollowingLinks(): void
    {
        $victimDir = $this->outside . '/keep';
        mkdir($victimDir);
        $victim = $this->touch($victimDir . '/data.txt');
        $plugin = $this->root . '/vendor-plugin';
        mkdir($plugin . '/src', 0700, true);
        $this->touch($plugin . '/composer.json');
        $this->touch($plugin . '/src/Plugin.php');
        symlink($victimDir, $plugin . '/linked-dir');
        symlink($victim, $plugin . '/linked-file');

        $outcome = $this->remover()->removeDirectory($plugin, FileRemovalPurpose::EXTENSION, 'user-1', 'ws-1');

        self::assertSame(FileRemovalOutcome::REMOVED, $outcome);
        self::assertDirectoryDoesNotExist($plugin);
        self::assertFileExists($victim);
        self::assertSame('info', $this->logs[0]['level']);
        self::assertSame(
            [
                'purpose' => 'extension',
                'outcome' => 'removed',
                'root' => 'allowed',
                'file' => 'vendor-plugin',
                'actor_id' => 'user-1',
                'workspace_id' => 'ws-1',
            ],
            $this->logs[0]['context'],
        );
    }

    public function testTheRootItselfAndOutsideDirectoriesCannotBeRemovedAsTrees(): void
    {
        $remover = $this->remover();

        // The root itself is not inside any root: it is never a removable tree.
        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            $remover->removeDirectory($this->root, FileRemovalPurpose::EXTENSION),
        );
        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            $remover->removeDirectory($this->outside, FileRemovalPurpose::EXTENSION),
        );
        self::assertSame(
            FileRemovalOutcome::REFUSED_TRAVERSAL,
            $remover->removeDirectory($this->root . '/nested/..', FileRemovalPurpose::EXTENSION),
        );
        self::assertDirectoryExists($this->root);
        self::assertDirectoryExists($this->outside);
    }

    public function testClearDirectoryEmptiesARootButKeepsItAndTheListedFiles(): void
    {
        $keep = $this->touch($this->root . '/.gitkeep');
        $this->touch($this->root . '/nested/entry.cache');
        $this->touch($this->root . '/top.cache');

        $outcome = $this->remover()->clearDirectory($this->root, FileRemovalPurpose::CACHE, ['.gitkeep']);

        self::assertSame(FileRemovalOutcome::REMOVED, $outcome);
        self::assertDirectoryExists($this->root);
        self::assertFileExists($keep);
        self::assertFileDoesNotExist($this->root . '/top.cache');
        self::assertDirectoryDoesNotExist($this->root . '/nested');
        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            $this->remover()->clearDirectory($this->outside, FileRemovalPurpose::CACHE),
        );
    }

    public function testSensitiveRemovalsAndRefusalsAreAudited(): void
    {
        $connection = $this->auditConnection();
        $remover = SafeFileRemover::forRoots(
            ['allowed' => $this->root],
            $this->logger(),
            $this->auditTrail($connection, [1 => str_repeat('remover-audit-key-', 2)]),
        );
        $artifact = $this->touch($this->root . '/plugin.zip');
        $temporary = $this->touch($this->root . '/scratch.tmp');

        $remover->removeFile($artifact, FileRemovalPurpose::UPLOAD_ARTIFACT, 'admin-7', 'ws-1');
        $remover->removeFile($temporary, FileRemovalPurpose::TEMPORARY);
        $remover->removeFile($this->outside . '/x.txt', FileRemovalPurpose::TEMPORARY);

        $rows = $connection->fetchAllAssociative(
            'SELECT event_type, outcome, actor_type, subject_type, metadata'
                . ' FROM security_audit_log ORDER BY sequence_id',
        );
        self::assertCount(2, $rows, 'sensitive removal and refusal are audited, temporary removal is not');
        self::assertSame(['file.delete', 'removed', 'user', 'file'], array_values(array_slice($rows[0], 0, 4)));
        self::assertSame(
            ['file.delete',
            'refused_outside_root',
            'system',
            'file'],
            array_values(array_slice($rows[1], 0, 4)),
        );
        self::assertSame('upload_artifact', json_decode((string) $rows[0]['metadata'], true)['purpose'] ?? null);
        self::assertStringNotContainsString($this->outside, (string) $rows[1]['metadata']);
    }

    public function testAuditFailureNeverBlocksTheRemoval(): void
    {
        // No keyring configured: record() throws, as in a misconfigured environment.
        $remover = SafeFileRemover::forRoots(
            ['allowed' => $this->root],
            $this->logger(),
            $this->auditTrail($this->auditConnection(), []),
        );
        $artifact = $this->touch($this->root . '/plugin.zip');

        $outcome = $remover->removeFile($artifact, FileRemovalPurpose::UPLOAD_ARTIFACT, 'admin-7');

        self::assertSame(FileRemovalOutcome::REMOVED, $outcome);
        self::assertFileDoesNotExist($artifact);
        self::assertSame('error', end($this->logs)['level']);
    }

    /**
     * C2-16: the "temporary" area is a directory of the application under
     * the system one, not the whole of /tmp. Before this correction any
     * file under sys_get_temp_dir() could be removed as "temporary".
     */
    public function testDefaultConstructionOnlyAllowsTheApplicationTemporaryDirectory(): void
    {
        $remover = new SafeFileRemover();
        $temporary = $remover->temporaryFile('portia-');
        $elsewhere = tempnam(sys_get_temp_dir(), 'portia-');
        $victim = $this->touch($this->outside . '/victim.txt');

        self::assertStringStartsWith(rtrim(sys_get_temp_dir(), '/') . '/avatawork-', $remover->temporaryDirectory());
        self::assertStringStartsWith($remover->temporaryDirectory() . '/', (string) $temporary);
        self::assertSame(
            FileRemovalOutcome::REMOVED,
            $remover->removeFile((string) $temporary, FileRemovalPurpose::TEMPORARY),
        );
        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            $remover->removeFile((string) $elsewhere, FileRemovalPurpose::TEMPORARY),
            'a file written directly under the system temporary directory is not ours to remove',
        );
        @unlink((string) $elsewhere);
        // The sandbox lives under the system temporary directory too, so an
        // explicit root is what keeps other areas out of reach.
        self::assertSame(
            FileRemovalOutcome::REFUSED_OUTSIDE_ROOT,
            SafeFileRemover::forRoots(['allowed' => $this->root])->removeFile($victim, FileRemovalPurpose::TEMPORARY),
        );
    }

    private function auditConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version44200($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        return $connection;
    }

    /** @param array<int, string> $keyring */
    private function auditTrail(Connection $connection, array $keyring): SecurityAuditTrail
    {
        return new SecurityAuditTrail(
            $connection,
            '0123456789abcdef0123456789abcdef01234567',
            $keyring,
            1,
        );
    }

    private function remover(): SafeFileRemover
    {
        return SafeFileRemover::forRoots(['allowed' => $this->root], $this->logger());
    }

    private function logger(): AbstractLogger
    {
        $logs = &$this->logs;

        return new class ($logs) extends AbstractLogger {
            /** @param list<array{level: string, message: string, context: array<string, mixed>}> $logs */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }

    private function touch(string $path): string
    {
        file_put_contents($path, 'x');

        return $path;
    }

    private function deleteRecursively(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach ((array) scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->deleteRecursively($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
