<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use JsonSerializable;

/**
 * Represents the billing cycle for a plans
 */
enum BillingCycle: string implements JsonSerializable
{
    /**
     * Represents a monthly recurring payment.
     *
     * Payments are made every 30 days and usage is reset every 30 days.
     */
    case MONTHLY = 'monthly';

    /**
     * Represents a yearly recurring payment.
     *
     * Payments are made every 365 days and usage is reset every 30 days.
     */
    case YEARLY = 'yearly';

    /**
     * A pack of credits, paid once, as the one-time plans of Avatawork: no subscription, its credits are added to
     * the company's and used once the plan's credits of the 30 days are spent.
     */
    case ONE_TIME = 'one-time';

    public function isRecurring(): bool
    {
        return $this !== self::ONE_TIME;
    }

    /**
     * Returns the string representation of the billing cycle.
     *
     * @return string
     */
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
