<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Email\EmailDeliveryException;
use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

/**
 * C2-37: a transport failure is retried, then reported to the caller and
 * to the operators. Before this correction sendTemplate() swallowed every
 * error: the caller believed the e-mail was sent. sendTemplateOrFail() is
 * the call whose caller depends on the outcome; sendTemplate() stays best
 * effort and only raises the alert (EmailDeliveryAlertTest).
 */
final class EmailServiceDeliveryTest extends TestCase
{
    public function testATransientTransportFailureIsRetriedAndTheMessageLeaves(): void
    {
        $transport = $this->transport(failures: 1);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ($context['event'] ?? null) === 'email_delivery_retry'),
        );
        $logger->expects(self::never())->method('critical');

        $this->service($transport, $logger)->sendTemplateOrFail('client@example.test');

        self::assertSame(2, $transport->attempts);
        self::assertSame(1, $transport->sent);
    }

    public function testAPersistentTransportFailureIsReportedAfterTheLastAttempt(): void
    {
        $transport = $this->transport(failures: 10);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ($context['event'] ?? null) === 'email_delivery_failed'
                && $context['attempts'] === EmailService::DELIVERY_ATTEMPTS
                && !array_key_exists('to', $context)),
        );

        try {
            $this->service($transport, $logger)->sendTemplateOrFail('client@example.test');
            self::fail('The delivery failure was swallowed.');
        } catch (EmailDeliveryException $exception) {
            self::assertSame(EmailService::DELIVERY_ATTEMPTS, $exception->attempts);
            self::assertInstanceOf(TransportException::class, $exception->getPrevious());
        }

        self::assertSame(EmailService::DELIVERY_ATTEMPTS, $transport->attempts);
        self::assertSame(0, $transport->sent);
    }

    public function testAnInvalidAddressIsReportedWithoutRetry(): void
    {
        $transport = $this->transport(failures: 0);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical');

        try {
            $this->service($transport, $logger)->sendTemplateOrFail('not an address');
            self::fail('An invalid address was accepted.');
        } catch (EmailDeliveryException $exception) {
            self::assertSame(1, $exception->attempts);
        }

        self::assertSame(0, $transport->attempts);
    }

    public function testAMissingTemplateIsReportedWithoutRetry(): void
    {
        $transport = $this->transport(failures: 0);

        $this->expectException(EmailDeliveryException::class);

        $this->service($transport, null)->sendTemplateOrFail('client@example.test', '@emails/does-not-exist.twig');
    }

    public function testTheSubjectIsPlainText(): void
    {
        $transport = $this->transport(failures: 0);

        $this->service($transport, null, ['mail.twig' => '{% block subject %}{{ title }}{% endblock %}'])
            ->sendTemplateOrFail('client@example.test', 'mail.twig', ['title' => 'L\'accueil & « vous »']);

        self::assertSame('L\'accueil & « vous »', $transport->last->getSubject());
    }

    public function testWithoutALoggerTheFailureIsStillReportedToTheCaller(): void
    {
        $this->expectException(EmailDeliveryException::class);

        $this->service($this->transport(failures: 10), null)->sendTemplateOrFail('client@example.test');
    }

    /** @param array<string,string> $templates */
    private function service(TransportInterface $transport, ?LoggerInterface $logger, array $templates = []): EmailService
    {
        $options = $this->createMock(OptionResolver::class);
        $options->method('getOptionMap')->willReturn([]);

        return new class (
            $transport,
            new FilesystemLoader([]),
            new Environment(new ArrayLoader($templates)),
            $options,
            sys_get_temp_dir(),
            $logger,
            'noreply@example.test',
            'Portia',
        ) extends EmailService {
            protected function pauseBeforeRetry(int $attempt): void
            {
                // No pause in the tests.
            }
        };
    }

    /** A transport that fails the first deliveries, then accepts them. */
    private function transport(int $failures): TransportInterface
    {
        return new class ($failures) implements TransportInterface {
            public int $attempts = 0;
            public int $sent = 0;
            public ?RawMessage $last = null;

            public function __construct(private int $failures)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->attempts++;
                if ($this->attempts <= $this->failures) {
                    throw new TransportException('Connection refused');
                }
                $this->sent++;
                $this->last = $message;

                return null;
            }

            public function __toString(): string
            {
                return 'test://';
            }
        };
    }
}
