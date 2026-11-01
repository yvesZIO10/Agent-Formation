<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Access\Domain\ValueObjects\AccessPolicyMode;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Config\ProductionAccessPolicyGuard;

/** Sharing ignored (shadow) in production is reported once a day. */
final class ProductionAccessPolicyGuardTest extends TestCase
{
    private string $directory;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/access-guard-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->directory . '/php-error.log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testShadowInProductionIsReported(): void
    {
        $warning = (new ProductionAccessPolicyGuard())->warning(' PROD ', AccessPolicyMode::SHADOW);

        self::assertNotNull($warning);
        self::assertStringContainsString('every folder', $warning);
    }

    public function testEnforceOrAnotherEnvironmentStaysSilent(): void
    {
        $guard = new ProductionAccessPolicyGuard();

        self::assertNull($guard->warning('prod', AccessPolicyMode::ENFORCE));
        self::assertNull($guard->warning('dev', AccessPolicyMode::SHADOW));
        self::assertNull($guard->warning('test', AccessPolicyMode::SHADOW));
    }

    public function testTheWarningIsWrittenOnceADay(): void
    {
        $guard = new ProductionAccessPolicyGuard();
        $today = new DateTimeImmutable('2026-10-21T08:00:00+00:00');

        $guard->trace('shadow in production', $this->directory, $today);
        $guard->trace('shadow in production', $this->directory, $today);

        $marker = $this->directory . '/production-access-shadow-2026-10-21.log';
        self::assertFileExists($marker);
        self::assertStringContainsString('security.WARNING: shadow in production', (string) file_get_contents($marker));
        self::assertSame(1, substr_count((string) file_get_contents($this->directory . '/php-error.log'), 'security.WARNING'));
    }
}
