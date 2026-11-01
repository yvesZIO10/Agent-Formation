<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use PHPUnit\Framework\TestCase;
use Rag\Infrastructure\Pinecone\EnvironmentPineconeCredentialProvider;
use RuntimeException;

final class PineconeCredentialRotationTest extends TestCase
{
    private string|false $oldKey;

    protected function setUp(): void
    {
        $this->oldKey = getenv('PINECONE_API_KEY');
    }

    protected function tearDown(): void
    {
        if ($this->oldKey === false) {
            putenv('PINECONE_API_KEY');
        } else {
            putenv('PINECONE_API_KEY=' . $this->oldKey);
        }
    }

    public function testRotationIsReadAtCallTimeAndOnlyFingerprintIsDiagnostic(): void
    {
        $provider = new EnvironmentPineconeCredentialProvider();
        $firstKey = 'pcsk_test_rotation_first_000000000001';
        $secondKey = 'pcsk_test_rotation_second_00000000002';
        putenv('PINECONE_API_KEY=' . $firstKey);
        $firstFingerprint = $provider->keyFingerprint();
        putenv('PINECONE_API_KEY=' . $secondKey);

        self::assertSame($secondKey, $provider->apiKey());
        self::assertNotSame($firstFingerprint, $provider->keyFingerprint());
        self::assertStringNotContainsString($firstKey, $firstFingerprint);
        self::assertStringNotContainsString($secondKey, $provider->keyFingerprint());
    }

    public function testMissingOrInvalidKeyFailsWithoutEchoingTheValue(): void
    {
        putenv('PINECONE_API_KEY=short-secret');
        $provider = new EnvironmentPineconeCredentialProvider();

        try {
            $provider->apiKey();
            self::fail('An invalid credential must be rejected.');
        } catch (RuntimeException $error) {
            self::assertSame('PINECONE_CREDENTIAL_UNAVAILABLE', $error->getMessage());
            self::assertStringNotContainsString('short-secret', $error->getMessage());
        }
    }
}
