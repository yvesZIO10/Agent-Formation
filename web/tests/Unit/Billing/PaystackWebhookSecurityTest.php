<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Avatawork\Paystack\WebhookHandler;
use Billing\Infrastructure\Payments\Exceptions\WebhookException;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class PaystackWebhookSecurityTest extends TestCase
{
    private const SECRET = 'sk_test_security_fixture';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3)
            . '/packages/avatawork/paystack/src/WebhookHandler.php';
    }

    public function testAcceptsAValidSignedBoundedPayload(): void
    {
        $body = '{"event":"integration.ping","data":{}}';

        $this->handler(self::SECRET)->handle($this->request($body));

        self::assertTrue(true);
    }

    public function testRejectsInvalidSignatureInConstantTimePath(): void
    {
        $this->expectException(WebhookException::class);

        $this->handler(self::SECRET)->handle(
            $this->request(
                '{"event":"integration.ping","data":{}}',
                str_repeat('0', 128),
            ),
        );
    }

    public function testRejectsMalformedSignedJson(): void
    {
        $this->expectException(WebhookException::class);

        $this->handler(self::SECRET)->handle($this->request('{invalid'));
    }

    public function testRejectsPayloadDeclaredAboveOneMegabyte(): void
    {
        $this->expectException(WebhookException::class);

        $this->handler(self::SECRET)->handle(
            $this->request(
                '{"event":"integration.ping","data":{}}',
                contentLength: '1048577',
            ),
        );
    }

    public function testFailsClosedWhenWebhookSecretIsNotConfigured(): void
    {
        $this->expectException(RuntimeException::class);

        $this->handler(null)->handle(
            $this->request('{"event":"integration.ping","data":{}}'),
        );
    }

    private function handler(?string $secret): WebhookHandler
    {
        $container = $this->createStub(ContainerInterface::class);

        return new WebhookHandler(new Dispatcher($container), $secret);
    }

    private function request(
        string $body,
        ?string $signature = null,
        ?string $contentLength = null,
    ): ServerRequest {
        $signature ??= hash_hmac('sha512', $body, self::SECRET);
        $request = (new ServerRequest(uri: '/webhooks/paystack', method: 'POST'))
            ->withHeader('X-Paystack-Signature', $signature)
            ->withBody((new StreamFactory())->createStream($body));

        if ($contentLength !== null) {
            $request = $request->withHeader('Content-Length', $contentLength);
        }

        return $request;
    }
}
