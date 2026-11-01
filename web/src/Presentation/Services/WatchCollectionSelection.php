<?php

declare(strict_types=1);

namespace Presentation\Services;

use JsonSerializable;
use Shared\Domain\Repositories\RepositoryInterface;

final readonly class WatchCollectionSelection
{
    /**
     * @param class-string<JsonSerializable> $resourceClass
     * @param array<string,mixed> $meta
     */
    public function __construct(
        public RepositoryInterface $repository,
        public string $resourceClass,
        public array $meta = [],
    ) {
    }
}
