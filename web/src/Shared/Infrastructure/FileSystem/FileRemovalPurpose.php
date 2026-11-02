<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

/**
 * Why a local file is being deleted. Sensitive purposes (upload artifacts,
 * extensions, installer) are always logged and recorded in the security audit
 * trail by SafeFileRemover; the others only when a removal is refused or fails.
 */
enum FileRemovalPurpose: string
{
    /** Scratch file created by the application itself (tempnam, uploads in transit). */
    case TEMPORARY = 'temporary';

    /** Application cache under var/cache. */
    case CACHE = 'cache';

    /** Archive uploaded by an administrator (plugin or update package). */
    case UPLOAD_ARTIFACT = 'upload_artifact';

    /** Installed extension directory. */
    case EXTENSION = 'extension';

    /** Installer rollback of the generated .env file. */
    case INSTALLER = 'installer';
}
