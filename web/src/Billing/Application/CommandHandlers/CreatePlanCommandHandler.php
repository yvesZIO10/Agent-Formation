<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\CreatePlanCommand;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Events\PlanCreatedEvent;
use Billing\Domain\Repositories\PlanRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

class CreatePlanCommandHandler
{
    /**
     * @param PlanRepositoryInterface $repo
     * @param EventDispatcherInterface $dispatcher
     * @return void
     */
    public function __construct(
        private PlanRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @param CreatePlanCommand $cmd
     * @return PlanEntity
     */
    public function handle(CreatePlanCommand $cmd): PlanEntity
    {
        $plan = new PlanEntity(
            $cmd->title,
            $cmd->price,
            $cmd->billingCycle
        );

        if ($cmd->description) {
            $plan->setDescription($cmd->description);
        }

        if ($cmd->superiority) {
            $plan->setSuperiority($cmd->superiority);
        }

        if ($cmd->status) {
            $plan->setStatus($cmd->status);
        }

        if ($cmd->isFeatured) {
            $plan->setIsFeatured($cmd->isFeatured);
        }

        if ($cmd->icon) {
            $plan->setIcon($cmd->icon);
        }

        if ($cmd->featureList) {
            $plan->setFeatureList($cmd->featureList);
        }

        if ($cmd->memberCap) {
            $plan->setMemberCap($cmd->memberCap);
        }

        if (array_key_exists('creator_cap', $cmd->caps)) {
            $plan->setCreatorCap($cmd->caps['creator_cap']);
        }

        if (array_key_exists('storage_cap_bytes', $cmd->caps)) {
            $plan->setStorageCapBytes($cmd->caps['storage_cap_bytes']);
        }


        if (array_key_exists('learner_seat_price', $cmd->caps)) {
            $plan->setLearnerSeatPrice((int) $cmd->caps['learner_seat_price']);
        }


        if (array_key_exists('creator_credits', $cmd->caps) || array_key_exists('learner_credits', $cmd->caps)) {
            $plan->setCredits(
                (int) ($cmd->caps['creator_credits'] ?? $plan->getCreatorCredits()),
                (int) ($cmd->caps['learner_credits'] ?? $plan->getLearnerCredits()),
            );
        }

        if ($cmd->tier !== null) {
            $plan->setTier($cmd->tier);
        }

        if ($cmd->hasFeatureFlags) {
            $plan->setFeatureFlags($cmd->featureFlags);
        }

        if ($cmd->hasConfig) {
            $plan->setConfig($cmd->config);
        }

        // Add the plan to the repository
        $this->repo->add($plan);

        // Dispatch the plan created event
        $event = new PlanCreatedEvent($plan);
        $this->dispatcher->dispatch($event);

        return $plan;
    }
}
