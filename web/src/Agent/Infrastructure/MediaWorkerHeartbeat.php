<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use Easy\Container\Attributes\Inject;

/**
 * The last call of the media worker, for Statut: it asks for work every 5 seconds,
 * and says nothing while it prepares a video.
 *
 * ponytail: a file of the app container, one server; a row of the database when the
 * platform runs on several.
 */
final class MediaWorkerHeartbeat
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

    /** The time of the last call, or null when it never called since the start of the container. */
    public function last(): ?int
    {
        clearstatcache(true, $this->file());
        $time = @filemtime($this->file());

        return $time === false ? null : $time;
    }

    private function file(): string
    {
        return rtrim($this->dir, '/') . '/media-worker.seen';
    }
}
