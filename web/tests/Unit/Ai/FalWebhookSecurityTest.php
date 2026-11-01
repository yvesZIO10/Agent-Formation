<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Infrastructure\Services\FalAi\ImageWebhookProcessor;
use Ai\Infrastructure\Services\FalAi\InvalidWebhookSignatureException;
use Ai\Infrastructure\Services\FalAi\WebhookRequestHandler;
use Ai\Infrastructure\Services\FalAi\WebhookSignatureVerifier;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use PHPUnit\Framework\TestCase;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\Diactoros\StreamFactory;
use Presentation\Exceptions\HttpException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Psr\SimpleCache\CacheInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class FalWebhookSecurityTest extends TestCase
{
    public function testAcceptsOfficialEd25519ProtocolOverRawBody(): void
    {
        $this->requireSodium();
        [$verifier, $secretKey] = $this->verifier();
        $now = 1_750_000_000;
        $body = '{"request_id":"request-1","status":"OK"}';
        $request = $this->signedRequest(
            $secretKey,
            $body,
            'request-1',
            'user-1',
            $now,
        );

        $verified = $verifier->verify($request, $body, $now);

        self::assertSame('request-1', $verified->requestId);
        self::assertSame('user-1', $verified->userId);
        self::assertSame($now, $verified->timestamp);
    }

    public function testRejectsBodyModifiedAfterSigning(): void
    {
        $this->requireSodium();
        [$verifier, $secretKey] = $this->verifier();
        $now = 1_750_000_000;
        $signedBody = '{"request_id":"request-1","status":"OK"}';
        $request = $this->signedRequest(
            $secretKey,
            $signedBody,
            'request-1',
            'user-1',
            $now,
        );

        $this->expectException(InvalidWebhookSignatureException::class);
        $verifier->verify(
            $request,
            '{"request_id":"request-1","status":"ERROR"}',
            $now,
        );
    }

    /** @dataProvider invalidTimestamps */
    public function testRejectsExpiredAndFutureTimestamps(int $timestamp): void
    {
        $this->requireSodium();
        [$verifier, $secretKey] = $this->verifier();
        $now = 1_750_000_000;
        $body = '{"request_id":"request-1"}';
        $request = $this->signedRequest(
            $secretKey,
            $body,
            'request-1',
            'user-1',
            $timestamp,
        );

        $this->expectException(InvalidWebhookSignatureException::class);
        $verifier->verify($request, $body, $now);
    }

    /** @return iterable<string,array{int}> */
    public static function invalidTimestamps(): iterable
    {
        yield 'expired' => [1_749_999_699];
        yield 'future' => [1_750_000_301];
    }

    public function testRejectsMissingSignatureHeadersWithoutFetchingKeys(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            self::fail('JWKS must not be fetched for unsigned requests.');
        });
        $verifier = new WebhookSignatureVerifier(new PublicHttpFetcher(
            $client,
            new WebResearchUrlGuard($this->resolver()),
        ), new Psr16Cache(new ArrayAdapter()));
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getHeaderLine')->willReturn('');

        $this->expectException(InvalidWebhookSignatureException::class);
        $verifier->verify($request, '{}', 1_750_000_000);
    }

    public function testRejectsSignatureFromUnknownKey(): void
    {
        $this->requireSodium();
        [$verifier] = $this->verifier();
        $otherPair = sodium_crypto_sign_keypair();
        $otherSecret = sodium_crypto_sign_secretkey($otherPair);
        $now = 1_750_000_000;
        $body = '{"request_id":"request-1"}';
        $request = $this->signedRequest(
            $otherSecret,
            $body,
            'request-1',
            'user-1',
            $now,
        );

        $this->expectException(InvalidWebhookSignatureException::class);
        $verifier->verify($request, $body, $now);
    }

    public function testCachesJwksForSubsequentVerifications(): void
    {
        $this->requireSodium();
        $requests = 0;
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $client = new MockHttpClient(static function () use (
            &$requests,
            $public,
        ): MockResponse {
            $requests++;
            return new MockResponse(json_encode([
                'keys' => [self::jwk($public)],
            ], JSON_THROW_ON_ERROR), [
                'response_headers' => ['content-type: application/json'],
            ]);
        });
        $verifier = new WebhookSignatureVerifier(new PublicHttpFetcher(
            $client,
            new WebResearchUrlGuard($this->resolver()),
        ), new Psr16Cache(new ArrayAdapter()));
        $now = 1_750_000_000;

        foreach (['request-1', 'request-2'] as $requestId) {
            $body = json_encode(['request_id' => $requestId], JSON_THROW_ON_ERROR);
            $verifier->verify(
                $this->signedRequest(
                    $secret,
                    $body,
                    $requestId,
                    'user-1',
                    $now,
                ),
                $body,
                $now,
            );
        }

        self::assertSame(1, $requests);
    }

    public function testCachesJwksAcrossVerifierInstances(): void
    {
        $this->requireSodium();
        $requests = 0;
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $client = new MockHttpClient(static function () use (
            &$requests,
            $public,
        ): MockResponse {
            $requests++;
            return new MockResponse(json_encode([
                'keys' => [self::jwk($public)],
            ], JSON_THROW_ON_ERROR), [
                'response_headers' => ['content-type: application/json'],
            ]);
        });
        $fetcher = new PublicHttpFetcher(
            $client,
            new WebResearchUrlGuard($this->resolver()),
        );
        $cache = new Psr16Cache(new ArrayAdapter());
        $now = 1_750_000_000;

        foreach (['request-1', 'request-2'] as $requestId) {
            $body = json_encode(['request_id' => $requestId], JSON_THROW_ON_ERROR);
            (new WebhookSignatureVerifier($fetcher, $cache))->verify(
                $this->signedRequest(
                    $secret,
                    $body,
                    $requestId,
                    'user-1',
                    $now,
                ),
                $body,
                $now,
            );
        }

        self::assertSame(1, $requests);
    }

    public function testHandlerProcessesSignedEventOnceAndRejectsReplay(): void
    {
        $this->requireSodium();
        [$verifier, $secretKey] = $this->verifier();
        $requestId = 'request-1';
        $itemId = '11111111-1111-4111-8111-111111111111';
        $body = json_encode([
            'request_id' => $requestId,
            'status' => 'OK',
            'payload' => [],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();

        $processedDigests = [];
        $locked = false;
        $processorInvoked = false;
        $entity = $this->getMockBuilder(ImageEntity::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMeta', 'addMeta'])
            ->getMock();
        $entity->method('getMeta')->willReturnCallback(
            static function (string $key) use (
                $requestId,
                &$processedDigests,
            ): mixed {
                return match ($key) {
                    'falai_id' => $requestId,
                    'falai_webhook_digests' => $processedDigests,
                    default => null,
                };
            },
        );
        $entity->expects(self::once())->method('addMeta')->with(
            'falai_webhook_digests',
            self::callback(static function (array $digests) use (
                &$processedDigests,
                &$processorInvoked,
            ): bool {
                self::assertTrue($processorInvoked);
                $processedDigests = $digests;
                return count($digests) === 1;
            }),
        )->willReturnSelf();

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::exactly(2))->method('dispatch')->willReturn($entity);

        $processor = $this->getMockBuilder(ImageWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $processor
            ->expects(self::once())
            ->method('__invoke')
            ->with($entity, self::isInstanceOf(\stdClass::class))
            ->willReturnCallback(static function () use (
                &$locked,
                &$processorInvoked,
            ): void {
                self::assertTrue($locked);
                $processorInvoked = true;
            });

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(ImageWebhookProcessor::class)->willReturn($processor);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(2))
            ->method('wrapInTransaction')
            ->willReturnCallback(
                static function (callable $callback) use (
                    $em,
                    &$locked,
                ): mixed {
                    $locked = false;
                    return $callback($em);
                },
            );
        $em->expects(self::exactly(2))
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$locked): void {
                $locked = true;
            });
        $cache = new Psr16Cache(new ArrayAdapter());
        $handler = new WebhookRequestHandler(
            $dispatcher,
            $container,
            $em,
            $verifier,
            $cache,
            true,
        );

        $handler->handle($this->httpRequest(
            $secretKey,
            $body,
            $requestId,
            'user-1',
            $timestamp,
            $itemId,
        ));

        // The database marker remains authoritative across cache loss or a
        // process restart.
        $cache->clear();

        try {
            $handler->handle($this->httpRequest(
                $secretKey,
                $body,
                $requestId,
                'user-1',
                $timestamp,
                $itemId,
            ));
            self::fail('Replay must be rejected.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::CONFLICT, $error->statusCode);
        }
    }

    public function testHandlerIsFailClosedBeforeReadingUnsignedPayload(): void
    {
        $client = new MockHttpClient(new MockResponse('{}', [
            'response_headers' => ['content-type: application/json'],
        ]));
        $verifier = new WebhookSignatureVerifier(new PublicHttpFetcher(
            $client,
            new WebResearchUrlGuard($this->resolver()),
        ), new Psr16Cache(new ArrayAdapter()));
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new WebhookRequestHandler(
            $dispatcher,
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $verifier,
            $this->createMock(CacheInterface::class),
        );
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/webhooks/falai/11111111-1111-4111-8111-111111111111',
        );

        try {
            $handler->handle($request);
            self::fail('Disabled webhook must be rejected.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::SERVICE_UNAVAILABLE, $error->statusCode);
        }
    }

    public function testHandlerRejectsOversizedBodyBeforeFetchingJwks(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            self::fail('JWKS must not be fetched for an oversized body.');
        });
        $verifier = new WebhookSignatureVerifier(new PublicHttpFetcher(
            $client,
            new WebResearchUrlGuard($this->resolver()),
        ), new Psr16Cache(new ArrayAdapter()));
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new WebhookRequestHandler(
            $dispatcher,
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $verifier,
            new Psr16Cache(new ArrayAdapter()),
            true,
        );
        $itemId = '11111111-1111-4111-8111-111111111111';
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/webhooks/falai/' . $itemId,
        );
        $request = $request
            ->withHeader('X-Fal-Webhook-Request-Id', 'request-1')
            ->withHeader('X-Fal-Webhook-User-Id', 'user-1')
            ->withHeader('X-Fal-Webhook-Timestamp', (string) time())
            ->withHeader('X-Fal-Webhook-Signature', str_repeat('0', 128))
            ->withAttribute('id', $itemId)
            ->withBody((new StreamFactory())->createStream(
                str_repeat('x', 1024 * 1024 + 1),
            ));

        try {
            $handler->handle($request);
            self::fail('Oversized webhook bodies must be rejected.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::PAYLOAD_TOO_LARGE, $error->statusCode);
        }
    }

    public function testHandlerReadsBodyFromStreamThatReportsEofAfterEmptyRead(): void
    {
        [$verifier] = $this->verifier();
        $handler = new WebhookRequestHandler(
            $this->createMock(Dispatcher::class),
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $verifier,
            new Psr16Cache(new ArrayAdapter()),
            true,
        );
        // Like php://input: feof() stays false until a read returns ''.
        $body = new class ('{"request_id":"request-1"}') extends \Laminas\Diactoros\Stream {
            private int $offset = 0;

            public function __construct(private string $data)
            {
                parent::__construct('php://memory', 'r');
            }

            public function eof(): bool
            {
                return $this->offset > strlen($this->data);
            }

            public function read(int $length): string
            {
                $chunk = substr($this->data, $this->offset, $length);
                $this->offset += $chunk === '' ? 1 : strlen($chunk);

                return $chunk;
            }
        };
        $itemId = '11111111-1111-4111-8111-111111111111';
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/webhooks/falai/' . $itemId)
            ->withHeader('X-Fal-Webhook-Request-Id', 'request-1')
            ->withHeader('X-Fal-Webhook-User-Id', 'user-1')
            ->withHeader('X-Fal-Webhook-Timestamp', (string) time())
            ->withHeader('X-Fal-Webhook-Signature', str_repeat('0', 128))
            ->withAttribute('id', $itemId)
            ->withBody($body);

        try {
            $handler->handle($request);
            self::fail('A forged signature must be rejected.');
        } catch (HttpException $error) {
            // Reaching the signature check proves the body was read whole.
            self::assertSame(StatusCode::FORBIDDEN, $error->statusCode);
        }
    }

    /** @return array{WebhookSignatureVerifier,string} */
    private function verifier(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $client = new MockHttpClient(new MockResponse(json_encode([
            'keys' => [self::jwk($public)],
        ], JSON_THROW_ON_ERROR), [
            'response_headers' => ['content-type: application/json'],
        ]));

        return [
            new WebhookSignatureVerifier(new PublicHttpFetcher(
                $client,
                new WebResearchUrlGuard($this->resolver()),
            ), new Psr16Cache(new ArrayAdapter())),
            $secret,
        ];
    }

    private function signedRequest(
        string $secretKey,
        string $body,
        string $requestId,
        string $userId,
        int $timestamp,
    ): ServerRequestInterface {
        $message = implode("\n", [
            $requestId,
            $userId,
            (string) $timestamp,
            hash('sha256', $body),
        ]);
        $signature = bin2hex(sodium_crypto_sign_detached($message, $secretKey));
        $headers = [
            'X-Fal-Webhook-Request-Id' => $requestId,
            'X-Fal-Webhook-User-Id' => $userId,
            'X-Fal-Webhook-Timestamp' => (string) $timestamp,
            'X-Fal-Webhook-Signature' => $signature,
        ];
        $request = $this->createMock(ServerRequestInterface::class);
        $request
            ->method('getHeaderLine')
            ->willReturnCallback(
                static fn(string $name): string => $headers[$name] ?? '',
            );

        return $request;
    }

    private function httpRequest(
        string $secretKey,
        string $body,
        string $requestId,
        string $userId,
        int $timestamp,
        string $itemId,
    ): ServerRequestInterface {
        $signed = $this->signedRequest(
            $secretKey,
            $body,
            $requestId,
            $userId,
            $timestamp,
        );
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/webhooks/falai/' . $itemId,
        );
        foreach (
            [
            'X-Fal-Webhook-Request-Id',
            'X-Fal-Webhook-User-Id',
            'X-Fal-Webhook-Timestamp',
            'X-Fal-Webhook-Signature',
            ] as $header
        ) {
            $request = $request->withHeader(
                $header,
                $signed->getHeaderLine($header),
            );
        }

        return $request
            ->withAttribute('id', $itemId)
            ->withBody((new StreamFactory())->createStream($body));
    }

    private function resolver(): DnsResolverInterface
    {
        return new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return $host === 'rest.fal.ai' ? ['93.184.216.34'] : [];
            }
        };
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** @return array{kty:string,crv:string,x:string} */
    private static function jwk(string $publicKey): array
    {
        return [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => self::base64Url($publicKey),
        ];
    }

    private function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('The sodium extension is required for ED25519 tests.');
        }
    }
}
