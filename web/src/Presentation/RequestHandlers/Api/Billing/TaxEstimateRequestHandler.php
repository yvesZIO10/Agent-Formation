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
use Billing\Domain\ValueObjects\Status;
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
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/plans/[uuid:id]/tax-estimate', method: RequestMethod::GET)]
class TaxEstimateRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ServiceCollectionInterface $services,
        #[Inject('option.billing.currency')]
        private ?string $currency = 'XOF',
        #[Inject('option.billing.tax_engine')]
        private string $taxEngine = NullTaxEngine::LOOKUP_KEY,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        $params = $request->getQueryParams();

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        try {
            /** @var PlanEntity */
            $plan = $this->dispatcher->dispatch(new ReadPlanCommand($id));
        } catch (PlanNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if ($plan->getStatus() !== Status::ACTIVE) {
            throw new NotFoundException(param: 'id');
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
}
