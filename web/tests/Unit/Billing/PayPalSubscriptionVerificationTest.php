<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Gateways\PayPal\Client;
use Billing\Infrastructure\Payments\Gateways\PayPal\PayPal;
use Billing\Infrastructure\Payments\Helper;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\TextResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriFactoryInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;

final class PayPalSubscriptionVerificationTest extends TestCase
{
    /** @dataProvider unpaidStatusProvider */
    public function testUnpaidOrInactiveSubscriptionIsRejected(
        string $status
    ): void {
        $order = $this->order();
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with('GET', '/v1/billing/subscriptions/I-SUBSCRIPTION123')
            ->willReturn(new JsonResponse(
                $this->subscription($order, $status)
            ));

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['subscription_id' => 'I-SUBSCRIPTION123']
        );
    }

    public function testSubscriptionBoundToAnotherPlanIsRejected(): void
    {
        $order = $this->order();
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new JsonResponse($this->subscription($order, 'ACTIVE')),
                new JsonResponse($this->plan($order, description: 'attacker-plan'))
            );

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['subscription_id' => 'I-SUBSCRIPTION123']
        );
    }

    public function testSubscriptionWithWrongAmountOrCurrencyIsRejected(): void
    {
        $order = $this->order();
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new JsonResponse($this->subscription($order, 'ACTIVE')),
                new JsonResponse($this->plan($order, value: '1.00'))
            );

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['subscription_id' => 'I-SUBSCRIPTION123']
        );
    }

    public function testExactActiveSubscriptionIsAccepted(): void
    {
        $order = $this->order();
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->withConsecutive(
                ['GET', '/v1/billing/subscriptions/I-SUBSCRIPTION123'],
                ['GET', '/v1/billing/plans/P-PLAN123']
            )
            ->willReturnOnConsecutiveCalls(
                new JsonResponse($this->subscription($order, 'ACTIVE')),
                new JsonResponse($this->plan($order))
            );

        self::assertSame(
            'I-SUBSCRIPTION123',
            $this->gateway($client)->completePurchase(
                $order,
                ['subscription_id' => 'I-SUBSCRIPTION123']
            )
        );
    }

    public function testCancellationReplayAcceptsTerminalProviderState(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with('GET', '/v1/billing/subscriptions/I-SUBSCRIPTION123')
            ->willReturn(new JsonResponse([
                'id' => 'I-SUBSCRIPTION123',
                'status' => 'CANCELLED',
            ]));

        $this->gateway($client)->cancelSubscription('I-SUBSCRIPTION123');
        self::assertTrue(true);
    }

    public function testCancellationProviderFailureIsPropagated(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->withConsecutive(
                ['GET', '/v1/billing/subscriptions/I-SUBSCRIPTION123'],
                [
                    'POST',
                    '/v1/billing/subscriptions/I-SUBSCRIPTION123/cancel',
                    ['reason' => 'Other'],
                ]
            )
            ->willReturnOnConsecutiveCalls(
                new JsonResponse([
                    'id' => 'I-SUBSCRIPTION123',
                    'status' => 'ACTIVE',
                ]),
                new EmptyResponse(503),
            );

        $this->expectException(PaymentException::class);
        $this->gateway($client)->cancelSubscription('I-SUBSCRIPTION123');
    }

    public function testOrderTokenInjectionIsRejectedBeforeRequest(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('sendRequest');

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $this->oneTimeOrder(),
            ['token' => 'ORDER123/../../capture?admin=true'],
        );
    }

    public function testOrderResponseIdMustMatchCallbackToken(): void
    {
        $order = $this->oneTimeOrder();
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with('GET', '/v2/checkout/orders/ORDER123456789')
            ->willReturn(new JsonResponse($this->paypalOrder(
                $order,
                'OTHER123456789',
            )));

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['token' => 'ORDER123456789'],
        );
    }

    public function testMalformedOrderResponseIsRejected(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new TextResponse('{not-json', 200));

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $this->oneTimeOrder(),
            ['token' => 'ORDER123456789'],
        );
    }

    public function testOrderAmountMismatchIsRejectedBeforeCapture(): void
    {
        $order = $this->oneTimeOrder();
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse($this->paypalOrder(
                $order,
                'ORDER123456789',
                amount: '1.00',
            )));

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['token' => 'ORDER123456789'],
        );
    }

    public function testCaptureCustomIdMismatchIsRejected(): void
    {
        $order = $this->oneTimeOrder();
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new JsonResponse($this->paypalOrder(
                    $order,
                    'ORDER123456789',
                )),
                new JsonResponse($this->paypalOrder(
                    $order,
                    'ORDER123456789',
                    status: 'COMPLETED',
                    captureAmount: '10.00',
                    captureCustomId: 'ORDER-attacker',
                ), 201),
            );

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['token' => 'ORDER123456789'],
        );
    }

    public function testCaptureAmountMismatchIsRejected(): void
    {
        $order = $this->oneTimeOrder();
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new JsonResponse($this->paypalOrder(
                    $order,
                    'ORDER123456789',
                )),
                new JsonResponse($this->paypalOrder(
                    $order,
                    'ORDER123456789',
                    status: 'COMPLETED',
                    captureAmount: '9.00',
                ), 201),
            );

        $this->expectException(PaymentException::class);
        $this->gateway($client)->completePurchase(
            $order,
            ['token' => 'ORDER123456789'],
        );
    }

    public function testExactOrderCaptureIsAccepted(): void
    {
        $order = $this->oneTimeOrder();
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->withConsecutive(
                ['GET', '/v2/checkout/orders/ORDER123456789'],
                ['POST', '/v2/checkout/orders/ORDER123456789/capture'],
            )
            ->willReturnOnConsecutiveCalls(
                new JsonResponse($this->paypalOrder(
                    $order,
                    'ORDER123456789',
                )),
                new JsonResponse($this->paypalOrder(
                    $order,
                    'ORDER123456789',
                    status: 'COMPLETED',
                    captureAmount: '10.00',
                ), 201),
            );

        self::assertSame(
            'ORDER123456789',
            $this->gateway($client)->completePurchase(
                $order,
                ['token' => 'ORDER123456789'],
            )
        );
    }

    public function testCompletedOrderReplayRequiresCaptureProof(): void
    {
        $order = $this->oneTimeOrder();
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse($this->paypalOrder(
                $order,
                'ORDER123456789',
                status: 'COMPLETED',
                captureAmount: '10.00',
            )));

        self::assertSame(
            'ORDER123456789',
            $this->gateway($client)->completePurchase(
                $order,
                ['token' => 'ORDER123456789'],
            )
        );
    }

    /** @return array<string,array{string}> */
    public static function unpaidStatusProvider(): array
    {
        return [
            'awaiting approval' => ['APPROVAL_PENDING'],
            'approved without active paid service' => ['APPROVED'],
            'suspended' => ['SUSPENDED'],
            'cancelled' => ['CANCELLED'],
        ];
    }

    private function gateway(Client $client): PayPal
    {
        $helper = $this->createMock(Helper::class);
        $helper->method('convert')->willReturn([
            new Price(1000),
            CurrencyCode::USD,
        ]);

        return new PayPal(
            $client,
            $this->createStub(UriFactoryInterface::class),
            $helper,
            true,
            'Avatawork',
            'USD'
        );
    }

    private function order(): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        return new OrderEntity(
            $workspace,
            new PlanEntity(
                new Title('Avatawork monthly'),
                new Price(1000),
                BillingCycle::MONTHLY
            ),
            CurrencyCode::USD
        );
    }

    private function oneTimeOrder(): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $order = new OrderEntity(
            $workspace,
            new PlanEntity(
                new Title('Avatawork credits'),
                new Price(1000),
                BillingCycle::ONE_TIME,
            ),
            CurrencyCode::USD,
        );
        $order->initiatePayment(new PaymentGateway(PayPal::LOOKUP_KEY));

        return $order;
    }

    /** @return array<string,mixed> */
    private function subscription(OrderEntity $order, string $status): array
    {
        return [
            'id' => 'I-SUBSCRIPTION123',
            'status' => $status,
            'plan_id' => 'P-PLAN123',
            'plan_overridden' => false,
            'quantity' => '1',
            'custom_id' => 'ORDER-' . (string) $order->getId()->getValue(),
        ];
    }

    /** @return array<string,mixed> */
    private function plan(
        OrderEntity $order,
        ?string $description = null,
        string $value = '10.00'
    ): array {
        $snapshot = $order->getPlan();

        return [
            'id' => 'P-PLAN123',
            'product_id' => (string) $snapshot->getPlan()?->getId()->getValue(),
            'status' => 'ACTIVE',
            'description' => $description
                ?? (string) $snapshot->getId()->getValue(),
            'billing_cycles' => [[
                'tenure_type' => 'REGULAR',
                'pricing_scheme' => [
                    'fixed_price' => [
                        'currency_code' => 'USD',
                        'value' => $value,
                    ],
                ],
                'frequency' => [
                    'interval_unit' => 'DAY',
                    'interval_count' => 30,
                ],
            ]],
        ];
    }

    /** @return array<string,mixed> */
    private function paypalOrder(
        OrderEntity $order,
        string $token,
        string $status = 'APPROVED',
        string $amount = '10.00',
        string $currency = 'USD',
        ?string $captureAmount = null,
        ?string $captureCustomId = null,
    ): array {
        $customId = 'ORDER-' . (string) $order->getId()->getValue();
        $purchaseUnit = [
            'custom_id' => $customId,
            'amount' => [
                'currency_code' => $currency,
                'value' => $amount,
            ],
        ];
        if ($captureAmount !== null) {
            $capture = [
                'id' => 'CAPTURE123456789',
                'status' => 'COMPLETED',
                'final_capture' => true,
                'amount' => [
                    'currency_code' => $currency,
                    'value' => $captureAmount,
                ],
            ];
            if ($captureCustomId !== null) {
                $capture['custom_id'] = $captureCustomId;
            }
            $purchaseUnit['payments'] = ['captures' => [$capture]];
        }

        return [
            'id' => $token,
            'status' => $status,
            'purchase_units' => [$purchaseUnit],
        ];
    }
}
