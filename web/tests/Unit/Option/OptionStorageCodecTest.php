<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Option\Application\OptionSecretPolicy;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use Option\Infrastructure\Security\OptionSecretCipher;
use Option\Infrastructure\Security\OptionPlaintextValueEditor;
use Option\Infrastructure\Security\OptionStorageCodec;
use Option\Infrastructure\Security\OptionStorageException;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class OptionStorageCodecTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped(
                'ext-sodium is required for option storage encryption tests.',
            );
        }
    }

    public function testSecretBearingOptionIsEncryptedAndReadTransparently(): void
    {
        $codec = $this->codec();
        $key = new Key('smtp');
        $plain = new Value($this->json([
            'host' => 'smtp.example.com',
            'username' => 'mailer@example.com',
            'password' => 'not-a-real-password',
        ]));

        $stored = $codec->encode($key, $plain);

        self::assertTrue($codec->isEnvelope($stored));
        self::assertStringNotContainsString(
            'not-a-real-password',
            (string) $stored->value,
        );
        self::assertSame($plain->value, $codec->decode($key, $stored)->value);
    }

    public function testPlaintextSecretRequiresBoundedLegacyRead(): void
    {
        $provider = InMemoryKeyEncryptionKeyProvider::oneVersion();
        $key = new Key('openai');
        $plain = new Value($this->json(['api_key' => 'legacy-value']));

        try {
            $this->codec($provider)->decode($key, $plain);
            self::fail('Plaintext secret was accepted without migration mode.');
        } catch (OptionStorageException) {
            self::assertTrue(true);
        }

        self::assertSame(
            $plain->value,
            $this->codec($provider, true)->decode($key, $plain)->value,
        );
    }

    public function testNestedMergeAndDeleteOperateOnPlaintextThenReencrypt(): void
    {
        $codec = $this->codec();
        $key = new Key('stripe');
        $stored = $codec->encode($key, new Value($this->json([
            'mode' => 'test',
            'test' => [
                'secret_key' => 'sk_test_example',
                'publishable_key' => 'pk_test_example',
            ],
        ])));

        $merged = $codec->merge($key, $stored, new Value($this->json([
            'mode' => 'live',
            'test' => ['publishable_key' => 'pk_test_replacement'],
        ])));
        self::assertTrue($codec->isEnvelope($merged));
        $decoded = json_decode(
            (string) $codec->decode($key, $merged)->value,
            true,
            16,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('live', $decoded['mode']);
        self::assertSame('sk_test_example', $decoded['test']['secret_key']);
        self::assertSame(
            'pk_test_replacement',
            $decoded['test']['publishable_key'],
        );

        $withoutSecret = $codec->deleteNested(
            $key,
            $merged,
            'test.secret_key',
        );
        self::assertFalse($codec->isEnvelope($withoutSecret));
        self::assertStringNotContainsString(
            'secret_key',
            (string) $withoutSecret->value,
        );
    }

    public function testTamperAndCrossOptionAadSwapFailAuthentication(): void
    {
        $codec = $this->codec();
        $stripe = new Key('stripe');
        $stored = $codec->encode(
            $stripe,
            new Value($this->json(['secret_key' => 'example-value'])),
        );

        try {
            $codec->decode(new Key('paypal'), $stored);
            self::fail('Cross-option envelope was accepted.');
        } catch (OptionStorageException) {
            self::assertTrue(true);
        }

        $envelope = json_decode(
            (string) $stored->value,
            true,
            8,
            JSON_THROW_ON_ERROR,
        );
        $ciphertext = base64_decode($envelope['ciphertext'], true);
        self::assertIsString($ciphertext);
        $ciphertext[0] = chr(ord($ciphertext[0]) ^ 1);
        $envelope['ciphertext'] = base64_encode($ciphertext);

        $this->expectException(OptionStorageException::class);
        $codec->decode($stripe, new Value($this->json($envelope)));
    }

    public function testOldKeyRemainsReadableAndReencodeUsesCurrentVersion(): void
    {
        $provider = InMemoryKeyEncryptionKeyProvider::oneVersion();
        $codec = $this->codec($provider);
        $key = new Key('openai');
        $plain = new Value($this->json(['api_key' => 'rotation-example']));
        $old = $codec->encode($key, $plain);
        self::assertSame(1, $codec->keyVersion($old));

        $provider->addVersion(2, random_bytes(32));
        $provider->useVersion(2);
        $decoded = $codec->decode($key, $old);
        self::assertSame($plain->value, $decoded->value);

        $rotated = $codec->encode($key, $decoded);
        self::assertSame(2, $codec->keyVersion($rotated));
    }

    public function testNonSecretOptionRemainsPlaintext(): void
    {
        $codec = $this->codec();
        $value = new Value($this->json(['theme' => 'avatawork']));

        self::assertSame(
            $value,
            $codec->encode(new Key('appearance'), $value),
        );
    }

    public function testDottedScalarSecretKeysAreEncrypted(): void
    {
        $codec = $this->codec();

        foreach (['smtp.password', 'provider.token'] as $keyValue) {
            $stored = $codec->encode(
                new Key($keyValue),
                new Value('dotted-scalar-example'),
            );

            self::assertTrue($codec->isEnvelope($stored), $keyValue);
            self::assertStringNotContainsString(
                'dotted-scalar-example',
                (string) $stored->value,
            );
        }
    }

    private function codec(
        ?InMemoryKeyEncryptionKeyProvider $provider = null,
        bool $legacyRead = false,
    ): OptionStorageCodec {
        return new OptionStorageCodec(
            new OptionSecretPolicy(),
            new OptionSecretCipher(
                $provider ?? InMemoryKeyEncryptionKeyProvider::oneVersion(),
            ),
            new OptionPlaintextValueEditor(),
            $legacyRead,
        );
    }

    /** @param array<string,mixed> $value */
    private function json(array $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
    }
}
