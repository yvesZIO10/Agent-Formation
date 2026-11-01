<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Email;

use RuntimeException;
use Throwable;

/**
 * An e-mail could not be handed to the mail transport, after the retries
 * (C2-37). The caller decides what the failure means for its operation;
 * the service has already logged the alert.
 */
class EmailDeliveryException extends RuntimeException
{
    public function __construct(
        public readonly ?string $template,
        public readonly int $attempts,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'The e-mail%s could not be delivered after %d attempt%s.',
                $template !== null ? ' "' . $template . '"' : '',
                $attempts,
                $attempts > 1 ? 's' : ''
            ),
            0,
            $previous
        );
    }
}
