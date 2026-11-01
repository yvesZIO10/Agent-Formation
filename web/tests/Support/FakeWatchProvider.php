<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Watch\Domain\Providers\WatchCollectionProviderInterface;
use Watch\Domain\Providers\WatchCollectionRequest;
use Watch\Domain\Providers\WatchCollectionResult;
use Watch\Domain\Providers\WatchDiscoveryProviderInterface;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Domain\Providers\WatchDiscoveryResult;

final class FakeWatchProvider implements WatchDiscoveryProviderInterface, WatchCollectionProviderInterface
{
    /** @var list<WatchDiscoveryRequest> */
    public array $discoveryRequests = [];
    /** @var list<WatchCollectionRequest> */
    public array $collectionRequests = [];
    public bool $configured = true;
    public bool $fail = false;

    public function __construct(
        private ?WatchDiscoveryResult $discoveryResult = null,
        private ?WatchCollectionResult $collectionResult = null,
    ) {
    }

    public function name(): string
    {
        return 'fake';
    }
    public function isConfigured(): bool
    {
        return $this->configured;
    }
    public function maximumDiscoveryCredits(int $maxResults): int
    {
        return 1;
    }
    public function maximumCollectionCredits(): int
    {
        return 1;
    }

    public function discover(WatchDiscoveryRequest $request): WatchDiscoveryResult
    {
        $this->discoveryRequests[] = $request;
        if ($this->fail || $this->discoveryResult === null) {
            throw new RuntimeException('Injected fake discovery failure.');
        }
        return $this->discoveryResult;
    }

    public function collect(WatchCollectionRequest $request): WatchCollectionResult
    {
        $this->collectionRequests[] = $request;
        if ($this->fail || $this->collectionResult === null) {
            throw new RuntimeException('Injected fake collection failure.');
        }
        return $this->collectionResult;
    }
}
