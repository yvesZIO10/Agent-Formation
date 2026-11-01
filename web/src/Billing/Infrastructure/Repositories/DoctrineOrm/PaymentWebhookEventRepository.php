<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Repositories\DoctrineOrm;

use Billing\Domain\Entities\PaymentWebhookEventEntity;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PaymentWebhookEventRepository extends AbstractRepository implements
    PaymentWebhookEventRepositoryInterface
{
    private const ENTITY_CLASS = PaymentWebhookEventEntity::class;
    private const ALIAS = 'payment_webhook_event';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function has(string $gateway, string $eventId): bool
    {
        return $this->em->find(self::ENTITY_CLASS, ['gateway' => $gateway, 'eventId' => $eventId]) !== null;
    }

    #[Override]
    public function add(PaymentWebhookEventEntity $event): static
    {
        $this->em->persist($event);

        return $this;
    }
}
