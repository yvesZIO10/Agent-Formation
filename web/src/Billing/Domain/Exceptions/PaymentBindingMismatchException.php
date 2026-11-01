<?php

declare(strict_types=1);

namespace Billing\Domain\Exceptions;

use Billing\Domain\Entities\OrderEntity;
use DomainException;

final class PaymentBindingMismatchException extends DomainException
{
    public function __construct(
        public readonly OrderEntity $order,
        string $field,
    ) {
        parent::__construct(sprintf(
            'Payment %s does not match the immutable binding for order <%s>',
            $field,
            $order->getId()->getValue()
        ));
    }
}
