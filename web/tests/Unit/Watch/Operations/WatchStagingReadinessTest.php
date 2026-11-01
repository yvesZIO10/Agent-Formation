<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Operations;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/ops/staging/watch-preflight.php';
require_once dirname(__DIR__, 4) . '/ops/staging/watch-healthcheck.php';
require_once dirname(__DIR__, 4) . '/ops/staging/watch-pilot-report.php';

final class WatchStagingReadinessTest extends TestCase
{
    public function testArtifactPreflightValidatesCloudReleaseInputs(): void
    {
        $checks = \watchArtifactPreflight();

        self::assertContains('dependency:flysystem-s3', $checks);
        self::assertContains('temporal:mtls-configured', $checks);
        self::assertContains('status:loopback', $checks);
    }

    /** @dataProvider loopbackAddresses */
    public function testHealthcheckOnlyTargetsLoopback(string $address, string $expected): void
    {
        self::assertSame($expected, \watchHealthcheckUrl($address));
    }

    public function loopbackAddresses(): iterable
    {
        yield ['127.0.0.1:2114', 'http://127.0.0.1:2114/health?plugin=temporal'];
        yield ['localhost:2114', 'http://localhost:2114/health?plugin=temporal'];
        yield ['[::1]:2114', 'http://[::1]:2114/health?plugin=temporal'];
    }

    /** @dataProvider forbiddenHealthAddresses */
    public function testHealthcheckRejectsRemoteOrInvalidAddress(string $address): void
    {
        $this->expectException(\RuntimeException::class);
        \watchHealthcheckUrl($address);
    }

    public function forbiddenHealthAddresses(): iterable
    {
        yield 'all interfaces' => ['0.0.0.0:2114'];
        yield 'remote' => ['temporal.example.test:2114'];
        yield 'userinfo' => ['user@127.0.0.1:2114'];
        yield 'invalid port' => ['127.0.0.1:70000'];
    }

    public function testSystemdUnitFailsClosedBeforeStartingWorker(): void
    {
        $unit = file_get_contents(dirname(__DIR__, 4) . '/ops/systemd/avatawork-watch-worker.service');
        self::assertIsString($unit);
        // The application's .env first; /etc/avatawork is an optional override since 27/09 (t03, lot 5).
        self::assertStringContainsString('EnvironmentFile=/var/www/avatawork/.env', $unit);
        self::assertStringContainsString('EnvironmentFile=-/etc/avatawork/watch-worker.env', $unit);
        self::assertStringContainsString('ExecStartPre=/usr/bin/php ops/staging/watch-preflight.php --runtime', $unit);
        self::assertStringContainsString('config/temporal/rr.staging.yaml', $unit);
        self::assertStringContainsString(
            'ExecStartPost=/usr/bin/php ops/staging/watch-healthcheck.php --timeout=30',
            $unit
        );
        self::assertStringContainsString('NoNewPrivileges=true', $unit);
        self::assertStringContainsString('UMask=0077', $unit);
    }

    public function testEvidenceSmokeRequiresExplicitExecuteFlag(): void
    {
        $script = file_get_contents(dirname(__DIR__, 4) . '/ops/staging/verify-watch-evidence.php');
        self::assertIsString($script);
        self::assertStringContainsString("in_array('--execute', \$argv, true)", $script);
        self::assertStringContainsString('finally', $script);
        self::assertStringContainsString('delete($key)', $script);
    }

    public function testPilotP95UsesNearestRankWithoutAveragingAwaySlowAlerts(): void
    {
        $latencies = range(1, 100);

        self::assertSame(95.0, \watchPercentile95($latencies));
        self::assertSame(5.0, \watchPercentile95([1, 2, 3, 4, 5]));
        self::assertNull(\watchPercentile95([]));
    }
}
