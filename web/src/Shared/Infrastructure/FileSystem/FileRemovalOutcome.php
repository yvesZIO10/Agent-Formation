<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

/**
 * Result of a guarded file removal. Values double as security audit outcome
 * labels, so they must stay lowercase, short and stable.
 */
enum FileRemovalOutcome: string
{
    case REMOVED = 'removed';

    /** Nothing to remove: the file did not exist. */
    case MISSING = 'missing';

    /** The path does not resolve inside an allowed directory. */
    case REFUSED_OUTSIDE_ROOT = 'refused_outside_root';

    /** The path contains a traversal sequence, a NUL byte or no file name. */
    case REFUSED_TRAVERSAL = 'refused_traversal';

    /** The target is a symbolic link or a directory where a file was expected. */
    case REFUSED_NOT_A_FILE = 'refused_not_a_file';

    /** The filesystem operation itself failed (permissions, I/O). */
    case FAILED = 'failed';
}
