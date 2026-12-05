<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Billing\Application\Commands\ListPlansCommand;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * The prices of the public site (the pricing section of the landing and /tarifs), read from the plans of the
 * administration so that the founder changes them without a deploy: for each billing cycle, the active plan shown
 * first (featured, else the lowest rank). Prices in minor units, as the plans keep them. Nothing of a company.
 */
#[Route(path: '/api/public/pricing', method: RequestMethod::GET)]
class PublicPricingRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cmd = new ListPlansCommand();
        $cmd->setStatus(1);
        $cmd->setLimit(100);

        /** @var array<string, PlanEntity> $chosen */
        $chosen = [];
        /** @var PlanEntity $plan */
        foreach ($this->dispatcher->dispatch($cmd) as $plan) {
            $cycle = $plan->getBillingCycle();
            if ($cycle !== BillingCycle::MONTHLY && $cycle !== BillingCycle::YEARLY) {
                continue;
            }
            $current = $chosen[$cycle->value] ?? null;
            if ($current === null || $this->rank($plan) < $this->rank($current)) {
                $chosen[$cycle->value] = $plan;
            }
        }

        $plans = [];
        foreach ($chosen as $cycle => $plan) {
            $plans[$cycle] = [
                'creator' => $plan->getPrice()->value,
                'learner' => $plan->getLearnerSeatPrice(),
                'minute' => $plan->getExtraMinutePrice(),
            ];
        }

        return new JsonResponse(['plans' => (object) $plans], headers: ['Cache-Control' => 'public, max-age=300']);
    }

    /**
     * Featured first, then the lowest rank.
     *
     * @return array{int, int}
     */
    private function rank(PlanEntity $plan): array
    {
        return [$plan->getIsFeatured()->value ? 0 : 1, (int) $plan->getSuperiority()->value];
    }
}
