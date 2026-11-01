<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;

final class PrivacySubscriptionCanceller
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubscriptionRepositoryInterface $subscriptions,
        private PaymentGatewayFactoryInterface $gateways,
    ) {
    }

    public function cancelForUserId(string $userId): int
    {
        $connection = $this->em->getConnection();
        $ids = $connection->fetchFirstColumn(
            'SELECT s.id FROM subscription s INNER JOIN workspace w'
            . ' ON w.id = s.workspace_id WHERE w.owner_id = ?',
            [$userId],
            [ParameterType::BINARY]
        );
        $cancelled = 0;

        foreach ($ids as $rawId) {
            $binary = is_resource($rawId)
                ? stream_get_contents($rawId)
                : (string) $rawId;
            $subscription = $this->subscriptions->ofId(
                new Id(Uuid::fromBytes((string) $binary)->toString())
            );

            if ($subscription->getCanceledAt() !== null) {
                continue;
            }

            $gatewayKey = trim($subscription->getPaymentGateway()->value);
            $externalId = trim($subscription->getExternalId()->value);
            if ($gatewayKey !== '' && $externalId !== '') {
                $this->gateways
                    ->create($gatewayKey)
                    ->cancelSubscription($externalId);
            }

            $subscription->cancel();
            $this->em->flush();
            $cancelled++;
        }

        return $cancelled;
    }
}
