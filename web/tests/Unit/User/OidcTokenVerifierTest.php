<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Firebase\JWT\JWT;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use User\Infrastructure\SSO\Exceptions\InvalidOAuthTransactionException;
use User\Infrastructure\SSO\OidcTokenVerifier;

final class OidcTokenVerifierTest extends TestCase
{
    public function testAcceptsSignedTokenWithExpectedIssuerAudienceAndNonce(): void
    {
        [$token, $jwks] = $this->signedGoogleToken('expected-nonce');
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new JsonResponse($jwks));

        $claims = (new OidcTokenVerifier($client, new RequestFactory()))->verify(
            'google',
            $token,
            'client-id',
            'expected-nonce',
        );

        self::assertSame('provider-subject-123', $claims->subject);
    }

    public function testRejectsValidSignatureWithWrongNonce(): void
    {
        [$token, $jwks] = $this->signedGoogleToken('attacker-nonce');
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new JsonResponse($jwks));

        $this->expectException(InvalidOAuthTransactionException::class);
        (new OidcTokenVerifier($client, new RequestFactory()))->verify(
            'google',
            $token,
            'client-id',
            'expected-nonce',
        );
    }

    /** @dataProvider invalidTrustedClaims */
    public function testRejectsInvalidTrustedClaims(array $claimOverrides): void
    {
        [$token, $jwks] = $this->signedGoogleToken(
            'expected-nonce',
            $claimOverrides,
        );
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new JsonResponse($jwks));

        $this->expectException(InvalidOAuthTransactionException::class);
        (new OidcTokenVerifier($client, new RequestFactory()))->verify(
            'google',
            $token,
            'client-id',
            'expected-nonce',
        );
    }

    public static function invalidTrustedClaims(): iterable
    {
        yield 'issuer' => [['iss' => 'https://attacker.example']];
        yield 'audience' => [['aud' => 'attacker-client']];
        yield 'expired' => [['exp' => time() - 60]];
        yield 'future issued at' => [['iat' => time() + 3600]];
    }

    public function testRejectsTokenSignedByAnUntrustedKey(): void
    {
        [$attackerToken] = $this->signedGoogleToken('expected-nonce');
        [, $trustedJwks] = $this->signedGoogleToken('expected-nonce');
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new JsonResponse($trustedJwks));

        $this->expectException(InvalidOAuthTransactionException::class);
        (new OidcTokenVerifier($client, new RequestFactory()))->verify(
            'google',
            $attackerToken,
            'client-id',
            'expected-nonce',
        );
    }

    /** @return array{string,array<string,mixed>} */
    private function signedGoogleToken(
        string $nonce,
        array $claimOverrides = [],
    ): array {
        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $localConfig = dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf';
        if (is_file($localConfig)) {
            $options['config'] = $localConfig;
        }
        $privateKey = openssl_pkey_new($options);
        self::assertNotFalse($privateKey);
        self::assertTrue(openssl_pkey_export($privateKey, $privatePem, null, $options));
        $details = openssl_pkey_get_details($privateKey);
        self::assertIsArray($details);

        $now = time();
        $claims = array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => 'client-id',
            'sub' => 'provider-subject-123',
            'nonce' => $nonce,
            'iat' => $now,
            'exp' => $now + 300,
        ], $claimOverrides);
        $token = JWT::encode($claims, $privatePem, 'RS256', 'test-key');

        $base64Url = static fn(string $value): string => rtrim(
            strtr(base64_encode($value), '+/', '-_'),
            '='
        );

        return [$token, [
            'keys' => [[
                'kty' => 'RSA',
                'kid' => 'test-key',
                'alg' => 'RS256',
                'use' => 'sig',
                'n' => $base64Url($details['rsa']['n']),
                'e' => $base64Url($details['rsa']['e']),
            ]],
        ]];
    }
}
