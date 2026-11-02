<?php

declare(strict_types=1);

namespace User\Application\Privacy;

final readonly class PrivacyGovernanceDecision
{
    public function __construct(
        public bool $allowed,
        public bool $legalHold,
        public ?string $policyVersion,
    ) {
    }
}
