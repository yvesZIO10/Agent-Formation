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
        /** @var list<PlanEntity> $active */
        $active = [];
        /** @var PlanEntity $plan */
        foreach ($this->dispatcher->dispatch($cmd) as $plan) {
            $cycle = $plan->getBillingCycle();
            if ($cycle !== BillingCycle::MONTHLY && $cycle !== BillingCycle::YEARLY) {
                continue;
            }
            $active[] = $plan;
            $current = $chosen[$cycle->value] ?? null;
            if ($current === null || $this->rank($plan) < $this->rank($current)) {
                $chosen[$cycle->value] = $plan;
            }
        }

        usort(
            $active,
            static fn(PlanEntity $a, PlanEntity $b): int => [
                (int) $a->getSuperiority()->value,
                $a->getPrice()->value,
                $a->getTitle()->value,
            ] <=> [
                (int) $b->getSuperiority()->value,
                $b->getPrice()->value,
                $b->getTitle()->value,
            ],
        );

        $plans = [];
        foreach ($chosen as $cycle => $plan) {
            $plans[$cycle] = [
                'id' => (string) $plan->getId(),
                'title' => preg_replace('/^PROVISOIRE\s*-\s*/u', '', $plan->getTitle()->value),
                'creator' => $plan->getPrice()->value,
                'learner' => $plan->getLearnerSeatPrice(),
            ];
        }

        $items = array_map(static function (PlanEntity $plan): array {
            $features = [];
            foreach ($plan->getFeatureList()->value as $line) {
                $trimmed = trim((string) $line);
                if ($trimmed === '') {
                    continue;
                }
                if (str_starts_with($trimmed, '-')) {
                    continue;
                }
                $features[] = ltrim($trimmed, '+ ');
            }

            return [
                'id' => (string) $plan->getId(),
                'title' => preg_replace('/^PROVISOIRE\s*-\s*/u', '', $plan->getTitle()->value),
                'description' => $plan->getDescription()->value ?? '',
                'billing_cycle' => $plan->getBillingCycle()->value,
                'tier' => $plan->getTier(),
                'is_featured' => (bool) $plan->getIsFeatured()->value,
                'superiority' => (int) $plan->getSuperiority()->value,
                'creator' => $plan->getPrice()->value,
                'learner' => $plan->getLearnerSeatPrice(),
                'creator_credits' => $plan->getCreatorCredits(),
                'learner_credits' => $plan->getLearnerCredits(),
                'member_cap' => $plan->getMemberCap()->value,
                'creator_cap' => $plan->getCreatorCap(),
                'storage_cap_bytes' => $plan->getStorageCapBytes(),
                'features' => $features,
            ];
        }, $active);

        return new JsonResponse(
            ['plans' => (object) $plans, 'items' => $items],
            headers: ['Cache-Control' => 'public, max-age=30, must-revalidate'],
        );
    }

    /**
     * Featured paid plan first, then non-free plans by rank, then free plans.
     *
     * @return array{int, int, int}
     */
    private function rank(PlanEntity $plan): array
    {
        $isFree = $plan->getPrice()->value <= 0 && $plan->getLearnerSeatPrice() <= 0 ? 1 : 0;

        return [$isFree, $plan->getIsFeatured()->value ? 0 : 1, (int) $plan->getSuperiority()->value];
    }
}
