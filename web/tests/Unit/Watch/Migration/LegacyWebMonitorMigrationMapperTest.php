<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Migration;

use PHPUnit\Framework\TestCase;
use Watch\Application\Migration\LegacyWebMonitorMigrationMapper;

final class LegacyWebMonitorMigrationMapperTest extends TestCase
{
    public function testActiveMonitorKeepsSchedulingAndMetadata(): void
    {
        $mapped = (new LegacyWebMonitorMigrationMapper())->map([
            'url' => 'https://example.com/news', 'title' => 'Actualites concurrent', 'status' => 'active',
            'frequency_minutes' => 60, 'next_check_at' => '2026-07-23 09:00:00',
            'last_checked_at' => '2026-07-22 09:00:00', 'created_at' => '2026-01-01 08:00:00',
            'updated_at' => '2026-07-22 09:00:00', 'metadata' => '{"last_credits_used":2}',
        ], '018f0000-0000-7000-8000-000000000001');

        self::assertSame('active', $mapped['status']);
        self::assertSame('healthy', $mapped['health']);
        self::assertSame('2026-07-23 09:00:00', $mapped['next_run_at']);
        self::assertSame(0, $mapped['consecutive_failures']);
        self::assertSame(2, $mapped['config']['legacy_metadata']['last_credits_used']);
    }

    public function testFailedMonitorBecomesActiveAndTechnicallyInError(): void
    {
        $mapped = (new LegacyWebMonitorMigrationMapper())->map([
            'url' => 'https://status.example.com', 'status' => 'failed', 'frequency_minutes' => 5,
            'next_check_at' => '2026-07-23 10:00:00', 'created_at' => '2026-07-20 08:00:00',
            'updated_at' => '2026-07-22 10:00:00', 'metadata' => ['last_error' => 'Provider timeout'],
        ], '018f0000-0000-7000-8000-000000000002');

        self::assertSame('active', $mapped['status']);
        self::assertSame('error', $mapped['health']);
        self::assertSame('legacy_failed', $mapped['last_error_code']);
        self::assertSame('Provider timeout', $mapped['last_error_message']);
        self::assertSame(3, $mapped['consecutive_failures']);
        self::assertNotNull($mapped['next_run_at']);
    }

    public function testPausedMonitorDoesNotRemainScheduled(): void
    {
        $mapped = (new LegacyWebMonitorMigrationMapper())->map([
            'url' => 'https://example.net', 'status' => 'paused', 'frequency_minutes' => 1440,
            'next_check_at' => '2026-07-23 10:00:00', 'created_at' => '2026-07-20 08:00:00',
            'updated_at' => '2026-07-22 10:00:00',
        ], '018f0000-0000-7000-8000-000000000003');

        self::assertSame('paused', $mapped['status']);
        self::assertSame('healthy', $mapped['health']);
        self::assertNull($mapped['next_run_at']);
    }
}
