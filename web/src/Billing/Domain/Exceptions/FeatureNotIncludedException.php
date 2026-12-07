<?php

declare(strict_types=1);

namespace Billing\Domain\Exceptions;

use Exception;

/**
 * Raised when a workspace attempts to use a capability gated to a higher plan tier.
 */
final class FeatureNotIncludedException extends Exception
{
    public function __construct(
        public readonly string $feature,
        public readonly string $requiredTier,
        ?string $message = null,
    ) {
        parent::__construct(
            $message ?? sprintf(
                'Cette fonctionnalité (%s) nécessite le forfait %s ou supérieur.',
                $feature,
                ucfirst($requiredTier),
            ),
        );
    }
}
