<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

/**
 * Confines removal paths to a set of allowed roots.
 *
 * A root is a real directory; an optional list of file names restricts it
 * to those names directly under the root (used for the installer's .env).
 * Paths are resolved with realpath() on their parent directory, so symbolic
 * links in the directory chain cannot escape a root, and any ".." segment is
 * refused outright even when it would resolve inside.
 */
final class FileRemovalPathResolver
{
    /** @var list<array{label: string, path: string, names: ?list<string>}> */
    private array $roots = [];

    /**
     * Roots declared before their directory existed (the plugin artifacts
     * directory is created by the first upload): registered as soon as they
     * appear. Skipped for good, they made every later removal there a silent
     * refusal until the next restart (review of 15/10).
     *
     * @var list<array{label: string, path: string, names: ?list<string>}>
     */
    private array $pending = [];

    /**
     * @param list<string>|null $names allowed file names directly under the
     *        root; null means any file at any depth
     */
    public function addRoot(string $label, ?string $path, ?array $names = null): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $real = realpath($path);
        if ($real === false) {
            $this->pending[] = ['label' => $label, 'path' => $path, 'names' => $names];

            return;
        }

        // A deletion area is a directory of the application, never the
        // root of the file system or of a drive: such a root would make
        // every absolute path "inside" it (C2-16).
        $root = rtrim($real, '/\\');
        if ($root === '' || preg_match('/\A[A-Za-z]:\z/', $root) === 1) {
            return;
        }

        $this->roots[] = ['label' => $label, 'path' => $root, 'names' => $names];
        usort(
            $this->roots,
            static fn (array $left, array $right): int => strlen($right['path']) <=> strlen($left['path']),
        );
    }

    public function resolve(string $path): FileRemovalTarget|FileRemovalOutcome
    {
        $this->registerPendingRoots();

        if ($this->isMalformed($path)) {
            return FileRemovalOutcome::REFUSED_TRAVERSAL;
        }

        $parent = realpath(dirname($path));
        if ($parent === false) {
            return $this->isLexicallyInsideAnyRoot(dirname($path))
                ? FileRemovalOutcome::MISSING
                : FileRemovalOutcome::REFUSED_OUTSIDE_ROOT;
        }

        $name = basename($path);
        $root = $this->rootContaining($parent);
        if ($root === null || !$this->allowsName($root, $parent, $name)) {
            return FileRemovalOutcome::REFUSED_OUTSIDE_ROOT;
        }

        return new FileRemovalTarget($root['label'], $root['path'], $parent . DIRECTORY_SEPARATOR . $name);
    }

    /**
     * The open root a directory belongs to (or is), for whole-directory
     * operations such as clearing the cache. Restricted roots never qualify.
     *
     * @return array{label: string, path: string, names: ?list<string>}|null
     */
    public function openRootOf(string $directory): ?array
    {
        $this->registerPendingRoots();

        if (is_link($directory)) {
            return null;
        }

        $real = realpath($directory);
        if ($real === false || !is_dir($real)) {
            return null;
        }

        $root = $this->rootContaining($real);

        return $root === null || $root['names'] !== null ? null : $root;
    }

    /** @return FileRemovalOutcome|null null when the path is a deletable regular file */
    public function classifyFile(string $absolutePath): ?FileRemovalOutcome
    {
        if (is_link($absolutePath)) {
            return FileRemovalOutcome::REFUSED_NOT_A_FILE;
        }
        if (!file_exists($absolutePath)) {
            return FileRemovalOutcome::MISSING;
        }

        return is_file($absolutePath) ? null : FileRemovalOutcome::REFUSED_NOT_A_FILE;
    }

    /** @return FileRemovalOutcome|null null when the target is a deletable directory tree */
    public function classifyDirectory(FileRemovalTarget $target): ?FileRemovalOutcome
    {
        $path = $target->absolutePath;
        if (is_link($path)) {
            return FileRemovalOutcome::REFUSED_NOT_A_FILE;
        }
        if (!file_exists($path)) {
            return FileRemovalOutcome::MISSING;
        }

        return is_dir($path) ? null : FileRemovalOutcome::REFUSED_NOT_A_FILE;
    }

    private function registerPendingRoots(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $root) {
            $this->addRoot($root['label'], $root['path'], $root['names']);
        }
    }

    private function isMalformed(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_ends_with($path, '/') || str_ends_with($path, '\\')) {
            return true;
        }

        $segments = explode('/', str_replace('\\', '/', $path));
        $name = basename($path);

        return in_array('..', $segments, true) || $name === '' || $name === '.' || $name === '..';
    }

    /**
     * @param array{label: string, path: string, names: ?list<string>} $root
     */
    private function allowsName(array $root, string $parent, string $name): bool
    {
        if ($root['names'] === null) {
            return true;
        }

        return $parent === $root['path'] && in_array($name, $root['names'], true);
    }

    /**
     * @return array{label: string, path: string, names: ?list<string>}|null
     */
    private function rootContaining(string $realDirectory): ?array
    {
        foreach ($this->roots as $root) {
            if (
                $realDirectory === $root['path']
                || str_starts_with($realDirectory, $root['path'] . DIRECTORY_SEPARATOR)
            ) {
                return $root;
            }
        }

        return null;
    }

    private function isLexicallyInsideAnyRoot(string $directory): bool
    {
        $normalized = rtrim(str_replace('\\', '/', $directory), '/');
        foreach ($this->roots as $root) {
            $rootPath = str_replace('\\', '/', $root['path']);
            if ($normalized === $rootPath || str_starts_with($normalized, $rootPath . '/')) {
                return true;
            }
        }

        return false;
    }
}
