<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\SendAlerts;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Alerts\AlertHandler;
use Shared\Infrastructure\Alerts\Alerts;
use Shared\Infrastructure\Email\EmailService;

/** The serious errors, in one e-mail every 15 minutes at most (mise en service pilote, PR 4). */
final class AlertsTest extends TestCase
{
    private string $dir;
    private Alerts $alerts;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/alerts-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->alerts = new Alerts($this->dir . '/');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testOnlyTheErrorsWaitWithTheirExceptionButNeverTheContext(): void
    {
        $logger = new Logger('app', [new AlertHandler($this->alerts)]);
        $logger->warning('A warning');
        $logger->error('Payment failed', ['exception' => new RuntimeException('timeout'), 'email' => 'awa@example.test']);

        $taken = $this->alerts->take();

        self::assertSame(['Payment failed (RuntimeException : timeout)'], array_column($taken, 'text'));
        self::assertStringNotContainsString('awa@example.test', json_encode($taken) ?: '');
    }

    public function testOneTryEveryFifteenMinutesAtMost(): void
    {
        $now = time();
        $this->alerts->add('first');
        self::assertCount(1, $this->alerts->take($now));

        $this->alerts->add('second');
        self::assertSame([], $this->alerts->take($now + 60), 'it waits');
        self::assertSame(['second'], array_column($this->alerts->take($now + Alerts::EVERY_SECONDS), 'text'));
        self::assertSame([], $this->alerts->take($now + 2 * Alerts::EVERY_SECONDS), 'nothing left');
    }

    public function testTheSameErrorIsCountedOnceAndTheListHasAnEnd(): void
    {
        $alerts = [['at' => 0, 'text' => 'Database gone'], ['at' => 60, 'text' => 'Database gone'], ['at' => 30, 'text' => 'Mail refused']];
        foreach (range(1, 25) as $n) {
            $alerts[] = ['at' => 0, 'text' => "error {$n}"];
        }

        $text = SendAlerts::text($alerts);

        self::assertStringContainsString('- 2 × Database gone (dernière : 01/01 00:01 UTC)', $text);
        self::assertSame(1, substr_count($text, 'Database gone'));
        self::assertStringContainsString('- et 7 autres', $text);
    }

    public function testAnEmailThatFailsGivesTheAlertsBack(): void
    {
        $previous = $_ENV['ADMIN_EMAIL'] ?? null;
        $_ENV['ADMIN_EMAIL'] = 'operateur@example.test';
        $email = $this->createMock(EmailService::class);
        $email->method('sendTextOrFail')->willThrowException(new RuntimeException('SMTP down'));
        $this->alerts->add('Database gone');
        try {
            (new SendAlerts($this->alerts, $email))(new CronEvent());
            self::fail('the failure is told to the scheduled tasks');
        } catch (RuntimeException) {
            self::assertSame(['Database gone'], array_column($this->alerts->take(time() + Alerts::EVERY_SECONDS), 'text'));
        } finally {
            $_ENV['ADMIN_EMAIL'] = $previous;
        }
    }

    public function testTheEmailGoesToTheOperator(): void
    {
        $previous = $_ENV['ADMIN_EMAIL'] ?? null;
        $_ENV['ADMIN_EMAIL'] = 'operateur@example.test';
        $email = $this->createMock(EmailService::class);
        $email->expects(self::once())->method('sendTextOrFail')
            ->with(['operateur@example.test'], self::stringContains('1 erreur grave'), self::stringContains('1 × Database gone'));
        $this->alerts->add('Database gone');
        try {
            (new SendAlerts($this->alerts, $email))(new CronEvent());
            (new SendAlerts($this->alerts, $email))(new CronEvent());
        } finally {
            $_ENV['ADMIN_EMAIL'] = $previous;
        }
    }
}
