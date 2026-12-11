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

    /** @dataProvider mailers */
    public function testProductionRefusesAMailerThatReachesNobody(?string $transport, ?string $host, bool $real): void
    {
        if (!$real) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('no real SMTP server');
        }

        ProductionConfigurationGuard::assertMailerIsReal('prod', $transport, $host);

        self::addToAssertionCount(1);
    }

    /** @return iterable<string,array{?string,?string,bool}> */
    public static function mailers(): iterable
    {
        yield 'the catcher of the local stack' => ['smtp', 'mailpit', false];
        yield 'the catcher, in capitals' => ['smtp', ' Mailpit ', false];
        yield 'the machine itself' => ['smtp', 'localhost', false];
        yield 'no host' => ['smtp', '', false];
        yield 'no transport: mails vanish' => [null, 'smtp.agent-formation.test', false];
        yield 'a real server' => ['smtp', 'smtp.agent-formation.test', true];
    }

    public function testOutsideProductionTheMailerIsFree(): void
    {
        ProductionConfigurationGuard::assertMailerIsReal('local', 'smtp', 'mailpit');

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

    public function testProductionRejectsASideServiceSecretReusingTheSessionKey(): void
    {
        $jwt = str_repeat('j', 64);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DEMO_BROWSER_SECRET');

        ProductionConfigurationGuard::assertSideServiceSecrets('prod', $jwt, ['DEMO_BROWSER_SECRET' => $jwt]);
    }

    public function testProductionRejectsAMissingSideServiceSecret(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('WEBINAR_RELAY_SECRET');

        ProductionConfigurationGuard::assertSideServiceSecrets('prod', str_repeat('j', 64), [
            'DEMO_BROWSER_SECRET' => str_repeat('d', 64),
            'WEBINAR_RELAY_SECRET' => '',
        ]);
    }

    public function testSideServiceSecretsOfTheirOwnPass(): void
    {
        ProductionConfigurationGuard::assertSideServiceSecrets('prod', str_repeat('j', 64), [
            'DEMO_BROWSER_SECRET' => str_repeat('d', 64),
            'WEBINAR_RELAY_SECRET' => str_repeat('w', 64),
        ]);
        ProductionConfigurationGuard::assertSideServiceSecrets('dev', 'x', ['DEMO_BROWSER_SECRET' => '']);

        $this->addToAssertionCount(1);
    }
}
