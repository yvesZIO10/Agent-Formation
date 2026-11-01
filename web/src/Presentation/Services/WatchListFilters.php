<?php

declare(strict_types=1);

namespace Presentation\Services;

final readonly class WatchListFilters
{
    public function __construct(
        public string $query,
        public string $state,
    ) {
    }
}
