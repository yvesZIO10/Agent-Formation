<?php

declare(strict_types=1);

namespace User\Application\Privacy;

use JsonSerializable;
use Override;

final readonly class PrivacyErasureReceipt implements JsonSerializable
{
    /**
     * @param array<string,int> $counters
     */
    public function __construct(
        public string $receiptId,
        public string $subjectReference,
        public PrivacyErasureStatus $status,
        public array $counters,
        public ?string $failureCode,
        public ?string $completedAt,
    ) {
    }

    /** @return array<string,mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'receipt_id' => $this->receiptId,
            'subject_reference' => $this->subjectReference,
            'status' => $this->status->value,
            'counters' => $this->counters,
            'failure_code' => $this->failureCode,
            'completed_at' => $this->completedAt,
        ];
    }
}
