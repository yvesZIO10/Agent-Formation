<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

final class WrappedDek
{
    public function __construct(
        public readonly string $ciphertext,
        public readonly string $nonce,
        public readonly int $version,
    ) {
    }
}
