<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

use Easy\Container\Attributes\Inject;
use FilesystemIterator;
use Psr\Log\LoggerInterface;
use RuntimeException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use SplFileInfo;
use Throwable;

/**
 * Single entry point for deleting local files (US-024).
 *
 * Every deletion is confined to an allowed root (system temporary directory,
 * cache, extensions, artifacts, and the installer's .env only) by
 * {@see FileRemovalPathResolver}, refused on traversal sequences and on
 * symbolic links, and reported: refusals and failures are always logged and
 * audited, successful deletions of sensitive files as well (US-025).
 *
 * Callers never delete from raw user input: they pass paths the application
 * built itself, and this class enforces that they still resolve where they
 * are supposed to. No method throws; the outcome tells what happened.
 */
final class SafeFileRemover
{
    private const LOG_PATH_LIMIT = 255;

    /** Purposes whose successful removals are logged and audited too. */
    private const SENSITIVE_PURPOSES = ['upload_artifact', 'extension', 'installer'];

    private const SUCCESS_OUTCOMES = ['removed', 'missing'];

    private FileRemovalPathResolver $resolver;

    private string $temporaryDir;

    public function __construct(
        #[Inject('config.dirs.root')]
        ?string $projectDir = null,
        #[Inject('config.dirs.cache')]
        ?string $cacheDir = null,
        #[Inject('config.dirs.extensions')]
        ?string $extensionsDir = null,
        #[Inject('config.dirs.artifacts')]
        ?string $artifactsDir = null,
        private ?LoggerInterface $logger = null,
        private ?SecurityAuditTrail $audit = null,
        ?string $temporaryDir = null,
    ) {
        $this->resolver = new FileRemovalPathResolver();
        $this->temporaryDir = $temporaryDir ?? $this->applicationTemporaryDirectory();
        $this->resolver->addRoot('temporary', $this->temporaryDir);
        $this->resolver->addRoot('cache', $cacheDir);
        $this->resolver->addRoot('extensions', $extensionsDir);
        $this->resolver->addRoot('artifacts', $artifactsDir);
        // The project directory is not a deletion area: only the installer
        // may remove the .env it just generated, directly under the root.
        $this->resolver->addRoot('project', $projectDir, ['.env']);
    }

    /**
     * The directory where the application writes its temporary files: a
     * sub-directory of the system one, private to the process owner, so
     * the "temporary" deletion area covers the application's files only
     * (C2-16), not everything under /tmp.
     */
    public function temporaryDirectory(): string
    {
        return $this->temporaryDir;
    }

    /**
     * Creates a temporary file in the application directory, as tempnam()
     * does in the system one. Callers hand the path back to removeFile().
     */
    public function temporaryFile(string $prefix): string|false
    {
        return tempnam($this->temporaryDir, $prefix);
    }

    private function applicationTemporaryDirectory(): string
    {
        $directory = rtrim(sys_get_temp_dir(), '/\\') . '/avatawork-' . getmyuid();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the temporary directory ' . $directory);
        }

