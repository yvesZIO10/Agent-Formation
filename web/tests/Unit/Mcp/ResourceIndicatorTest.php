<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use Mcp\Infrastructure\OAuth\ResourceIndicator;
use PHPUnit\Framework\TestCase;

/** Entra refuses `resource` next to scopes; L'Agence X signs in through it (k06). */
final class ResourceIndicatorTest extends TestCase
{
    public function testEntraGetsNoResourceParameter(): void
    {
        self::assertFalse(ResourceIndicator::sendsTo('https://login.microsoftonline.com/f61762c0/oauth2/v2.0/token'));
        self::assertFalse(ResourceIndicator::sendsTo('https://LOGIN.microsoftonline.com/x/oauth2/v2.0/authorize'));
    }

    public function testEveryOtherServerGetsIt(): void
    {
        self::assertTrue(ResourceIndicator::sendsTo('https://auth.linear.app/oauth/token'));
        // A look-alike host is not Entra.
        self::assertTrue(ResourceIndicator::sendsTo('https://login.microsoftonline.com.attacker.example/token'));
    }

    /** Entra takes PKCE without listing it (k11); any other silent server is still refused. */
    public function testOnlyEntraIsTrustedWithPkceItDoesNotAdvertise(): void
    {
        $metadata = static fn (string $issuer): array => [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth2/v2.0/authorize',
            'token_endpoint' => $issuer . '/oauth2/v2.0/token',
            'response_types_supported' => ['code'],
        ];

        $entra = 'https://login.microsoftonline.com/f61762c0/v2.0';
        self::assertSame($entra, (string) \Mcp\Infrastructure\OAuth\AuthorizationServerMetadata::fromDocument($metadata($entra), $entra)->issuer->value);

        $this->expectException(\Mcp\Infrastructure\OAuth\Exceptions\OAuthException::class);
        \Mcp\Infrastructure\OAuth\AuthorizationServerMetadata::fromDocument($metadata('https://auth.example.com'), 'https://auth.example.com');
    }
}
