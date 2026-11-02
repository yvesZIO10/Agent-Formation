<?php

declare(strict_types=1);

namespace Billing\Infrastructure;

use Application;
use Billing\Domain\Repositories\CouponRepositoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;
use Billing\Domain\Repositories\PlanRepositoryInterface;
use Billing\Domain\Repositories\PlanSnapshotRepositoryInterface;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Infrastructure\Currency\Exchange;
use Billing\Infrastructure\Currency\ExchangeInterface;
use Billing\Infrastructure\Currency\RateProviderCollection;
use Billing\Infrastructure\Currency\RateProviderCollectionInterface;
use Billing\Infrastructure\Currency\RateProviders\CurrencyApi\CurrencyApi;
use Billing\Infrastructure\Currency\RateProviders\NullRateProvider;
use Billing\Infrastructure\Payments\PaymentGatewayFactory;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Billing\Infrastructure\Repositories\DoctrineOrm\CouponRepository;
use Billing\Infrastructure\Repositories\DoctrineOrm\OrderRepository;
use Billing\Infrastructure\Repositories\DoctrineOrm\PaymentWebhookEventRepository;
use Billing\Infrastructure\Repositories\DoctrineOrm\PlanRepository;
use Billing\Infrastructure\Repositories\DoctrineOrm\PlanSnapshotRepository;
use Billing\Infrastructure\Repositories\DoctrineOrm\SubscriptionRepository;
use Billing\Infrastructure\Tax\NullTaxEngine;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Override;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

class BillingModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private PaymentGatewayFactory $factory,
        private ContainerInterface $container,
        private ServiceCollectionInterface $serviceCollection,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app
            ->set(
                PlanRepositoryInterface::class,
                PlanRepository::class
            )
            ->set(
                PlanSnapshotRepositoryInterface::class,
                PlanSnapshotRepository::class
            )
            ->set(
                SubscriptionRepositoryInterface::class,
                SubscriptionRepository::class
            )
            ->set(
                OrderRepositoryInterface::class,
                OrderRepository::class
            )
            ->set(
                CouponRepositoryInterface::class,
                CouponRepository::class
            )
            ->set(
                PaymentWebhookEventRepositoryInterface::class,
                PaymentWebhookEventRepository::class
            );

        // The one payment gateway
        $this->factory->register(Paystack::LOOKUP_KEY, Paystack::class);
        $this->app->set(
            PaymentGatewayFactoryInterface::class,
            $this->factory
        );

        $this->registerCurrencyLayer();
        $this->registerTaxLayer();
    }

    private function registerTaxLayer(): void
    {
        $this->serviceCollection->add(
            NullTaxEngine::LOOKUP_KEY,
            NullTaxEngine::class,
            TaxEngineInterface::class
        );
    }

    private function registerCurrencyLayer(): void
    {
        $this->app->set(
            ExchangeInterface::class,
            Exchange::class
        );

        $collection = new RateProviderCollection($this->container);
        $collection
            ->add(NullRateProvider::LOOKUP_KEY, NullRateProvider::class)
            ->add(CurrencyApi::LOOKUP_KEY, CurrencyApi::class);

        $this->app->set(
            RateProviderCollectionInterface::class,
            $collection
        );
    }
}
