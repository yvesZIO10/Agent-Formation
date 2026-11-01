<?php

declare(strict_types=1);

namespace Billing\Application\CommandHandlers;

use Billing\Application\Commands\RecordSubscriptionPaymentCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Domain\ValueObjects\SubscriptionPaymentOutcome;
use Shared\Domain\ValueObjects\Id;

class RecordSubscriptionPaymentCommandHandler
{
    public function __construct(
        private SubscriptionRepositoryInterface $repo,
    ) {
    }

    /**
     * @throws SubscriptionNotFoundException
     */
    public function handle(RecordSubscriptionPaymentCommand $cmd): SubscriptionEntity
    {
        $sub = $cmd->subscription instanceof Id
            ? $this->repo->ofId($cmd->subscription)
            : $cmd->subscription;

        match ($cmd->outcome) {
            SubscriptionPaymentOutcome::PAID => $sub->recordPayment($cmd->reportedAt),
            SubscriptionPaymentOutcome::FAILED => $sub->recordPaymentFailure($cmd->reportedAt),
        };

        return $sub;
    }
}
