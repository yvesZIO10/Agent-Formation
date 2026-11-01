<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

/** Audit C2-37 : un échec d'envoi était avalé en silence. */
final class EmailDeliveryAlertTest extends TestCase
{
    public function testABestEffortMessageRaisesACriticalAlertWithoutFailingTheAction(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with(
            'E-mail delivery failed.',
            self::callback(fn (array $context): bool => $context['event'] === 'email_delivery_failed')
        );

        $this->service($logger)->sendTemplate('client@example.test', 'mail.twig');
    }

    public function testAMessageWhoseOutcomeMattersFailsExplicitly(): void
    {
        $this->expectException(RuntimeException::class);

        $this->service($this->createStub(LoggerInterface::class))->sendTemplateOrFail('client@example.test', 'mail.twig');
    }

    private function service(LoggerInterface $logger): EmailService
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willThrowException(new RuntimeException('SMTP down'));
        $options = $this->createStub(OptionResolver::class);
        $options->method('getOptionMap')->willReturn([]);

        return new EmailService(
            $transport,
            new FilesystemLoader(),
            new Environment(new ArrayLoader(['mail.twig' => '{% block subject %}Hello{% endblock %}Body'])),
            $options,
            sys_get_temp_dir(),
            $logger,
            'noreply@example.test',
        );
    }
}
