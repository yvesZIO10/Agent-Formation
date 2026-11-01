<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Rag\Infrastructure\Pinecone\PineconeDelayInterface;

final class RecordingPineconeDelay implements PineconeDelayInterface
{
    /** @var list<int> */
    public array $milliseconds = [];

    public function waitMilliseconds(int $milliseconds): void
    {
        $this->milliseconds[] = $milliseconds;
    }
}