        return $directory;
    }

    /**
     * Builds a remover confined to explicit roots (tests, scripts).
     *
     * @param array<string, string|array{0: string, 1: list<string>}> $roots
     *        label => directory, or [directory, allowed file names]
     */
    public static function forRoots(
        array $roots,
        ?LoggerInterface $logger = null,
        ?SecurityAuditTrail $audit = null,
    ): self {
        $remover = new self(null, null, null, null, $logger, $audit);
        $remover->resolver = new FileRemovalPathResolver();
        foreach ($roots as $label => $definition) {
            $path = is_array($definition) ? $definition[0] : $definition;
            $names = is_array($definition) ? $definition[1] : null;
            $remover->resolver->addRoot((string) $label, $path, $names);
        }

        return $remover;
    }

    /**
     * Deletes one regular file.
     */
    public function removeFile(
        string $path,
        FileRemovalPurpose $purpose,
        ?string $actorId = null,
        ?string $workspaceId = null,
    ): FileRemovalOutcome {
        $target = $this->resolver->resolve($path);
        if ($target instanceof FileRemovalOutcome) {
            $this->report($target, $purpose, 'none', $this->loggable($path), $actorId, $workspaceId);

            return $target;
        }

        $outcome = $this->resolver->classifyFile($target->absolutePath)
            ?? $this->unlinkQuietly($target->absolutePath);
        $this->report($outcome, $purpose, $target->rootLabel, $target->relativePath(), $actorId, $workspaceId);

        return $outcome;
    }

    /**
     * Deletes a directory tree strictly inside an open root. Symbolic links
     * inside the tree are removed as links, never followed.
     */
    public function removeDirectory(
        string $path,
        FileRemovalPurpose $purpose,
        ?string $actorId = null,
        ?string $workspaceId = null,
    ): FileRemovalOutcome {
        $target = $this->resolver->resolve($path);
        if ($target instanceof FileRemovalOutcome) {
            $this->report($target, $purpose, 'none', $this->loggable($path), $actorId, $workspaceId);

            return $target;
        }

        $outcome = $this->resolver->classifyDirectory($target)
            ?? $this->deleteTree($target->absolutePath);
        $this->report($outcome, $purpose, $target->rootLabel, $target->relativePath(), $actorId, $workspaceId);

        return $outcome;
    }

    /**
     * Empties a directory that is itself an open root (for example the cache
     * directory), keeping the directory and the listed file names.
     *
     * @param list<string> $keep file names to preserve
     */
    public function clearDirectory(
        string $path,
        FileRemovalPurpose $purpose,
        array $keep = [],
    ): FileRemovalOutcome {
        $root = $this->resolver->openRootOf($path);
        if ($root === null) {
            $outcome = FileRemovalOutcome::REFUSED_OUTSIDE_ROOT;
            $this->report($outcome, $purpose, 'none', $this->loggable($path), null, null);

            return $outcome;
        }

        $outcome = $this->deleteChildren((string) realpath($path), $keep)
            ? FileRemovalOutcome::REMOVED
            : FileRemovalOutcome::FAILED;
        $this->report($outcome, $purpose, $root['label'], '', null, null);

        return $outcome;
    }

    private function deleteTree(string $directory): FileRemovalOutcome
    {
        $childrenRemoved = $this->deleteChildren($directory, []);

        return $this->rmdirQuietly($directory) && $childrenRemoved
            ? FileRemovalOutcome::REMOVED
            : FileRemovalOutcome::FAILED;
    }

    /**
     * @param list<string> $keep
     */
    private function deleteChildren(string $directory, array $keep): bool
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        $success = true;

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if (in_array($entry->getFilename(), $keep, true)) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                // May legitimately stay when it still holds a kept file.
                $this->rmdirQuietly($entry->getPathname());
                continue;
            }
            $success = $this->unlinkQuietly($entry->getPathname()) === FileRemovalOutcome::REMOVED && $success;
        }

        return $success;
    }

    /**
     * The only unlink() of the application: the path was resolved inside an
     * allowed root, or enumerated inside a root-confined tree, by the caller.
     * The application turns warnings into exceptions, hence the catch.
     */
    private function unlinkQuietly(string $absolutePath): FileRemovalOutcome
    {
        try {
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            $removed = unlink($absolutePath);
        } catch (Throwable) {
            $removed = false;
        }

        return $removed ? FileRemovalOutcome::REMOVED : FileRemovalOutcome::FAILED;
    }

    private function rmdirQuietly(string $directory): bool
    {
        try {
            return rmdir($directory);
        } catch (Throwable) {
            return false;
        }
    }

    private function report(
        FileRemovalOutcome $outcome,
        FileRemovalPurpose $purpose,
        string $rootLabel,
        string $file,
        ?string $actorId,
        ?string $workspaceId,
    ): void {
        $sensitive = in_array($purpose->value, self::SENSITIVE_PURPOSES, true);
        $success = in_array($outcome->value, self::SUCCESS_OUTCOMES, true);
        $context = [
            'purpose' => $purpose->value,
            'outcome' => $outcome->value,
            'root' => $rootLabel,
            'file' => $file,
            'actor_id' => $actorId,
            'workspace_id' => $workspaceId,
        ];

        if (!$success) {
            $this->logger?->warning('File removal refused or failed', $context);
        } elseif ($sensitive) {
            $this->logger?->info('File removed', $context);
        }

        if ($sensitive || !$success) {
            $this->audit($outcome, $purpose, $rootLabel, $file, $actorId, $workspaceId);
        }
    }

    private function audit(
        FileRemovalOutcome $outcome,
        FileRemovalPurpose $purpose,
        string $rootLabel,
        string $file,
        ?string $actorId,
        ?string $workspaceId,
    ): void {
        if ($this->audit === null) {
            return;
        }

        try {
            $this->audit->record(
                'file.delete',
                $outcome->value,
                $actorId === null ? 'system' : 'user',
                $actorId,
                'file',
                $rootLabel . ':' . $file,
                $workspaceId,
                ['purpose' => $purpose->value, 'root' => $rootLabel],
            );
        } catch (Throwable $exception) {
            $this->logger?->error('File removal could not be audited', [
                'exception' => $exception::class,
                'outcome' => $outcome->value,
                'file' => $file,
            ]);
        }
    }

    private function loggable(string $path): string
    {
        return mb_strimwidth(str_replace("\0", '\\0', $path), 0, self::LOG_PATH_LIMIT, '…');
    }
}
