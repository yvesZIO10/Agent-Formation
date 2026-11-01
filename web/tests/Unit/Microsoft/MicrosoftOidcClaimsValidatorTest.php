<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Firebase\JWT\JWT;
use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Microsoft\Application\Security\MicrosoftOidcClaimsValidator;
use Microsoft\Application\Security\MicrosoftOidcMetadata;
use Microsoft\Application\Security\MicrosoftOidcMetadataProviderInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;

final class MicrosoftOidcClaimsValidatorTest extends TestCase
{
    private const TENANT_A = '11111111-1111-4111-8111-111111111111';
    private const TENANT_B = '22222222-2222-4222-8222-222222222222';
    private const OBJECT_ID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    public function testAcceptsAWorkAccountWithoutEmailAndReturnsOnlyTypedAuthorizationClaims(): void
    {
        [$token, $metadata] = $this->signedToken();
        $claims = (new MicrosoftOidcClaimsValidator($this->provider($metadata)))->validate(
            $token,
            'sso-client-id',
            'expected-nonce',
            new MicrosoftTenantId(self::TENANT_A),
        );

        self::assertSame(self::TENANT_A, $claims->tenantId->value);
        self::assertSame(self::OBJECT_ID, $claims->objectId->value);
        self::assertSame(['Avatawork.User'], $claims->roles);
        self::assertCount(1, $claims->groups);
    }

    /** @dataProvider rejectedClaims */
    public function testRejectsInvalidIssuerAudienceTenantNonceOidAndVersion(
        array $overrides,
        ?MicrosoftTenantId $expectedTenant,
        string $expectedCode,
    ): void {
        [$token, $metadata] = $this->signedToken($overrides);
        try {
            (new MicrosoftOidcClaimsValidator($this->provider($metadata)))->validate(
                $token,
                'sso-client-id',
                'expected-nonce',
                $expectedTenant,
            );
            self::fail('Invalid Microsoft claims must be rejected.');
        } catch (MicrosoftAuthenticationException $exception) {
            self::assertSame($expectedCode, $exception->publicCode);
            self::assertStringNotContainsString(self::OBJECT_ID, $exception->getMessage());
        }
    }

    public static function rejectedClaims(): iterable
    {
        yield 'issuer' => [['iss' => 'https://attacker.example/' . self::TENANT_A . '/v2.0'], new MicrosoftTenantId(self::TENANT_A), MicrosoftAuthenticationException::TOKEN_INVALID];
        yield 'audience' => [['aud' => 'other-client'], new MicrosoftTenantId(self::TENANT_A), MicrosoftAuthenticationException::TOKEN_INVALID];
        yield 'wrong expected tenant' => [[], new MicrosoftTenantId(self::TENANT_B), MicrosoftAuthenticationException::TENANT_MISMATCH];
        yield 'nonce' => [['nonce' => 'replayed-nonce'], new MicrosoftTenantId(self::TENANT_A), MicrosoftAuthenticationException::TOKEN_INVALID];
        yield 'oid missing' => [['oid' => null], new MicrosoftTenantId(self::TENANT_A), MicrosoftAuthenticationException::TOKEN_INVALID];
        yield 'oid malformed' => [['oid' => 'not-a-guid'], new MicrosoftTenantId(self::TENANT_A), MicrosoftAuthenticationException::TOKEN_INVALID];
        yield 'token version' => [['ver' => '1.0'], new MicrosoftTenantId(self::TENANT_A), MicrosoftAuthenticationException::TOKEN_INVALID];
        yield 'consumer tenant' => [[
            'tid' => '9188040d-6c67-4c5b-b112-36a304b66dad',
            'iss' => 'https://login.microsoftonline.com/9188040d-6c67-4c5b-b112-36a304b66dad/v2.0',
        ], null, MicrosoftAuthenticationException::TOKEN_INVALID];
    }

