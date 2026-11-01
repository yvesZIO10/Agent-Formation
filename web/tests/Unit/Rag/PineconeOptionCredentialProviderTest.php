<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use PHPUnit\Framework\TestCase;
use Rag\Infrastructure\Pinecone\EnvironmentPineconeCredentialProvider;

final class PineconeOptionCredentialProviderTest extends TestCase
{
    private string|false $previousKey;

    protected function setUp(): void
    {
        $this->previousKey = getenv('PINECONE_API_KEY');
    }

    protected function tearDown(): void
    {
        if ($this->previousKey === false) {
            putenv('PINECONE_API_KEY');

            return;
        }

        putenv('PINECONE_API_KEY=' . $this->previousKey);
    }

    public function testEncryptedOptionValueTakesPriorityOverEnvironmentFallback(): void
    {
        putenv('PINECONE_API_KEY=environment-api-key-that-must-not-be-used');
        $provider = new EnvironmentPineconeCredentialProvider(
            configuredKey: 'configured-api-key-that-is-long-enough',
        );

        self::assertSame('configured-api-key-that-is-long-enough', $provider->apiKey());
    }
}
