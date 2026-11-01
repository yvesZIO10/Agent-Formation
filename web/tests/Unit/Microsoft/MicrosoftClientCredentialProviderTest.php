<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Infrastructure\Identity\EnvironmentMicrosoftClientCredentialProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MicrosoftClientCredentialProviderTest extends TestCase
{
    private array $environment;

    protected function setUp(): void
    {
        $this->environment = $_ENV;
        unset($_ENV['MICROSOFT_SSO_CLIENT_ASSERTION']);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
    }

    public function testCertificateKeyVersionSignsShortLivedAssertion(): void
    {
        [$privateKey, $certificate] = $this->certificate();
        $_ENV['MICROSOFT_SSO_CERTIFICATE_KEYRING'] = json_encode([
            '7' => [
                'private_key_b64' => base64_encode($privateKey),
                'certificate_b64' => base64_encode($certificate),
            ],
        ], JSON_THROW_ON_ERROR);
        $_ENV['MICROSOFT_SSO_CERTIFICATE_CURRENT_VERSION'] = '7';
        $endpoint = 'https://login.microsoftonline.com/organizations/oauth2/v2.0/token';

        $parameters = (new EnvironmentMicrosoftClientCredentialProvider())
            ->parameters('client-id', $endpoint);
        [$header, $payload] = array_map(
            fn(string $part): object => json_decode(
                $this->decode($part),
                false,
                8,
                JSON_THROW_ON_ERROR,
            ),
            array_slice(explode('.', $parameters['client_assertion']), 0, 2),
        );

        self::assertSame('7', $header->kid);
        self::assertSame('RS256', $header->alg);
        self::assertSame($endpoint, $payload->aud);
        self::assertSame('client-id', $payload->iss);
        self::assertLessThanOrEqual(300, $payload->exp - $payload->iat);
    }

    public function testUntrustedTokenEndpointIsRejectedBeforeKeyUse(): void
    {
        $_ENV['MICROSOFT_SSO_CERTIFICATE_KEYRING'] = '{}';
        $_ENV['MICROSOFT_SSO_CERTIFICATE_CURRENT_VERSION'] = '1';

        $this->expectException(RuntimeException::class);
        (new EnvironmentMicrosoftClientCredentialProvider())->parameters(
            'client-id',
            'https://attacker.example/token',
        );
    }

    public function testCertificateKeyringCanBeLoadedFromSecretFile(): void
    {
        [$privateKey, $certificate] = $this->certificate();
        $path = tempnam(sys_get_temp_dir(), 'microsoft-keyring-');
        self::assertIsString($path);
        file_put_contents($path, json_encode([
            '8' => [
                'private_key_b64' => base64_encode($privateKey),
                'certificate_b64' => base64_encode($certificate),
            ],
        ], JSON_THROW_ON_ERROR));
        $_ENV['MICROSOFT_SSO_CERTIFICATE_KEYRING'] = '';
        $_ENV['MICROSOFT_SSO_CERTIFICATE_KEYRING_FILE'] = $path;
        $_ENV['MICROSOFT_SSO_CERTIFICATE_CURRENT_VERSION'] = '8';
        $endpoint = 'https://login.microsoftonline.com/'
            . '11111111-1111-4111-8111-111111111111/oauth2/v2.0/token';

        try {
            $parameters = (new EnvironmentMicrosoftClientCredentialProvider())
                ->parameters('client-id', $endpoint);
            [$header] = explode('.', $parameters['client_assertion']);
            self::assertSame('8', json_decode($this->decode($header))->kid);
        } finally {
            unlink($path);
        }
    }

    /** @return array{string,string} */
    private function certificate(): array
    {
        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $localConfig = dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf';
        if (is_file($localConfig)) {
            $options['config'] = $localConfig;
        }
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(
            ['commonName' => 'avatawork.test'],
            $key,
            $options,
        );
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1, $options);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_pkey_export($key, $privateKey, null, $options));
        self::assertTrue(openssl_x509_export($certificate, $certificatePem));

        return [$privateKey, $certificatePem];
    }

    private function decode(string $value): string
    {
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        self::assertIsString($decoded);
        return $decoded;
    }
}
