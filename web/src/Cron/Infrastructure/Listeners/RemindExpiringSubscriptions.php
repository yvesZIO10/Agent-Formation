<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailDeliveryException;
use Shared\Infrastructure\Email\EmailService;

/**
 * The reminder to pay by hand: mobile money periods, and cards that failed.
 * Once per period. A message that does not leave is tried again next run.
 */
class RemindExpiringSubscriptions
{
    /** ponytail: fixed, make it an option if the founder wants to tune it. */
    public const LEAD = '+7 days';

    public function __construct(
        private SubscriptionRepositoryInterface $subscriptions,
        private EmailService $emails,
        private CanonicalPublicUrl $publicUrls,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        foreach ($this->subscriptions->endingWithoutRenewal(new DateTimeImmutable(self::LEAD)) as $subscription) {
            if ($subscription->isExpiryReminderSent()) {
                continue;
            }

            $workspace = $subscription->getWorkspace();

            try {
                $this->emails->sendTemplateOrFail(
                    (string) $workspace->getOwner()->getEmail()?->value,
                    '@emails/subscription-expiring.twig',
                    [
                        'workspace_name' => $workspace->getName()->value,
                        'paid_until' => $subscription->getPaidUntil()->format('d/m/Y'),
                        'renew_url' => $this->publicUrls->forPath('/app/billing/plans'),
                    ],
                );
            } catch (EmailDeliveryException) {
                continue;
            }

            $subscription->markExpiryReminderSent();
        }
    }
}
