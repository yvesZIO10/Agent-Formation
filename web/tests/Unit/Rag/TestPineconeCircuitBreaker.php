<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Rag\Infrastructure\Pinecone\PineconeCircuitBreakerInterface;
use Shared\Domain\ValueObjects\Id;

final class TestPineconeCircuitBreaker implements PineconeCircuitBreakerInterface
{
    public function assertClosed(Id $workspaceId): void
    {
    }

    public function recordSuccess(Id $workspaceId): void
    {
    }

    public function recordFailure(Id $workspaceId, string $safeCode): void
    {
    }
}
