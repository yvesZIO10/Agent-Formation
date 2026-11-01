<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Shared infrastructure dependencies for reservation collaborators.
 */
final readonly class CreditReservationInfrastructure
{
    public function __construct(
        public EntityManagerInterface $entityManager,
        public BillingService $billing,
        public ?LoggerInterface $logger = null,
    ) {
    }

    public function lockWorkspace(\Workspace\Domain\Entities\WorkspaceEntity $workspace): void
    {
        $this->entityManager->lock($workspace, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
        \Shared\Infrastructure\Persistence\ManagedEntityRefresh::refresh($this->entityManager, $workspace, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
        if ($subscription = $workspace->getSubscription()) {
            \Shared\Infrastructure\Persistence\ManagedEntityRefresh::refresh($this->entityManager, $subscription, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
        }
    }
}
