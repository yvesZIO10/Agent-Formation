<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Validated, immutable input for one idempotent reservation admission.
 */
final readonly class CreditReservationRequest
{
    public const LEGACY_FINGERPRINT =
        '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        public WorkspaceEntity $workspace,
        public CreditCount $estimate,
        public Model $model,
        public string $operation,
        public string $correlationId,
        public string $expiryPolicy,
        public string $fingerprint,
        public CreditReservationTiming $timing,
        public CreditReservationIdentifier $identifier,
    ) {
    }
}
