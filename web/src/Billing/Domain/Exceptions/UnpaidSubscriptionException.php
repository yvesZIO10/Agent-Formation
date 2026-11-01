<?php

declare(strict_types=1);

namespace Billing\Domain\Exceptions;

use Billing\Domain\Entities\SubscriptionEntity;
use Exception;
use Throwable;

/** The provider reported a failed payment: the subscription earns no credits until it is paid (C2-30). */
class UnpaidSubscriptionException extends Exception
{
    public function __construct(
        public readonly SubscriptionEntity $subscription,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'Subscription with id <%s> is unpaid: its credits are not renewed.',
                $subscription->getId()->getValue()
            ),
            $code,
            $previous
        );
    }
}
