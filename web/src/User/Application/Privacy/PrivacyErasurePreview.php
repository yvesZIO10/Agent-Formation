<?php

declare(strict_types=1);

namespace User\Application\Privacy;

use JsonSerializable;
use Override;

final readonly class PrivacyErasurePreview implements JsonSerializable
{
    /**
     * @param array<string,int> $categories
     * @param list<string> $externalControls
     */
    public function __construct(
        public array $categories,
        public array $externalControls,
        public bool $irreversibleExecutionConfigured,
        public bool $legalHold,
    ) {
    }

    /** @return array<string,mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'categories' => $this->categories,
            'external_controls' => $this->externalControls,
            'irreversible_execution_configured' =>
                $this->irreversibleExecutionConfigured,
            'legal_hold' => $this->legalHold,
        ];
    }
}
