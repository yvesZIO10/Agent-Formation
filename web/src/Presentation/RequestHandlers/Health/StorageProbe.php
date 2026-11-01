<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Container\Attributes\Inject;

/**
 * Storage areas the application must be able to use (US-071). Reported as
 * booleans only: paths never leave the process.
 *
 * ponytail: local directories only. The V5.1 keeps its files on the server's
 * disk; Levi's bucket check comes back with the object storage, after the
 * opening of 28/10.
 */
final class StorageProbe
{
    public function __construct(
        #[Inject('config.dirs.private_uploads')]
        private string $privateUploadsPath,
        #[Inject('config.dirs.private_embeddings')]
        private string $embeddingsPath,
        #[Inject('config.dirs.cache')]
        private string $cachePath,
        #[Inject('config.dirs.uploads')]
        private string $publicUploadsPath,
    ) {
    }

    /** @return array<string, bool> */
    public function checks(): array
    {
        return [
            'private_uploads' => $this->writable($this->privateUploadsPath),
            'private_embeddings' => $this->writable($this->embeddingsPath),
            'cache' => $this->writable($this->cachePath),
            'public_uploads' => $this->writable($this->publicUploadsPath),
        ];
    }

    private function writable(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }
}
