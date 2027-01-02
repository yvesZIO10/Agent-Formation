<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\CreateOrderCommand;
use Billing\Domain\Entities\CouponEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Events\OrderCreatedEvent;
use Billing\Domain\Exceptions\CouponVoidType;
use Billing\Domain\Exceptions\InvalidCouponException;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Repositories\CouponRepositoryInterface;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\Repositories\PlanRepositoryInterface;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Domain\ValueObjects\TrialPeriodDays;
use Billing\Infrastructure\Tax\NullTaxEngine;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class CreateOrderCommandHandler
{
    public function __construct(
        private OrderRepositoryInterface $orepo,
        private WorkspaceRepositoryInterface $wrepo,
        private PlanRepositoryInterface $prepo,
        private CouponRepositoryInterface $crepo,
        private EventDispatcherInterface $dispatcher,
        private ServiceCollectionInterface $services,
        #[Inject('option.billing.trial_period_days')]
        private ?int $trialPeriodDays = null,
        #[Inject('option.billing.trial_without_payment')]
        private ?bool $trialWithoutPayment = null,
        #[Inject('option.billing.currency')]
        private ?string $currency = null,
        #[Inject('option.billing.tax_engine')]
        private string $taxEngine = NullTaxEngine::LOOKUP_KEY,
    ) {
    }

    /**
     * @param CreateOrderCommand $cmd
     * @return OrderEntity
     * @throws WorkspaceNotFoundException
     * @throws PlanNotFoundException
     * @throws InvalidCouponException
     */
    public function handle(CreateOrderCommand $cmd): OrderEntity
    {
        $ws = $cmd->workspace instanceof Id
            ? $this->wrepo->ofId($cmd->workspace) : $cmd->workspace;

        $plan = $cmd->plan instanceof Id
            ? $this->prepo->ofId($cmd->plan) : $cmd->plan;

        if ($plan instanceof PlanEntity && !$plan->isAvailable()) {
            throw new PlanNotFoundException($cmd->plan);
        }

        if (!$plan->getBillingCycle()->isRecurring()) {
            throw new InvalidArgumentException('A pack of credits is bought as a top-up, not as a subscription.');
        }

        $coupon = null;

        if ($cmd->coupon) {
            $coupon = $cmd->coupon instanceof CouponEntity
                ? $cmd->coupon
                : $this->crepo->ofUniqueKey($cmd->coupon);

            // Once per workspace, not on every early renewal: its renewals keep its cycle count.
            $used = $this->orepo->filterByWorkspace($ws)->filterByCoupon($coupon)
                ->filterByStatus(OrderStatus::COMPLETED)->count();
            if ($used > 0) {
                throw new InvalidCouponException($coupon, CouponVoidType::REDEMPTION_LIMIT);
            }
        }

        // As Claude Team: never fewer seats than the company uses, never more than the plan allows.
        $creators = $cmd->creatorSeats ?? $ws->seatsTaken(true);
        $learners = $cmd->learnerSeats ?? $ws->seatsTaken(false);
        if ($creators < $ws->seatsTaken(true) || $learners < $ws->seatsTaken(false)) {
            throw new InvalidArgumentException('Fewer seats than the people of the company and the invitations pending.');
        }
        $cap = $plan->getMemberCap()->value;
        $creatorCap = $plan->getCreatorCap();
        if (($cap !== null && $creators + $learners - 1 > $cap) || ($creatorCap !== null && $creators > $creatorCap)) {
            throw new InvalidArgumentException('More seats than the plan allows.');
        }

        $order = new OrderEntity(
            $ws,
            $plan,
            CurrencyCode::tryFrom((string) $this->currency) ?? CurrencyCode::XOF,
            new TrialPeriodDays($this->trialPeriodDays),
            $coupon,
            $creators,
            $learners,
        );

        try {
            /** @var TaxEngineInterface */
            $calculator = $this->services->get($this->taxEngine, TaxEngineInterface::class);
        } catch (\Throwable) {
            /** @var NullTaxEngine */
            $calculator = $this->services->get(NullTaxEngine::LOOKUP_KEY, TaxEngineInterface::class);
        }

        $result = $calculator->calculate($order);
        foreach ($result->lines as $line) {
            $order->addTax($line);
        }

        if (
            $this->trialWithoutPayment
            && $order->getTrialPeriodDays()->value > 0
        ) {
            // Mark the order as paid
            $order->pay();
        }

        if ($order->getTotalPrice()->value === 0) {
            $order->pay();
        }

        $this->orepo->add($order);

        // Dispatch the order created event
        $event = new OrderCreatedEvent($order);
        $this->dispatcher->dispatch($event);

        return $order;
    }
}
