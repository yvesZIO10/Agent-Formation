<?php

declare(strict_types=1);

namespace Learning\Infrastructure\Listeners;

use Learning\Domain\Events\RefundDecidedEvent;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;

/** The answer to a refund asked: granted, and when the money comes back; or refused, and why. */
class SendRefundDecidedEmail
{
    public function __construct(
        private EmailService $emails,
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function __invoke(RefundDecidedEvent $event): void
    {
        $this->emails->sendTemplate($event->email, '@emails/refund-decided.twig', [
            'locale' => $event->language,
            'first_name' => $event->firstName,
            'course' => $event->course,
            'price' => number_format($event->price, 0, ',', "\u{202F}") . "\u{00A0}F\u{00A0}CFA",
            'granted' => $event->granted,
            'reason' => $event->reason,
            'url' => $this->urls->forPath('/formations/mes-achats'),
        ]);
    }
}
