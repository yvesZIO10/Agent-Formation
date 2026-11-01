<?php

declare(strict_types=1);

namespace Presentation\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Watch\Application\Services\WatchOperationalState;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchStatus;

final class WatchOperationalStateResolver
{
    private const OVERDUE_GRACE_MINUTES = 5;

    public function resolve(
        WatchEntity $watch,
        ?DateTimeImmutable $now = null,
    ): WatchOperationalState {
        $now ??= new DateTimeImmutable();
        $overdue = $this->isOverdue($watch, $now);
        $status = match (true) {
            $watch->getStatus() === WatchStatus::ARCHIVED => 'archived',
            $watch->getStatus() === WatchStatus::PAUSED => 'paused',
            $watch->getHealth() === WatchHealth::ERROR => 'error',
            $watch->getHealth() === WatchHealth::DEGRADED => 'degraded',
            $overdue => 'overdue',
            default => 'healthy',
        };

        return new WatchOperationalState($status, $overdue);
    }

    private function isOverdue(
        WatchEntity $watch,
        DateTimeImmutable $now,
    ): bool {
        if ($watch->getStatus() !== WatchStatus::ACTIVE) {
            return false;
        }

        $nextRunAt = $watch->getNextRunAt();
        if (!$nextRunAt instanceof DateTimeInterface) {
            return true;
        }

        $deadline = $now->modify(
            '-' . self::OVERDUE_GRACE_MINUTES . ' minutes',
        );

        return $nextRunAt < $deadline;
    }
}
