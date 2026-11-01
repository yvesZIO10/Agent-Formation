<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\ProductionDatabaseGuard;

/**
 * US-056: production runs on MySQL; SQLite needs a dated, approved and
 * traced exception.
 */
final class ProductionDatabaseGuardTest extends TestCase
{
    private const EXCEPTION = 'reference=DEC-2026-014; approver=Jane Doe (CTO); expires=2026-12-31';
    private const TRACE = 'SQLite is used in production under exception DEC-2026-014.';

    private string $directory;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/guard-' . bin2hex(random_bytes(6));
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

    public function testMysqlIsAcceptedInProduction(): void
    {
        self::assertNull($this->guard('prod', 'mysql'));
        self::assertNull($this->guard(' PROD ', ' MySQL '));
    }

    /** @dataProvider nonProductionProvider */
    public function testOtherEnvironmentsMayUseSqlite(string $environment): void
    {
        self::assertNull($this->guard($environment, 'sqlite'));
        self::assertNull($this->guard($environment, ''));
    }

    /** @dataProvider refusedDriverProvider */
    public function testProductionRefusesAnythingButMysql(string $driver): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_DRIVER must be "mysql"');

        $this->guard('prod', $driver);
    }

    public function testAnExceptionDoesNotAllowAnUnknownDriver(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_DRIVER must be "mysql"');

        $this->guard('prod', 'pgsql', self::EXCEPTION);
    }

    public function testValidExceptionAllowsSqliteAndIsReported(): void
    {
        $message = $this->guard('prod', 'sqlite', self::EXCEPTION);

        self::assertIsString($message);
        self::assertStringContainsString('DEC-2026-014', $message);
        self::assertStringContainsString('Jane Doe (CTO)', $message);
        self::assertStringContainsString('2026-12-31', $message);
    }

    public function testExceptionIsValidUntilItsLastDayIncluded(): void
    {
        self::assertIsString($this->guard('prod', 'sqlite', self::EXCEPTION, '2026-12-31'));
    }

    public function testExpiredExceptionStopsStartup(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expired on 2026-12-31');

        $this->guard('prod', 'sqlite', self::EXCEPTION, '2027-01-01');
    }

    /** @dataProvider malformedExceptionProvider */
    public function testMalformedExceptionStopsStartup(string $exception): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PRODUCTION_SQLITE_EXCEPTION is invalid');

        $this->guard('prod', 'sqlite', $exception);
    }

    public function testExceptionIsTracedOnceADay(): void
    {
        $guard = new ProductionDatabaseGuard();
        $today = new DateTimeImmutable('2026-10-01T08:00:00+00:00');

        $guard->trace(self::TRACE, $this->directory, $today);
        $guard->trace(self::TRACE, $this->directory, $today);

        $marker = $this->directory . '/production-sqlite-exception-2026-10-01.log';
        self::assertFileExists($marker);
        self::assertSame(1, substr_count((string) file_get_contents($marker), 'DEC-2026-014'));
        self::assertSame(
            1,
            substr_count((string) file_get_contents($this->directory . '/php-error.log'), 'DEC-2026-014'),
        );

        $guard->trace(self::TRACE, $this->directory, $today->modify('+1 day'));
        self::assertFileExists($this->directory . '/production-sqlite-exception-2026-10-02.log');
    }

    /** @return array<string, array{string}> */
    public static function nonProductionProvider(): array
    {
        return [
            'install' => ['install'],
            'dev' => ['dev'],
            'test' => ['test'],
            'demo' => ['demo'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function refusedDriverProvider(): array
    {
        return [
            'sqlite' => ['sqlite'],
            'sqlite, other case' => [' SQLite '],
            'empty' => [''],
            'unknown' => ['pgsql'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function malformedExceptionProvider(): array
    {
        return [
            'free text' => ['approved by the CTO'],
            'no approver' => ['reference=DEC-2026-014; expires=2026-12-31'],
            'no reference' => ['approver=Jane Doe; expires=2026-12-31'],
            'no expiry' => ['reference=DEC-2026-014; approver=Jane Doe'],
            'empty approver' => ['reference=DEC-2026-014; approver=; expires=2026-12-31'],
            'impossible date' => ['reference=DEC-2026-014; approver=Jane Doe; expires=2026-02-30'],
            'other date format' => ['reference=DEC-2026-014; approver=Jane Doe; expires=31/12/2026'],
        ];
    }

    private function guard(
        string $environment,
        string $driver,
        string $exception = '',
        string $today = '2026-10-01',
    ): ?string {
        return (new ProductionDatabaseGuard())->assertSafe(
            $environment,
            $driver,
            $exception,
            new DateTimeImmutable($today . 'T12:00:00+00:00'),
        );
    }
}
