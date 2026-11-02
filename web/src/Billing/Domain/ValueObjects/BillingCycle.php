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
     * Returns the string representation of the billing cycle.
     *
     * @return string
     */
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
