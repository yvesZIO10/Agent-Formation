<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Easy\Container\Attributes\Inject;

/**
 * The last call of the film studio, for Statut: it asks for work every 15 seconds, and says where it is every
 * 20 seconds while it makes a film. With it, whether the studio holds a key of its own (.env.film).
 *
 * ponytail: a file of the app container, one server; a row of the database when the platform runs on several.
 */
final class FilmStudioHeartbeat
{
    public function __construct(
        #[Inject('config.dirs.private')]
        private string $dir,
    ) {
    }

    public function beat(): void
    {
        @touch($this->file());
    }

    /** Said by the studio each time it asks for work. */
    public function holdsKey(bool $own): void
    {
        @file_put_contents($this->file(), $own ? '1' : '0');
    }

    public function ownKey(): bool
    {
        return @file_get_contents($this->file()) === '1';
    }

    /** The time of the last call, or null when it never called since the start of the container. */
    public function last(): ?int
    {
        clearstatcache(true, $this->file());
        $time = @filemtime($this->file());

        return $time === false ? null : $time;
    }

    private function file(): string
    {
        return rtrim($this->dir, '/') . '/film-studio.seen';
    }
}
