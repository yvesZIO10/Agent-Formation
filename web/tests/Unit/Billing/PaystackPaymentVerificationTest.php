<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Avatawork\Paystack\Client as PaystackClient;
use Avatawork\Paystack\Paystack;
use Avatawork\Paystack\TransactionVerifier;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use Billing\Infrastructure\Currency\ExchangeInterface;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Helper;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\CurrencyCode;
use Tests\Support\Fixtures;

final class PaystackPaymentVerificationTest extends TestCase
{
    private const REFERENCE = 'AW-ORDER.123=ok';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3);
        require_once $root . '/packages/avatawork/paystack/src/Client.php';
        require_once $root
            . '/packages/avatawork/paystack/src/TransactionVerifier.php';
        require_once $root . '/packages/avatawork/paystack/src/Paystack.php';
    }

    public function testCompletesOnlyAProviderVerifiedBoundTransaction(): void
    {
        $order = $this->order();
        $response = $this->transactionResponse($order);
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(static function (RequestInterface $request): bool {
                return $request->getMethod() === 'GET'
                    && $request->getUri()->getHost() === 'api.paystack.co'
                    && $request->getUri()->getPath()
                    === '/transaction/verify/' . rawurlencode(self::REFERENCE);
            }))
            ->willReturn(new JsonResponse($response));

        self::assertSame(
            '92837465',
            $this->gateway($http)->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            ),
        );
    }

    public function testRejectsAProviderAmountDifferentFromTheOrderTotal(): void
    {
        $order = $this->order();
        $response = $this->transactionResponse($order);
        $response['data']['amount'] = 1;
        $http = $this->createMock(ClientInterface::class);
        $http->method('sendRequest')->willReturn(new JsonResponse($response));

        $this->expectException(PaymentException::class);

        $this->gateway($http)->completePurchase(
            $order,
            ['trxref' => self::REFERENCE],
        );
    }

    public function testRejectsAnUnsafeReferenceBeforeAnyNetworkCall(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');

        $this->expectException(PaymentException::class);

        $this->gateway($http)->completePurchase(
            $this->order(),
            ['trxref' => '../attacker'],
        );
    }

    public function testTrialRetryDoesNotRepeatRefundOrSubscription(): void
    {
        $order = $this->trialOrder();
        [$http, $state] = $this->trialHttp($order);
        $gateway = $this->gateway($http);

        self::assertSame(
            'SUB_trialreconciled',
            $gateway->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            )
        );
        self::assertSame(
            'SUB_trialreconciled',
            $gateway->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            )
        );

        self::assertSame(1, $state->refundPosts);
        self::assertSame(1, $state->subscriptionPosts);
    }

    public function testTrialRetryReconcilesLostSubscriptionResponse(): void
    {
        $order = $this->trialOrder();
        [$http, $state] = $this->trialHttp($order, 'subscription');
        $gateway = $this->gateway($http);

        try {
            $gateway->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            );
            self::fail('Synthetic provider response loss was ignored.');
        } catch (ClientExceptionInterface $error) {
            self::assertSame('synthetic response loss', $error->getMessage());
        }

        self::assertSame(
            'SUB_trialreconciled',
            $gateway->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            )
        );
        self::assertSame(1, $state->refundPosts);
        self::assertSame(1, $state->subscriptionPosts);
    }

    public function testTrialRetryReconcilesLostRefundResponse(): void
    {
        $order = $this->trialOrder();
        [$http, $state] = $this->trialHttp($order, 'refund');
        $gateway = $this->gateway($http);

        try {
            $gateway->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            );
            self::fail('Synthetic refund response loss was ignored.');
        } catch (ClientExceptionInterface $error) {
            self::assertSame('synthetic response loss', $error->getMessage());
        }

        self::assertSame(
            'SUB_trialreconciled',
            $gateway->completePurchase(
                $order,
                ['trxref' => self::REFERENCE],
            )
        );
        self::assertSame(1, $state->refundPosts);
        self::assertSame(1, $state->subscriptionPosts);
    }

    public function testClientSelectsTheModeSecretOnlyOnTheServer(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(static function (RequestInterface $request): bool {
                return $request->getHeaderLine('Authorization')
                    === 'Bearer sk_live_selected';
            }))
            ->willReturn(new JsonResponse(['status' => true]));

        $client = new PaystackClient(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            secret: 'legacy_must_not_win',
            mode: 'live',
            testSecret: 'sk_test_not_selected',
            liveSecret: 'sk_live_selected',
        );

        $client->sendRequest('GET', '/transaction/verify/safe');
    }

    public function testCancellationReplayAcceptsNonRenewingProviderState(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())
            ->method('sendRequest')
            ->with(self::callback(static function (RequestInterface $request): bool {
                return $request->getMethod() === 'GET'
                    && $request->getUri()->getPath()
                    === '/subscription/SUB_alreadycancelled';
            }))
            ->willReturn(new JsonResponse([
                'status' => true,
                'data' => [
                    'subscription_code' => 'SUB_alreadycancelled',
                    'status' => 'non-renewing',
                ],
            ]));

        $this->gateway($http)->cancelSubscription('SUB_alreadycancelled');
        self::assertTrue(true);
    }

    public function testCancellationProviderFailureIsPropagated(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                new JsonResponse([
                    'status' => true,
                    'data' => [
                        'subscription_code' => 'SUB_activefixture',
                        'email_token' => 'token123',
                        'status' => 'active',
                    ],
                ]),
                new JsonResponse([
                    'status' => false,
                    'message' => 'provider unavailable',
                ])
            );

        $this->expectException(PaymentException::class);
        $this->gateway($http)->cancelSubscription('SUB_activefixture');
    }

    public function testSettingsTemplateNeverSerializesExistingSecrets(): void
    {
        $template = file_get_contents(
            dirname(__DIR__, 3)
            . '/packages/avatawork/paystack/src/settings.twig',
        );

        self::assertIsString($template);
        self::assertStringNotContainsString(
            "option.paystack.test.secret_key ?? ''",
            $template,
        );
        self::assertStringNotContainsString(
            "option.paystack.live.secret_key ?? ''",
            $template,
        );
        self::assertStringNotContainsString(
            'name="paystack[secret_key]"',
            $template,
        );
    }

    private function gateway(ClientInterface&MockObject $http): Paystack
    {
        $client = new PaystackClient(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            secret: 'sk_test_security_fixture',
        );
        $helper = new Helper(
            $this->createStub(ExchangeInterface::class),
            'avatawork.test',
            '1',
        );

        return new Paystack(
            $client,
            $helper,
            new UriFactory(),
            new TransactionVerifier(),
            true,
        );
    }

    private function order(): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('Audit credits'),
            new Price(12500),
            BillingCycle::ONE_TIME,
        );
        $plan->setCreditCount(new CreditCount(50));

        return new OrderEntity($workspace, $plan, CurrencyCode::USD);
    }

    private function trialOrder(): OrderEntity
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(
            new Title('Audit subscription trial'),
            new Price(12500),
            BillingCycle::MONTHLY,
        );
        $plan->setCreditCount(new CreditCount(50));

        return new OrderEntity(
            $workspace,
            $plan,
            CurrencyCode::USD,
            new TrialPeriodDays(14),
        );
    }

    /**
     * @return array{
     *   0:ClientInterface&MockObject,
     *   1:object{refundPosts:int,subscriptionPosts:int}
     * }
     */
    private function trialHttp(
        OrderEntity $order,
        ?string $lostEffect = null,
    ): array {
        $state = new class {
            public int $refundPosts = 0;
            public int $subscriptionPosts = 0;
            public bool $lost = false;
        };
        $lostResponse = new class (
            'synthetic response loss'
        ) extends RuntimeException implements ClientExceptionInterface
        {
        };
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::exactly(8))
            ->method('sendRequest')
            ->willReturnCallback(function (RequestInterface $request) use (
                $order,
                $state,
                $lostEffect,
                $lostResponse,
            ): JsonResponse {
                $method = $request->getMethod();
                $path = $request->getUri()->getPath();
                if (
                    $method === 'GET'
                    && str_starts_with(
                        $path,
                        '/transaction/verify/'
                    )
                ) {
                    return new JsonResponse(
                        $this->transactionResponse($order, true)
                    );
                }
                if ($method === 'GET' && $path === '/subscription') {
                    return new JsonResponse([
                        'status' => true,
                        'data' => $state->subscriptionPosts > 0
                            ? [$this->trialSubscription($order)]
                            : [],
                    ]);
                }
                if ($method === 'GET' && $path === '/refund') {
                    return new JsonResponse([
                        'status' => true,
                        'data' => $state->refundPosts > 0
                            ? [[
                                'transaction' => 92837465,
                                'amount' => 20,
                                'currency' => 'USD',
                                'status' => 'processed',
                            ]]
                            : [],
                    ]);
                }
                if ($method === 'POST' && $path === '/refund') {
                    $state->refundPosts++;
                    if ($lostEffect === 'refund' && !$state->lost) {
                        $state->lost = true;
                        throw $lostResponse;
                    }
                    return new JsonResponse(['status' => true, 'data' => []]);
                }
                if ($method === 'POST' && $path === '/subscription') {
                    $state->subscriptionPosts++;
                    if ($lostEffect === 'subscription' && !$state->lost) {
                        $state->lost = true;
                        throw $lostResponse;
                    }
                    return new JsonResponse([
                        'status' => true,
                        'data' => [
                            'subscription_code' => 'SUB_trialreconciled',
                        ],
                    ]);
                }

                throw new RuntimeException(
                    'Unexpected Paystack request ' . $method . ' ' . $path
                );
            });

        return [$http, $state];
    }

    /** @return array<string,mixed> */
    private function trialSubscription(OrderEntity $order): array
    {
        $start = \DateTimeImmutable::createFromInterface(
            $order->getCreatedAt()
        )->modify('+14 days');

        return [
            'customer' => ['id' => 27182],
            'plan' => [
                'plan_code' => 'PLN_trialfixture',
                'currency' => 'USD',
            ],
            'authorization' => [
                'authorization_code' => 'AUTH_trialfixture',
            ],
            'start' => $start->getTimestamp(),
            'status' => 'active',
            'amount' => 12500,
            'subscription_code' => 'SUB_trialreconciled',
        ];
    }

    /** @return array<string,mixed> */
    private function transactionResponse(
        OrderEntity $order,
        bool $trial = false,
    ): array {
        return [
            'status' => true,
            'message' => 'Verification successful',
            'data' => [
                'id' => 92837465,
                'status' => 'success',
                'reference' => self::REFERENCE,
                'amount' => $trial ? 20 : 12500,
                'currency' => 'USD',
                'metadata' => [
                    'order_id' => (string) $order->getId()->getValue(),
                    'plan_snapshot_id' => (string) $order->getPlan()
                        ->getId()
                        ->getValue(),
                    'plan_code' => 'PLN_trialfixture',
                ],
                'customer' => [
                    'id' => 27182,
                    'email' => $order->getWorkspace()
                        ->getOwner()
                        ->getEmail()
                        ->value,
                ],
                'authorization' => [
                    'authorization_code' => 'AUTH_trialfixture',
                ],
            ],
        ];
    }
}
