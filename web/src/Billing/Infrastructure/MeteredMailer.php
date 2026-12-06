<?php

declare(strict_types=1);

namespace Billing\Infrastructure;

use Billing\Application\Services\CreditMeter;
use Closure;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Crédit unifié: every e-mail sent for a company (a reminder, an invitation, an announcement…) is paid by it, one per
 * recipient, at the line « E-mails envoyés ». The platform's own (a new password, before any company) costs nobody:
 * the meter finds no company then.
 */
final class MeteredMailer implements MailerInterface
{
    /** @param Closure():CreditMeter $meter read when the first e-mail leaves: the mailer is made before the services */
    public function __construct(private MailerInterface $mailer, private Closure $meter)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->mailer->send($message, $envelope);
        $recipients = $envelope !== null
            ? count($envelope->getRecipients())
            : ($message instanceof Email ? count($message->getTo()) + count($message->getCc()) + count($message->getBcc()) : 1);
        ($this->meter)()->charge('email', ['email:message' => max(1, $recipients)]);
    }
}
