<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;
use Workspace\Domain\ValueObjects\ApiKey;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokSecretCipher;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;

final class ByokSecretCipherTest extends TestCase
{
    private const WORKSPACE_ID = '018f3f49-b47c-7a00-8000-000000000001';

    protected function setUp(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped('ext-sodium is required for KEY-401 tests.');
        }
    }

    public function testRoundTripUsesEnvelopeAndDoesNotSerializeSecret(): void
    {
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $secret = 'test-provider-value-not-a-real-key';

        $envelope = $cipher->encrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            $secret,
        );

        self::assertSame(
            $secret,
            $cipher->decrypt(
                self::WORKSPACE_ID,
                ByokProvider::OpenAI,
                $envelope,
            ),
        );
        self::assertNull($envelope->legacyValueForMigration());
        self::assertSame(1, $envelope->getVersion());
        self::assertMatchesRegularExpression(
            '/\A[a-f0-9]{64}\z/',
            (string) $envelope->getFingerprint(),
        );
        self::assertStringNotContainsString(
            $secret,
            json_encode($envelope, JSON_THROW_ON_ERROR),
        );
        self::assertSame(['configured' => true], $envelope->jsonSerialize());
    }

    public function testTamperingFailsAuthentication(): void
    {
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $envelope = $cipher->encrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            'test-value',
        );
        $ciphertext = base64_decode(
            (string) $envelope->getCiphertext(),
            true,
        );
        self::assertIsString($ciphertext);
        $ciphertext[0] = chr(ord($ciphertext[0]) ^ 1);
        $tampered = ApiKey::encrypted(
            base64_encode($ciphertext),
            (string) $envelope->getNonce(),
            (string) $envelope->getWrappedDek(),
            (string) $envelope->getWrappedDekNonce(),
            (int) $envelope->getVersion(),
            (string) $envelope->getFingerprint(),
        );

        $this->expectException(RuntimeException::class);
        $cipher->decrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            $tampered,
        );
    }

    public function testAadPreventsCrossWorkspaceAndCrossProviderUse(): void
    {
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $envelope = $cipher->encrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            'test-value',
        );

        foreach (
            [
                ['018f3f49-b47c-7a00-8000-000000000002', ByokProvider::OpenAI],
                [self::WORKSPACE_ID, ByokProvider::Anthropic],
            ] as [$workspaceId, $provider]
        ) {
            try {
                $cipher->decrypt($workspaceId, $provider, $envelope);
                self::fail('Cross-context envelope was accepted.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFingerprintTamperingFailsAuthentication(): void
    {
        $cipher = new ByokSecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
        $envelope = $cipher->encrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            'test-value',
        );
        $tampered = ApiKey::encrypted(
            (string) $envelope->getCiphertext(),
            (string) $envelope->getNonce(),
            (string) $envelope->getWrappedDek(),
            (string) $envelope->getWrappedDekNonce(),
            (int) $envelope->getVersion(),
            str_repeat('0', 64),
        );

        $this->expectException(RuntimeException::class);
        $cipher->decrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            $tampered,
        );
    }

    public function testUnknownVersionFailsClosedAndRotationKeepsOldRead(): void
    {
        $provider = InMemoryKeyEncryptionKeyProvider::oneVersion();
        $cipher = new ByokSecretCipher($provider);
        $old = $cipher->encrypt(
            self::WORKSPACE_ID,
            ByokProvider::Anthropic,
            'test-value',
        );

        $provider->addVersion(2, random_bytes(32));
        $provider->useVersion(2);
        self::assertSame(
            'test-value',
            $cipher->decrypt(
                self::WORKSPACE_ID,
                ByokProvider::Anthropic,
                $old,
            ),
        );
        self::assertSame(
            2,
            $cipher->encrypt(
                self::WORKSPACE_ID,
                ByokProvider::Anthropic,
                'replacement-value',
            )->getVersion(),
        );

        $unknown = ApiKey::encrypted(
            (string) $old->getCiphertext(),
            (string) $old->getNonce(),
            (string) $old->getWrappedDek(),
            (string) $old->getWrappedDekNonce(),
            99,
            (string) $old->getFingerprint(),
        );
        $this->expectException(RuntimeException::class);
        $cipher->decrypt(
            self::WORKSPACE_ID,
            ByokProvider::Anthropic,
            $unknown,
        );
    }

    public function testMissingEnvironmentKeyringFailsClosed(): void
    {
        $provider = new EnvironmentKeyEncryptionKeyProvider('{}', 0);

        $this->expectException(RuntimeException::class);
        $provider->assertReady();
    }

    public function testEnvironmentKeyringImplementsOpaqueKekBoundary(): void
    {
        $provider = new EnvironmentKeyEncryptionKeyProvider(
            json_encode([1 => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
            1,
        );
        $cipher = new ByokSecretCipher($provider);

        $envelope = $cipher->encrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            'environment-provider-test-value',
        );

        self::assertSame(
            'environment-provider-test-value',
            $cipher->decrypt(
                self::WORKSPACE_ID,
                ByokProvider::OpenAI,
                $envelope,
            ),
        );
    }

    public function testLocalDevelopmentKeyringCanBeInitializedWithoutLeakingTheKey(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'avatawork-byok-' . bin2hex(random_bytes(8));
        $path = $directory . DIRECTORY_SEPARATOR . 'keyring.json';
        $provider = new EnvironmentKeyEncryptionKeyProvider('{}', 0, $path, true);

        try {
            $provider->assertReady();

            self::assertSame(1, $provider->currentVersion());
            self::assertFileExists($path);
            self::assertNotSame('{}', trim((string) file_get_contents($path)));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testLegacyPlaintextReadRequiresExplicitMigrationFlag(): void
    {
        $legacy = ApiKey::legacyForMigration('legacy-test-value');
        $provider = InMemoryKeyEncryptionKeyProvider::oneVersion();

        self::assertNull((new ByokSecretCipher($provider))->decrypt(
            self::WORKSPACE_ID,
            ByokProvider::OpenAI,
            $legacy,
        ));
        self::assertSame(
            'legacy-test-value',
            (new ByokSecretCipher($provider, true))->decrypt(
                self::WORKSPACE_ID,
                ByokProvider::OpenAI,
                $legacy,
            ),
        );
    }
}
