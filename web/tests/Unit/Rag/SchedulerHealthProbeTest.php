<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Cron\Application\Services\SchedulerHealthProbe;
use DateTimeImmutable;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use PHPUnit\Framework\TestCase;

final class SchedulerHealthProbeTest extends TestCase
{
    public function testThreeMissedRunsMakeSchedulerStale(): void
    {
        $repo = $this->createMock(OptionRepositoryInterface::class);
        $repo->method('ofKey')->willReturn(new OptionEntity(
            new Key('cron'),
            new Value(json_encode(['last_run' => 1_788_262_000], JSON_THROW_ON_ERROR)),
        ));
        $previous = getenv('CRON_EXPECTED_INTERVAL_SECONDS');
        putenv('CRON_EXPECTED_INTERVAL_SECONDS=60');

        try {
            $probe = new SchedulerHealthProbe($repo);
            $healthy = $probe->status(new DateTimeImmutable('@1788262180'));
            $stale = $probe->status(new DateTimeImmutable('@1788262181'));

            self::assertSame('healthy', $healthy['health']);
            self::assertSame(180, $healthy['age_seconds']);
            self::assertSame('stale', $stale['health']);
            self::assertSame(180, $stale['stale_after_seconds']);
        } finally {
            $previous === false
                ? putenv('CRON_EXPECTED_INTERVAL_SECONDS')
                : putenv('CRON_EXPECTED_INTERVAL_SECONDS=' . $previous);
        }
    }

    public function testMissingHeartbeatFailsClosed(): void
    {
        $repo = $this->createMock(OptionRepositoryInterface::class);
        $repo->method('ofKey')->willThrowException(new \RuntimeException('missing'));

        $status = (new SchedulerHealthProbe($repo))->status();

        self::assertSame('missing', $status['health']);
        self::assertNull($status['last_run_at']);
    }
}
