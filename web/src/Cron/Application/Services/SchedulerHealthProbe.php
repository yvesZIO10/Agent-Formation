<?php

declare(strict_types=1);

namespace Cron\Application\Services;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Throwable;

final readonly class SchedulerHealthProbe
{
    public function __construct(
        private OptionRepositoryInterface $options,
        private ?EntityManagerInterface $em = null,
    )
    {
    }

    /** @return array{health:string,last_run_at:?string,age_seconds:?int,stale_after_seconds:int} */
    public function status(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $interval = max(30, (int) (env('CRON_EXPECTED_INTERVAL_SECONDS') ?: 60));
        $staleAfter = $interval * 3;
        try {
            // Scalar hydration bypasses the identity map: a long-running
            // import must see heartbeats committed by another cron process.
            $stored = $this->em !== null
                ? $this->em->createQuery('SELECT o.value.value FROM ' . OptionEntity::class . ' o WHERE o.key.value = :key')
                    ->setParameter('key', 'cron')->getSingleScalarResult()
                : $this->options->ofKey(new Key('cron'))->getValue()->value;
            $decoded = is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : null;
            $candidate = is_array($decoded) ? ($decoded['last_run'] ?? null) : null;
            $timestamp = is_int($candidate)
                ? $candidate
                : (is_string($candidate) && ctype_digit($candidate) ? (int) $candidate : null);
        } catch (Throwable) {
            $timestamp = null;
        }
        if ($timestamp === null || $timestamp <= 0) {
            return ['health' => 'missing', 'last_run_at' => null, 'age_seconds' => null, 'stale_after_seconds' => $staleAfter];
        }
        $age = max(0, $now->getTimestamp() - $timestamp);

        return [
            'health' => $age <= $staleAfter ? 'healthy' : 'stale',
            'last_run_at' => (new DateTimeImmutable('@' . $timestamp))->format(DATE_ATOM),
            'age_seconds' => $age,
            'stale_after_seconds' => $staleAfter,
        ];
    }
}
