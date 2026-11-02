<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

use League\Flysystem\Filesystem;

final class PrivateStorage extends Filesystem implements PrivateStorageInterface
{
}
