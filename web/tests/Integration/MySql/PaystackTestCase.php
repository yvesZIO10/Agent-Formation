<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Application;
use Billing\Application\Services\SubscriptionRenewalService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Billing\Infrastructure\Payments\Paystack\PaystackClient;
use Billing\Infrastructure\Payments\Paystack\PaystackWebhookHandler;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use Presentation\ServerRequestHandler;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Domain\ValueObjects\CurrencyCode;

/** The real gateway, over real HTTP, against tests/fake-paystack.php. */
abstract class PaystackTestCase extends HttpTestCase
{
    protected const SECRET = 'sk_test_only_for_the_fake_server';

    /** @var resource|null */
    private static $server = null;
    private static string $stateFile = '';
    private static string $url = '';

    public static function setUpBeforeClass(): void
    {
        self::$stateFile = (string) tempnam(sys_get_temp_dir(), 'paystack');
        $port = 18000 + getmypid() % 1000;
        self::$url = "http://127.0.0.1:$port";
        self::$server = proc_open(
            ['php', '-S', "127.0.0.1:$port", dirname(__DIR__, 2) . '/fake-paystack.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['FAKE_PAYSTACK_STATE' => self::$stateFile, 'PATH' => getenv('PATH')],
        );

        for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', $port) === false; $try++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        unlink(self::$stateFile);
    }

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(self::$stateFile, '{}');

        $client = new PaystackClient(
            $this->service(ClientInterface::class),
            $this->service(RequestFactoryInterface::class),
            $this->service(StreamFactoryInterface::class),
            self::SECRET,
            self::$url,
        );
        $app = $this->service(Application::class);
        $app->set(PaystackClient::class, $client);
        $paystack = new Paystack(
            $client,
            $this->service(\Billing\Infrastructure\Payments\Helper::class),
            $this->service(\Psr\Http\Message\UriFactoryInterface::class),
            $this->service(\Shared\Infrastructure\Crypto\EncrypterInterface::class),
        );
        $app->set(Paystack::class, $paystack);
        $this->service(PaymentGatewayFactoryInterface::class)->register(Paystack::LOOKUP_KEY, $paystack);
        $this->renewals = new SubscriptionRenewalService(
            $paystack,
            $this->service(\Billing\Domain\Repositories\SubscriptionRepositoryInterface::class),
            $this->service(\Billing\Domain\Repositories\OrderRepositoryInterface::class),
            $this->service(EntityManagerInterface::class),
            $this->service(\Psr\Log\LoggerInterface::class),
        );
        $app->set(SubscriptionRenewalService::class, $this->renewals);
        // The purchases of the market place pay through this Paystack too.
        $purchases = new \Learning\Application\Purchases(
            $this->service(\Doctrine\DBAL\Connection::class),
            $paystack,
            $this->service(\Presentation\Security\CanonicalPublicUrl::class),
            $this->service(\Learning\Application\Coupons::class),
        );
        $app->set(\Learning\Application\Purchases::class, $purchases);
        $app->set(PaystackWebhookHandler::class, new PaystackWebhookHandler(
            $client,
            $this->service(\Billing\Application\Services\OrderPaymentService::class),
            $this->renewals,
            $this->service(\Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface::class),
            $this->service(\Billing\Infrastructure\Payments\WebhookEventRegistry::class),
            $purchases,
            $this->refunds(),
            $this->payouts(),
        ));
    }

    protected SubscriptionRenewalService $renewals;

    /** The payouts of the market place, through this Paystack. */
    protected function payouts(): \Learning\Application\Payouts
    {
        $payouts = new \Learning\Application\Payouts(
            $this->service(\Doctrine\DBAL\Connection::class),
            $this->service(Paystack::class),
            $this->service(\Learning\Application\Refunds::class),
        );
        $this->service(Application::class)->set(\Learning\Application\Payouts::class, $payouts);

        return $payouts;
    }

    /** The refunds of the market place, through this Paystack. */
    protected function refunds(): \Learning\Application\Refunds
    {
        $refunds = new \Learning\Application\Refunds(
            $this->service(\Doctrine\DBAL\Connection::class),
            $this->service(Paystack::class),
            $this->service(\Psr\EventDispatcher\EventDispatcherInterface::class),
        );
        $this->service(Application::class)->set(\Learning\Application\Refunds::class, $refunds);

        return $refunds;
    }

    /** @return array<string,mixed> */
    protected function world(): array
    {
        return json_decode((string) file_get_contents(self::$stateFile), true) ?: [];
    }

    /** @param array<string,mixed> $changes */
    protected function setWorld(array $changes): void
    {
        file_put_contents(self::$stateFile, json_encode(array_replace($this->world(), $changes)));
    }

    /** What Paystack has for this reference. */
    protected function transaction(string $reference, string $status, int $amount, array $more = []): void
    {
        $transactions = $this->world()['transactions'] ?? [];
        $transactions[$reference] = ['status' => $status, 'amount' => $amount, ...$more];
        $this->setWorld(['transactions' => $transactions]);
    }

    /** @return list<array<string,mixed>> */
    protected function requestsTo(string $path): array
    {
        return array_values(array_filter(
            $this->world()['requests'] ?? [],
            static fn(array $request): bool => str_starts_with($request['path'], $path),
        ));
    }

    /** A plan and a pending order bound to Paystack, as checkout leaves them. */
    protected function pendingOrder(Company $company, int $price = 25000): OrderEntity
    {
        $plan = new PlanEntity(new Title('Plan paye'), new Price($price), BillingCycle::MONTHLY);
        $snapshot = $plan->getSnapshot();
        $this->em()->persist($plan);
        $this->em()->persist($snapshot);

        $workspace = $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $company->workspace->getId());
        $order = new OrderEntity($workspace, $plan, CurrencyCode::from('XOF'));
        $order->initiatePayment(new \Billing\Domain\ValueObjects\PaymentGateway(Paystack::LOOKUP_KEY));
        $this->em()->persist($order);
        $this->em()->flush();

        return $order;
    }

    protected function webhook(string $body, ?string $signature = null, string $gateway = 'paystack'): ResponseInterface
    {
        $this->em()->clear();
        $this->scope()->reset();

        $request = (new ServerRequest())
            ->withMethod('POST')
            ->withUri(new Uri('https://app.example.test/webhooks/' . $gateway))
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Paystack-Signature', $signature ?? hash_hmac('sha512', $body, self::SECRET))
            ->withBody((new StreamFactory())->createStream($body));

        $response = $this->service(ServerRequestHandler::class)->handle($request);

        if ($response->getStatusCode() < 400) {
            $this->em()->flush();
        }
        $this->em()->clear();
        $this->scope()->disable();

        return $response;
    }

    protected function chargeSuccess(string $reference): string
    {
        return json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference, 'status' => 'success']]);
    }
}
