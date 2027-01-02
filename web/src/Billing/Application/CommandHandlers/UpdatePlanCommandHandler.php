<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\UpdatePlanCommand;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Events\PlanUpdatedEvent;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Repositories\PlanRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

class UpdatePlanCommandHandler
{
    public function __construct(
        private PlanRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @throws PlanNotFoundException
     */
    public function handle(UpdatePlanCommand $cmd): PlanEntity
    {
        $plan = $this->repo->ofId($cmd->id);

        if ($cmd->title) {
            $plan->setTitle($cmd->title);
        }

        if ($cmd->price) {
            $plan->setPrice($cmd->price);
        }

        if ($cmd->billingCycle) {
            $plan->setBillingCycle($cmd->billingCycle);
        }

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

        if ($cmd->updateSnapshots) {
            $plan->resyncSnapshots();
        }

        // Dispatch the plan updated event
        $event = new PlanUpdatedEvent($plan);
        $this->dispatcher->dispatch($event);

        return $plan;
    }
}
