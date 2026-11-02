<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Application\Commands\ReadOrderCommand;
use Billing\Domain\Entities\OrderEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;

/**
 * Owns rollback cleanup, row locking, persistence, and payment audit writes.
 */
final class OrderPaymentTransaction
{
    public function __construct(
        private Dispatcher $dispatcher,
        private EntityManagerInterface $entityManager,
        private ?SecurityAuditTrail $audit,
    ) {
    }

    /** @param callable(OrderEntity):void $operation */
    public function commitCheckoutState(
        OrderEntity $order,
        callable $operation,
    ): void {
        try {
            $this->entityManager->getConnection()->transactional(
                function () use ($order, $operation): void {
                    $operation($order);
                    $this->entityManager->flush();
                }
            );
        } catch (Throwable $error) {
            // A rolled-back new order must not be inserted later by the
            // request-level flush with an uncommitted payment binding.
            $this->entityManager->clear();
            throw $error;
        }
    }

    /**
     * @param callable(OrderEntity):void $operation
     * @param array<string,bool|int|float|string|null> $auditMetadata
     */
    public function withLockedOrder(
        string $orderId,
        callable $operation,
        string $auditEvent,
        string $actorType,
        ?string $actorId,
        array $auditMetadata,
    ): OrderEntity {
        try {
            return $this->entityManager->getConnection()->transactional(
                function () use (
                    $orderId,
                    $operation,
                    $auditEvent,
                    $actorType,
                    $actorId,
                    $auditMetadata,
                ): OrderEntity {
                    /** @var OrderEntity $order */
                    $order = $this->dispatcher->dispatch(
                        new ReadOrderCommand($orderId)
                    );

                    // Refresh while acquiring the row lock. A callback that
                    // waited observes the committed state before proceeding.
                    $this->entityManager->refresh(
                        $order,
                        LockMode::PESSIMISTIC_WRITE
                    );
                    $operation($order);
                    $this->audit?->recordBestEffort(
                        $auditEvent,
                        'verified',
                        $actorType,
                        $actorId,
                        'order',
                        (string) $order->getId()->getValue(),
                        (string) $order->getWorkspace()->getId()->getValue(),
                        $auditMetadata,
                    );
                    $this->entityManager->flush();

                    return $order;
                }
            );
        } catch (Throwable $error) {
            // DBAL rolled back the transaction. Detach any in-memory changes
            // so the request-level flush cannot accidentally persist them.
            $this->entityManager->clear();
            throw $error;
        }
    }
}
