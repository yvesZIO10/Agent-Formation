<?php

declare(strict_types=1);

namespace Tests\Support;

use Rag\Application\Contracts\RagProviderCredentialProviderInterface;

final class TestPineconeCredentials implements RagProviderCredentialProviderInterface
{
    public function apiKey(): string
    {
        return 'test-pinecone-key-never-real';
    }
    public function keyFingerprint(): string
    {
        return 'fingerprint';
    }
}
