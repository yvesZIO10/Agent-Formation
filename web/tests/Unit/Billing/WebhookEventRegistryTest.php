<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\Entities\PaymentWebhookEventEntity;
use Billing\Domain\Repositories\PaymentWebhookEventRepositoryInterface;
use Billing\Infrastructure\Payments\WebhookEventRegistry;
use PHPUnit\Framework\TestCase;

/** C2-34: an event id is new once, then recorded; gateways do not share ids. */
final class WebhookEventRegistryTest extends TestCase
{
    public function testAnEventIsNewOnceAndRecordedWithItsGateway(): void
    {
        $repository = $this->createMock(PaymentWebhookEventRepositoryInterface::class);
        $repository->method('has')->willReturnOnConsecutiveCalls(false, true);
        $repository->expects(self::once())->method('add')->with(self::callback(
            static fn (PaymentWebhookEventEntity $event): bool => $event->getGateway() === 'stripe'
                && $event->getEventId() === 'evt_1',
        ))->willReturnSelf();
        $registry = new WebhookEventRegistry($repository);

        self::assertTrue($registry->isNew('stripe', 'evt_1'));
        self::assertFalse($registry->isNew('stripe', 'evt_1'));
    }
}
