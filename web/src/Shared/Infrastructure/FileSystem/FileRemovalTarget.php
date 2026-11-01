<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

/**
 * A path that resolved inside one of the allowed removal roots.
 */
final class FileRemovalTarget
{
    public function __construct(
        public readonly string $rootLabel,
        public readonly string $rootPath,
        public readonly string $absolutePath,
    ) {
    }

    /** Path relative to its root, safe to put in logs. */
    public function relativePath(): string
    {
        return ltrim(substr($this->absolutePath, strlen($this->rootPath)), '/\\');
    }
}
