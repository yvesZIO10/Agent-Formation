<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Rag\Infrastructure\Pinecone\PineconeJitterInterface;

final readonly class ZeroPineconeJitter implements PineconeJitterInterface
{
    public function milliseconds(int $maximum): int
    {
        return 0;
    }
}
