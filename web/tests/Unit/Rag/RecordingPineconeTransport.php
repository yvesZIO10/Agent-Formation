<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Rag\Infrastructure\Pinecone\PineconeTransportException;
use Rag\Infrastructure\Pinecone\PineconeTransportInterface;
use Rag\Infrastructure\Pinecone\PineconeTransportRequest;
use Rag\Infrastructure\Pinecone\PineconeTransportResponse;

final class RecordingPineconeTransport implements PineconeTransportInterface
{
    /** @var list<PineconeTransportRequest> */
    public array $requests = [];

    /** @param list<PineconeTransportResponse|PineconeTransportException> $outcomes */
    public function __construct(private array $outcomes)
    {
    }

    public function send(PineconeTransportRequest $request): PineconeTransportResponse
    {
        $this->requests[] = $request;
        $outcome = array_shift($this->outcomes);
        if ($outcome instanceof PineconeTransportException) {
            throw $outcome;
        }

        return $outcome ?? throw new \LogicException('Unexpected Pinecone transport call.');
    }
}
