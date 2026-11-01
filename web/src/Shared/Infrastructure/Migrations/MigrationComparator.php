<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Migrations;

use Doctrine\Migrations\Version\Comparator;
use Doctrine\Migrations\Version\Version;

/**
 * Orders release-named migrations before timestamp-named ones.
 *
 * Up to 4.1.0 each release's migrations were merged into one file named after
 * the release (Version100, Version2100, Version40100). Those names are stored
 * in every existing deployment's migration table, so they can never be renamed.
 * Newer migrations keep the name Doctrine generates (Version20260821150911).
 *
 * Doctrine's default alphabetical order would slot Version20260821150911
 * between Version200 and Version210, running today's schema changes against
 * a 2.0.0 schema on a fresh install. Instead, every release-named migration
 * runs first, in exactly the order it always has, and timestamped ones follow
 * in the order they were written.
 *
 * Migrations are no longer merged per release: leave generated files as they
 * are.
 */
final class MigrationComparator implements Comparator
{
    public function compare(Version $a, Version $b): int
    {
        return [$this->isTimestamped($a), (string) $a]
            <=> [$this->isTimestamped($b), (string) $b];
    }

    private function isTimestamped(Version $version): bool
    {
        return preg_match('/\\\\Version\d{14}$/', (string) $version) === 1;
    }
}