    /** @dataProvider incompleteAuthorizationClaims */
    public function testFailsClosedForMissingRoleAndGroupOverage(array $overrides, string $expectedCode): void
    {
        [$token, $metadata] = $this->signedToken($overrides);
        try {
            (new MicrosoftOidcClaimsValidator($this->provider($metadata)))->validate(
                $token,
                'sso-client-id',
                'expected-nonce',
            );
            self::fail('Incomplete authorization claims must fail closed.');
        } catch (MicrosoftAuthenticationException $exception) {
            self::assertSame($expectedCode, $exception->publicCode);
        }
    }

    public static function incompleteAuthorizationClaims(): iterable
    {
        yield 'role missing' => [['roles' => []], MicrosoftAuthenticationException::ROLE_MISSING];
        yield 'hasgroups overage' => [['hasgroups' => true], MicrosoftAuthenticationException::GROUP_CLAIMS_INCOMPLETE];
        yield 'distributed groups overage' => [['_claim_names' => (object) ['groups' => 'src1']], MicrosoftAuthenticationException::GROUP_CLAIMS_INCOMPLETE];
    }

    public function testOrdinaryLoginDoesNotDependOnEntraRolesOrGroupClaims(): void
    {
        [$token, $metadata] = $this->signedToken([
            'roles' => [],
            'groups' => [],
            'hasgroups' => true,
            'email' => 'person@example.test',
        ]);

        $claims = (new MicrosoftOidcClaimsValidator($this->provider($metadata)))->validate(
            $token,
            'sso-client-id',
            'expected-nonce',
            requireAdmissionRole: false,
        );

        self::assertSame([], $claims->roles);
        self::assertSame([], $claims->groups);
        self::assertSame('person@example.test', $claims->email);
    }

    public function testRefreshesMetadataOnceWhenKidRotates(): void
    {
        [$token, $trusted] = $this->signedToken();
        [, $stale] = $this->signedToken([], 'stale-key');
        $provider = new class ($stale, $trusted) implements MicrosoftOidcMetadataProviderInterface {
            public int $calls = 0;
            public function __construct(private MicrosoftOidcMetadata $stale, private MicrosoftOidcMetadata $trusted)
            {
            }
            public function get(bool $forceRefresh = false): MicrosoftOidcMetadata
            {
                $this->calls++;
                return $forceRefresh ? $this->trusted : $this->stale;
            }
        };

        $claims = (new MicrosoftOidcClaimsValidator($provider))->validate($token, 'sso-client-id', 'expected-nonce');
        self::assertSame(self::OBJECT_ID, $claims->objectId->value);
        self::assertSame(2, $provider->calls);
    }

    /** @return array{string,MicrosoftOidcMetadata} */
    private function signedToken(array $overrides = [], string $kid = 'test-key'): array
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $localConfig = dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf';
        if (is_file($localConfig)) {
            $options['config'] = $localConfig;
        }
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privatePem, null, $options));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $now = time();
        $claims = array_merge([
            'ver' => '2.0',
            'iss' => 'https://login.microsoftonline.com/' . self::TENANT_A . '/v2.0',
            'aud' => 'sso-client-id',
            'tid' => self::TENANT_A,
            'oid' => self::OBJECT_ID,
            'nonce' => 'expected-nonce',
            'iat' => $now,
            'nbf' => $now - 1,
            'exp' => $now + 300,
            'roles' => ['Avatawork.User'],
            'groups' => ['bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'],
            'name' => 'Display only',
        ], $overrides);
        $token = JWT::encode($claims, $privatePem, 'RS256', $kid);
        $b64 = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        return [$token, new MicrosoftOidcMetadata(
            'https://login.microsoftonline.com/{tenantid}/v2.0',
            ['keys' => [[
                'kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig',
                'issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0',
                'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
            ]]],
        )];
    }

    private function provider(MicrosoftOidcMetadata $metadata): MicrosoftOidcMetadataProviderInterface
    {
        return new class ($metadata) implements MicrosoftOidcMetadataProviderInterface {
            public function __construct(private MicrosoftOidcMetadata $metadata)
            {
            }
            public function get(bool $forceRefresh = false): MicrosoftOidcMetadata
            {
                return $this->metadata;
            }
        };
    }
}
