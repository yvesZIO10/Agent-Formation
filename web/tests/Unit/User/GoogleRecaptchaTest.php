<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use User\Infrastructure\Services\Captcha\GoogleRecaptcha;
use User\Infrastructure\Services\Captcha\VerificationFailedException;

/**
 * US-104: the captcha answer is checked with the provider, and anything but
 * an explicit success refuses the request. The provider is simulated.
 */
final class GoogleRecaptchaTest extends TestCase
{
    private ?RequestInterface $sent = null;

    public function testTokenAndSecretAreSentToTheProvider(): void
    {
        $this->captcha($this->success())->verifyToken('token-of-the-browser');

        self::assertNotNull($this->sent);
        self::assertSame('POST', $this->sent->getMethod());
        self::assertSame('https://www.google.com/recaptcha/api/siteverify', (string) $this->sent->getUri());
        self::assertSame('application/x-www-form-urlencoded', $this->sent->getHeaderLine('Content-Type'));

        parse_str((string) $this->sent->getBody(), $form);
        self::assertSame(['secret' => 'test-only-captcha-secret', 'response' => 'token-of-the-browser'], $form);
    }

    /** @dataProvider refusals */
    public function testAnythingButASuccessIsARefusal(ResponseInterface $response): void
    {
        $this->expectException(Throwable::class);

        $this->captcha($response)->verifyToken('token-of-the-browser');
    }

    /** @return iterable<string, array{ResponseInterface}> */
    public static function refusals(): iterable
    {
        yield 'provider says no' => [new JsonResponse(['success' => false, 'error-codes' => ['invalid-input-response']])];
        yield 'provider error' => [
            new JsonResponse(['success' => true, 'hostname' => 'app.example.test'], 500),
        ];
        yield 'unreadable answer' => [new Response\HtmlResponse('<html>gateway</html>')];
        yield 'answer without verdict' => [new JsonResponse(['hostname' => 'app.example.test'])];
        yield 'answer that is a list' => [new JsonResponse([true])];
    }

    /**
     * C2-40: a token solved on another site is refused. Before this
     * correction the hostname answered by the provider was never compared
     * with the site's domain.
     *
     * @dataProvider answersFromAnotherSite
     */
    public function testATokenSolvedOnAnotherSiteIsRefused(array $answer): void
    {
        $this->expectException(VerificationFailedException::class);

        $this->captcha(new JsonResponse($answer))->verifyToken('token-of-the-browser');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function answersFromAnotherSite(): iterable
    {
        yield 'another domain' => [['success' => true, 'hostname' => 'attacker.example']];
        yield 'a subdomain' => [['success' => true, 'hostname' => 'evil.app.example.test']];
        yield 'a parent domain' => [['success' => true, 'hostname' => 'example.test']];
        yield 'no hostname' => [['success' => true]];
        yield 'empty hostname' => [['success' => true, 'hostname' => '']];
    }

    /** @dataProvider configuredDomains */
    public function testTheAnswerIsComparedWithTheHostOfTheConfiguredDomain(string $domain, string $hostname): void
    {
        $captcha = $this->captcha(new JsonResponse(['success' => true, 'hostname' => $hostname]), $domain);

        $captcha->verifyToken('token-of-the-browser');

        self::assertNotNull($this->sent);
    }

    /** @return iterable<string, array{string, string}> */
    public static function configuredDomains(): iterable
    {
        yield 'plain domain' => ['app.example.test', 'app.example.test'];
        yield 'domain with a port' => ['app.example.test:8080', 'app.example.test'];
        yield 'domain in capitals' => ['App.Example.Test', 'app.example.test'];
        yield 'hostname in capitals' => ['app.example.test', 'APP.EXAMPLE.TEST'];
    }

    /** Relecture du 15/10 : sans domaine réglé, tout refuser bloquait toute connexion. */
    public function testWithoutAConfiguredDomainTheHostCannotBeCheckedAndIsNotHeldAgainstTheVisitor(): void
    {
        $this->captcha(new JsonResponse(['success' => true, 'hostname' => 'app.example.test']), '')
            ->verifyToken('token-of-the-browser');
        $this->addToAssertionCount(1);
    }

    public function testTheWwwTwinAndTheDeclaredExtraHostsAreThisSite(): void
    {
        $previous = $_ENV['RECAPTCHA_ALLOWED_HOSTS'] ?? null;
        $_ENV['RECAPTCHA_ALLOWED_HOSTS'] = 'recette.example.test';
        try {
            $this->captcha(new JsonResponse(['success' => true, 'hostname' => 'www.example.test']), 'example.test')->verifyToken('t');
            $this->captcha(new JsonResponse(['success' => true, 'hostname' => 'example.test']), 'www.example.test')->verifyToken('t');
            $this->captcha(new JsonResponse(['success' => true, 'hostname' => 'recette.example.test']), 'example.test')->verifyToken('t');
            $this->addToAssertionCount(3);

            $this->expectException(VerificationFailedException::class);
            $this->captcha(new JsonResponse(['success' => true, 'hostname' => 'evil.test']), 'example.test')->verifyToken('t');
        } finally {
            if ($previous === null) {
                unset($_ENV['RECAPTCHA_ALLOWED_HOSTS']);
            } else {
                $_ENV['RECAPTCHA_ALLOWED_HOSTS'] = $previous;
            }
        }
    }

    public function testRefusalOfTheProviderIsReportedAsAFailedVerification(): void
    {
        $this->expectException(VerificationFailedException::class);

        $this->captcha(new JsonResponse(['success' => false]))->verifyToken('forged');
    }

    public function testUnreachableProviderNeverLetsTheRequestThrough(): void
    {
        $client = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('connection refused') extends RuntimeException implements ClientExceptionInterface {
                };
            }
        };

        $this->expectException(ClientExceptionInterface::class);

        (new GoogleRecaptcha($client, new RequestFactory(), 'test-only-captcha-secret', 'app.example.test'))
            ->verifyToken('token');
    }

    private function success(): JsonResponse
    {
        return new JsonResponse(['success' => true, 'hostname' => 'app.example.test']);
    }

    private function captcha(ResponseInterface $response, string $domain = 'app.example.test'): GoogleRecaptcha
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use ($response) {
            $this->sent = $request;

            return $response;
        });

        return new GoogleRecaptcha($client, new RequestFactory(), 'test-only-captcha-secret', $domain);
    }
}
