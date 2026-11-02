<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\ProductionConfigurationGuard;

final class ProductionConfigurationGuardTest extends TestCase
{
    private const AUDIT_KEYRING = '{"1":"'
        . 'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE='
        . '"}';

    public function testSafeProductionConfigurationIsAccepted(): void
    {
        ProductionConfigurationGuard::assertSafe(
            'prod',
            false,
            true,
            str_repeat('s', 32),
            self::AUDIT_KEYRING,
            1,
        );

        self::addToAssertionCount(1);
    }

    /** @dataProvider unsafeProductionProvider */
    public function testUnsafeProductionConfigurationStopsStartup(
        bool $debug,
        bool $cache,
        string $jwtSecret,
        string $expectedMessage,
    ): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        ProductionConfigurationGuard::assertSafe(
            'prod',
            $debug,
            $cache,
            $jwtSecret,
            self::AUDIT_KEYRING,
            1,
        );
    }

    public function testInstallAndDevelopmentEnvironmentsAreNotBlocked(): void
    {
        ProductionConfigurationGuard::assertSafe('install', true, false, '');
        ProductionConfigurationGuard::assertSafe('dev', true, false, '');

        self::addToAssertionCount(2);
    }

    public static function unsafeProductionProvider(): array
    {
        return [
            'debug enabled' => [true, true, str_repeat('s', 32), 'DEBUG'],
            'cache disabled' => [false, false, str_repeat('s', 32), 'CACHE'],
            'weak jwt secret' => [false, true, 'too-short', 'JWT_TOKEN'],
        ];
    }

    public function testProductionRejectsMissingAuditKeyring(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('security audit keyring');

        ProductionConfigurationGuard::assertSafe(
            'prod',
            false,
            true,
            str_repeat('s', 32),
        );
    }

    public function testProductionRejectsUnknownAuditKeyVersion(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('security audit keyring');

        ProductionConfigurationGuard::assertSafe(
            'prod',
            false,
            true,
            str_repeat('s', 32),
            self::AUDIT_KEYRING,
            2,
        );
    }
}
