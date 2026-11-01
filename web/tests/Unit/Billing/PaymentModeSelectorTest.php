<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Infrastructure\Payments\Gateways\PayPal\Client as PayPalClient;
use Billing\Infrastructure\Payments\Gateways\Stripe\Client as StripeClient;
use Billing\Infrastructure\Payments\PaymentModeSelector;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

final class PaymentModeSelectorTest extends TestCase
{
    public function testItNormalizesKnownModesAndFallsBackForUnknownMode(): void
    {
        $selector = new PaymentModeSelector();

        self::assertSame(
            'live',
            $selector->normalize(' LIVE ', ['test', 'live'], 'test')
        );
        self::assertSame(
            'sandbox',
            $selector->normalize('unexpected', ['sandbox', 'live'], 'sandbox')
        );
        self::assertSame(
            'test-secret',
            $selector->select(
                'unexpected',
                ['test' => 'test-secret', 'live' => 'live-secret'],
                'test'
            )
        );
    }

    public function testStripeClientSelectsNestedSecretOnServer(): void
    {
        $client = new StripeClient(
            new PaymentModeSelector(),
            'live',
            'sk_test_nested',
            'sk_live_nested'
        );

        self::assertSame('sk_live_nested', $client->getApiKey());
    }

    public function testPayPalClientSelectsNestedCredentialsOnServer(): void
    {
        $request = null;
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturnCallback(
                function (RequestInterface $sentRequest) use (&$request): Response {
                    $request = $sentRequest;
                    return new Response();
                }
            );

        $client = new PayPalClient(
            $httpClient,
            new RequestFactory(),
            new StreamFactory(),
            new PaymentModeSelector(),
            'live',
            'sandbox-client',
            'sandbox-secret',
            'live-client',
            'live-secret'
        );
        $client->sendRequest('GET', '/v1/test');

        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame('api-m.paypal.com', $request->getUri()->getHost());
        self::assertSame(
            'Basic ' . base64_encode('live-client:live-secret'),
            $request->getHeaderLine('Authorization')
        );
    }
}
