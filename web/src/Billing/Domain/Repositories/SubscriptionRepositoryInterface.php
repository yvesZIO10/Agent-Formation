<?php

declare(strict_types=1);

namespace Billing\Domain\Repositories;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Domain\ValueObjects\SubscriptionSortParameter;
use Billing\Domain\ValueObjects\SubscriptionStatus;
use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Workspace\Domain\Entities\WorkspaceEntity;

interface SubscriptionRepositoryInterface extends RepositoryInterface
{
    /**
     * Find entity by id
     *
     * @param Id $id
     * @return SubscriptionEntity
     * @throws SubscriptionNotFoundException
     */
    public function ofId(Id $id): SubscriptionEntity;

    /**
     * @param PaymentGateway $gateway 
     * @param ExternalId $id 
     * @return SubscriptionEntity 
     * @throws SubscriptionNotFoundException
     */
    public function ofExteranlId(
        PaymentGateway $gateway,
        ExternalId $id
    ): SubscriptionEntity;

    /**
     * @param SubscriptionStatus $status
     * @return static
     */
    public function filterByStatus(SubscriptionStatus $status): static;

    /**
     * The cards to charge, and the charges whose outcome is still unknown.
     *
     * @param DateTimeInterface $periodEndsBefore
     * @param DateTimeInterface $lastAttemptBefore
     * @return list<SubscriptionEntity>
     */
    public function dueForRenewal(
        DateTimeInterface $periodEndsBefore,
        DateTimeInterface $lastAttemptBefore,
        int $maxAttempts,
    ): array;

    public function ofRenewalReference(string $reference): ?SubscriptionEntity;

    /**
     * What nothing will renew by itself and ends before the date: prepaid
     * periods, and cards whose last renewal failed.
     *
     * @return list<SubscriptionEntity>
     */
    public function endingWithoutRenewal(DateTimeInterface $before): array;

    /**
     * @param Id|WorkspaceEntity $workspace
     * @return static
     */
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    /**
     * @param Id|PlanEntity $plan
     * @return static
     */
    public function filterByPlan(Id|PlanEntity $plan): static;

    /**
     * @param SortDirection $dir
     * @param null|SubscriptionSortParameter $sortParameter
     * @return static
     */
    public function sort(
        SortDirection $dir,
        ?SubscriptionSortParameter $sortParameter = null
    ): static;

    /**
     * @param SubscriptionEntity $cursor
     * @return Iterator<SubscriptionEntity>
     */
    public function startingAfter(SubscriptionEntity $cursor): Iterator;

    /**
     * @param SubscriptionEntity $cursor
     * @return Iterator<SubscriptionEntity>
     */
    public function endingBefore(SubscriptionEntity $cursor): Iterator;
}
