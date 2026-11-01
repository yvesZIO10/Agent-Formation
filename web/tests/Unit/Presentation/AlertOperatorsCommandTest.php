<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\AlertOperatorsCommand;
use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\Console\Tester\CommandTester;

final class AlertOperatorsCommandTest extends TestCase
{
    public function testTheAlertGoesToActiveAdministratorsAndExtraAddresses(): void
    {
        $previous = $_ENV['OPS_ALERT_EMAIL'] ?? null;
        $_ENV['OPS_ALERT_EMAIL'] = 'ops@example.test, pas-une-adresse';
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['admin@example.test', 'ops@example.test']);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $mail = $this->createMock(EmailService::class);
        $mail->expects(self::once())->method('sendTextOrFail')->with(
            ['admin@example.test', 'ops@example.test'],
            self::stringContains('Sauvegarde en échec'),
            self::stringContains('Sauvegarde en échec')
        );

        try {
            $tester = new CommandTester(new AlertOperatorsCommand($em, $mail));
            self::assertSame(0, $tester->execute(['subject' => 'Sauvegarde en échec']));
        } finally {
            if ($previous === null) {
                unset($_ENV['OPS_ALERT_EMAIL']);
            } else {
                $_ENV['OPS_ALERT_EMAIL'] = $previous;
            }
        }
    }
}
