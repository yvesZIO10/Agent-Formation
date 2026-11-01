<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

interface PrivateStorageInterface extends FileSystemInterface
{
    public const LOOKUP_KEY = 'private';
}
