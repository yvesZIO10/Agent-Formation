<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\PaymentWebhookEventEntity;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * C2-34: on the production database engine, a webhook event id is stored
 * once per gateway, case-sensitively, and a second record is refused.
 */
final class PaymentWebhookEventTest extends MySqlTestCase
{
    protected function tearDown(): void
    {
        $this->service(EntityManagerInterface::class)->getConnection()->executeStatement(
            "DELETE FROM payment_webhook_event WHERE event_id LIKE 'evt_integration%'"
        );
        parent::tearDown();
    }

    public function testAnEventIsRecordedOncePerGateway(): void
    {
        // The repository and the entity manager must share one unit of work.
        $repository = $this->service(PaymentWebhookEventRepositoryInterface::class);
        $entityManager = $this->service(EntityManagerInterface::class);

        self::assertFalse($repository->has('stripe', 'evt_integration_1'));
        $repository->add(new PaymentWebhookEventEntity('stripe', 'evt_integration_1'));
        $repository->add(new PaymentWebhookEventEntity('paypal', 'evt_integration_1'));
        $entityManager->flush();
        $entityManager->clear();

        self::assertTrue($repository->has('stripe', 'evt_integration_1'));
        self::assertTrue($repository->has('paypal', 'evt_integration_1'));
        self::assertFalse($repository->has('stripe', 'EVT_INTEGRATION_1'), 'ids are case-sensitive');

        $this->expectException(UniqueConstraintViolationException::class);

        $entityManager->getConnection()->insert('payment_webhook_event', [
            'gateway' => 'stripe',
            'event_id' => 'evt_integration_1',
            'received_at' => '2026-10-05 12:00:00',
        ]);
    }
}
