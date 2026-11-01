<?php

/**
 * Boots the application once and says why it refuses to, in one line: the
 * production guards stop the container before it serves anything.
 */

declare(strict_types=1);

try {
    require __DIR__ . '/../bootstrap/autoload.php';
    require __DIR__ . '/../bootstrap/app.php';
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
