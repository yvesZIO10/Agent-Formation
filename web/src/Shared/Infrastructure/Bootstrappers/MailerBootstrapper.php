<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Billing\Application\Services\CreditMeter;
use Billing\Infrastructure\MeteredMailer;
use Easy\Container\Attributes\Inject;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Config\ProductionConfigurationGuard;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

class MailerBootstrapper implements BootstrapperInterface
{
    /**
     * @param Application $app
     * @param EventDispatcherInterface $dispatcher
     * @param LoggerInterface $logger
     * @param null|string $transport
     * @param array $smtp
     * @return void
     */
    public function __construct(
        private Application $app,
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
        private ContainerInterface $container,
        #[Inject('option.mail.transport')]
        private ?string $transport = null,
        #[Inject('option.smtp')]
        private array $smtp = [],
    ) {
    }

    /** @return void  */
    public function bootstrap(): void
    {
        // The back office first, then the environment (Mailpit in docker-compose.yml).
        $name = $this->transport ?: env('MAIL_TRANSPORT');
        $host = $this->smtp['host'] ?? env('SMTP_HOST', 'localhost');
        ProductionConfigurationGuard::assertMailerIsReal((string) env('ENVIRONMENT', 'prod'), $name, $host);

        switch ($name) {
            case 'smtp':
                $transport = new EsmtpTransport(
                    $host,
                    (int)($this->smtp['port'] ?? env('SMTP_PORT', 0)),
                    dispatcher: $this->dispatcher
                );

                if (isset($this->smtp['username'])) {
                    $transport->setUsername($this->smtp['username']);
                }

                if (isset($this->smtp['password'])) {
                    $transport->setPassword($this->smtp['password']);
                }

                break;

            default:
                $transport = new NullTransport(
                    dispatcher: $this->dispatcher,
                    logger: $this->logger,
                );
                break;
        }

        $mailer = new MeteredMailer(new Mailer($transport, null, $this->dispatcher), fn(): CreditMeter => $this->container->get(CreditMeter::class));
        $this->app
            ->set(MailerInterface::class, $mailer)
            ->set(TransportInterface::class, $transport);
    }
}
