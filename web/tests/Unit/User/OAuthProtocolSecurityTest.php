<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use DateTimeImmutable;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use User\Infrastructure\SSO\FederatedIdentityService;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\OAuthRedirectUriPolicy;
use User\Infrastructure\SSO\OAuthTransaction;

final class OAuthProtocolSecurityTest extends TestCase
{
    public function testAuthorizationUrlContainsStatePkceNonceAndExactRedirect(): void
    {
        $helper = $this->helper($this->createStub(ClientInterface::class));
        $transaction = $this->transaction('google', true);

        $url = $helper->generateAuthUrl(
            'google',
            'https://accounts.google.com/o/oauth2/v2/auth',
            'client-id',
            'openid email profile',
            $transaction,
        );
        parse_str($url->getQuery(), $query);

        self::assertSame($transaction->state, $query['state']);
        self::assertSame($transaction->codeChallenge, $query['code_challenge']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame($transaction->nonce, $query['nonce']);
        self::assertSame('https://app.avatawork.test/auth/google', $query['redirect_uri']);
    }

    public function testTokenExchangeUsesSameExactRedirectAndCodeVerifier(): void
    {
        $captured = null;
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->willReturnCallback(function (RequestInterface $request) use (&$captured): JsonResponse {
                $captured = $request;
                return new JsonResponse([
                    'access_token' => 'access-token',
                    'id_token' => 'signed-id-token',
                ]);
            });
        $transaction = $this->transaction('google', true);

        $tokens = $this->helper($client)->exchangeCode(
            'google',
            'https://oauth2.googleapis.com/token',
            'client-id',
            'client-secret',
            'authorization-code',
            $transaction,
        );

        self::assertInstanceOf(RequestInterface::class, $captured);
        parse_str((string) $captured->getBody(), $payload);
        self::assertSame($transaction->codeVerifier, $payload['code_verifier']);
        self::assertSame('https://app.avatawork.test/auth/google', $payload['redirect_uri']);
        self::assertSame('access-token', $tokens->accessToken);
        self::assertSame('signed-id-token', $tokens->idToken);
    }

    /** @dataProvider invalidRedirectHosts */
    public function testRedirectPolicyRejectsHostInjection(string $domain): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new OAuthRedirectUriPolicy($domain, true))->forProvider('google');
    }

    public static function invalidRedirectHosts(): iterable
    {
        yield 'userinfo confusion' => ['app.avatawork.test@evil.test'];
        yield 'path injection' => ['app.avatawork.test/evil'];
        yield 'query injection' => ['app.avatawork.test?next=evil.test'];
        yield 'scheme injection' => ['https://evil.test'];
        yield 'control character' => ["app.avatawork.test\r\nX-Test: yes"];
    }

    public function testProductionRedirectPolicyRejectsHttp(): void
    {
        $previous = $_ENV['ENVIRONMENT'] ?? null;
        $_ENV['ENVIRONMENT'] = 'prod';

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('require HTTPS');
            (new OAuthRedirectUriPolicy(
                'app.avatawork.test',
                false,
            ))->forProvider('google');
        } finally {
            if ($previous === null) {
                unset($_ENV['ENVIRONMENT']);
            } else {
                $_ENV['ENVIRONMENT'] = $previous;
            }
        }
    }

    private function helper(ClientInterface $client): IdentityProviderHelper
    {
        $identities = (new ReflectionClass(FederatedIdentityService::class))
            ->newInstanceWithoutConstructor();

        return new IdentityProviderHelper(
            $identities,
            $client,
            new UriFactory(),
            new RequestFactory(),
            new StreamFactory(),
            new OAuthRedirectUriPolicy('app.avatawork.test', true),
        );
    }

    private function transaction(string $provider, bool $oidc): OAuthTransaction
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
        $challenge = rtrim(
            strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'),
            '='
        );

        return new OAuthTransaction(
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            $provider,
            $verifier,
            $challenge,
            $oidc ? rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=') : null,
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            new DateTimeImmutable('+10 minutes'),
        );
    }
}
