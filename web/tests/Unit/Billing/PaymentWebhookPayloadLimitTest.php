<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Infrastructure\Payments\Gateways\PayPal\Client as PayPalClient;
use Billing\Infrastructure\Payments\Gateways\PayPal\WebhookRequestHandler as PayPalWebhook;
use Billing\Infrastructure\Payments\Gateways\Stripe\WebhookRequestHandler as StripeWebhook;
use Billing\Infrastructure\Payments\PaymentModeSelector;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class PaymentWebhookPayloadLimitTest extends TestCase
{
    private const OVERSIZED_BYTES = 1_048_577;

    /** @dataProvider invalidContentLengthProvider */
    public function testStripeRejectsInvalidOrOversizedContentLength(
        string $contentLength
    ): void {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new StripeWebhook(
            $dispatcher,
            new PaymentModeSelector(),
            testSecret: 'whsec_test',
        );

        $this->expectPayloadTooLarge(function () use (
            $handler,
            $contentLength
        ): void {
            $handler->handle($this->stripeRequest('{}', $contentLength));
        });
    }

    public function testStripeRejectsActualBodyAboveOneMegabyte(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new StripeWebhook(
            $dispatcher,
            new PaymentModeSelector(),
            testSecret: 'whsec_test',
        );

        $this->expectPayloadTooLarge(function () use ($handler): void {
            $handler->handle($this->stripeRequest(
                str_repeat('x', self::OVERSIZED_BYTES),
            ));
        });
    }

    /** @dataProvider invalidContentLengthProvider */
    public function testPayPalRejectsInvalidOrOversizedContentLengthBeforeApiCall(
        string $contentLength
    ): void {
        $client = $this->createMock(PayPalClient::class);
        $client->expects(self::never())->method('sendRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new PayPalWebhook(
            $dispatcher,
            $client,
            new PaymentModeSelector(),
            true,
            sandboxWebhookId: 'WH-test',
        );

        $this->expectPayloadTooLarge(function () use (
            $handler,
            $contentLength
        ): void {
            $handler->handle($this->payPalRequest('{}', $contentLength));
        });
    }

    public function testPayPalRejectsActualBodyAboveOneMegabyteBeforeApiCall(): void
    {
        $client = $this->createMock(PayPalClient::class);
        $client->expects(self::never())->method('sendRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new PayPalWebhook(
            $dispatcher,
            $client,
            new PaymentModeSelector(),
            true,
            sandboxWebhookId: 'WH-test',
        );

        $this->expectPayloadTooLarge(function () use ($handler): void {
            $handler->handle($this->payPalRequest(
                str_repeat('x', self::OVERSIZED_BYTES),
            ));
        });
    }

    /** @return array<string,array{string}> */
    public static function invalidContentLengthProvider(): array
    {
        return [
            'above one megabyte' => ['1048577'],
            'not a decimal integer' => ['1048576x'],
        ];
    }

    private function stripeRequest(
        string $body,
        ?string $contentLength = null,
    ): ServerRequest {
        $request = $this->request('/webhooks/stripe', $body, $contentLength);

        return $request->withHeader('Stripe-Signature', 'invalid');
    }

    private function payPalRequest(
        string $body,
        ?string $contentLength = null,
    ): ServerRequest {
        return $this->request('/webhooks/paypal', $body, $contentLength)
            ->withHeader('PAYPAL-AUTH-ALGO', 'SHA256withRSA')
            ->withHeader('PAYPAL-CERT-URL', 'https://api.paypal.test/cert')
            ->withHeader('PAYPAL-TRANSMISSION-ID', 'transmission-id')
            ->withHeader('PAYPAL-TRANSMISSION-TIME', '2026-07-15T00:00:00Z')
            ->withHeader('PAYPAL-TRANSMISSION-SIG', 'signature');
    }

    private function request(
        string $uri,
        string $body,
        ?string $contentLength,
    ): ServerRequest {
        $request = (new ServerRequest(uri: $uri, method: 'POST'))
            ->withBody((new StreamFactory())->createStream($body));
        if ($contentLength !== null) {
            $request = $request->withHeader('Content-Length', $contentLength);
        }

        return $request;
    }

    /** @param callable():void $operation */
    private function expectPayloadTooLarge(callable $operation): void
    {
        try {
            $operation();
            self::fail('Oversized payment webhook payload was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(
                StatusCode::PAYLOAD_TOO_LARGE,
                $exception->statusCode,
            );
        }
    }
}
