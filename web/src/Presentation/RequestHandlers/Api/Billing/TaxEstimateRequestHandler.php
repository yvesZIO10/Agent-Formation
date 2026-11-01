<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Commands\ReadCouponCommand;
use Billing\Application\Commands\ReadPlanCommand;
use Billing\Domain\Entities\CouponEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Exceptions\CouponNotFoundException;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use Billing\Infrastructure\Tax\NullTaxEngine;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Symfony\Component\Intl\Currencies;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/plans/[custom:id]/tax-estimate', method: RequestMethod::GET)]
#[Route(path: '/plans/[uuid:id]/tax-estimate', method: RequestMethod::GET)]
class TaxEstimateRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ServiceCollectionInterface $services,
        #[Inject('option.billing.currency')]
        private ?string $currency = 'USD',
        #[Inject('option.billing.tax_engine')]
        private string $taxEngine = NullTaxEngine::LOOKUP_KEY,
        #[Inject('option.billing.custom_credits.enabled')]
        private bool $customCreditsEnabled = false,
        #[Inject('option.billing.credits_per_currency')]
        private float $creditsPerCurrency = 0,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        $params = $request->getQueryParams();

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        if ($id === 'custom') {
            $plan = $this->buildCustomCreditPlan($request, $ws);
        } else {
            try {
                /** @var PlanEntity */
                $plan = $this->dispatcher->dispatch(new ReadPlanCommand($id));
            } catch (PlanNotFoundException $th) {
                throw new NotFoundException(param: 'id', previous: $th);
            }
        }

        $coupon = null;
        $couponCode = $params['coupon'] ?? null;
        if ($couponCode) {
            try {
                /** @var CouponEntity */
                $coupon = $this->dispatcher->dispatch(new ReadCouponCommand($couponCode));
            } catch (CouponNotFoundException $th) {
                throw new UnprocessableEntityException('Invalid coupon', 'coupon', $th);
            }
        }

        try {
            $order = new OrderEntity(
                $ws,
                $plan,
                CurrencyCode::tryFrom($this->currency) ?? CurrencyCode::USD,
                new TrialPeriodDays(null),
                $coupon
            );
        } catch (\Throwable) {
            $subtotal = $plan->getPrice()->value;
            return new JsonResponse([
                'tax_lines' => [],
                'tax_total' => 0,
                'subtotal' => $subtotal,
                'total' => $subtotal,
            ]);
        }

        try {
            /** @var TaxEngineInterface */
            $calculator = $this->services->get($this->taxEngine, TaxEngineInterface::class);
        } catch (\Throwable) {
            /** @var TaxEngineInterface */
            $calculator = $this->services->get(NullTaxEngine::LOOKUP_KEY, TaxEngineInterface::class);
        }

        try {
            $taxResult = $calculator->calculate($order);
        } catch (\Throwable) {
            $taxResult = (new NullTaxEngine())->calculate($order);
        }

        $subtotal = $order->getSubtotal()->value;
        $discount = $order->getDiscount()->value;
        $taxTotal = $taxResult->getTaxTotal()->value;

        return new JsonResponse([
            'tax_lines' => array_map(
                fn($line) => $line->jsonSerialize(),
                $taxResult->lines
            ),
            'tax_total' => $taxTotal,
            'subtotal' => $subtotal,
            'total' => ($subtotal - $discount) + $taxTotal,
        ]);
    }

    /**
     * Build a custom credit plan for tax estimate
     */
    private function buildCustomCreditPlan(
        ServerRequestInterface $request,
        WorkspaceEntity $ws
    ): PlanEntity {
        if (!$this->customCreditsEnabled) {
            throw new UnprocessableEntityException('Custom credits are not enabled');
        }

        if (!$ws->getSubscription()) {
            throw new UnprocessableEntityException('Workspace does not have a subscription');
        }

        $amount = (int) ($request->getQueryParams()['amount'] ?? 0);
        if ($amount <= 0) {
            throw new UnprocessableEntityException('Invalid amount', 'amount');
        }

        if ($this->creditsPerCurrency <= 0) {
            throw new UnprocessableEntityException(
                'Credits per currency must be greater than zero.'
            );
        }

        $fraction = Currencies::getFractionDigits($this->currency);
        $credits = ($amount / 10 ** $fraction) * $this->creditsPerCurrency;

        $plan = new PlanEntity(
            new Title('Credit purchase'),
            new Price($amount),
            BillingCycle::ONE_TIME
        );

        $plan->setCreditCount(new CreditCount($credits));
        return $plan;
    }
}
