<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

/**
 * Normalized result returned by any VideoVisionDriverInterface (sync completion or async in_progress).
 */
final readonly class VideoVisionResult
{
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_IN_PROGRESS = 'in_progress';

    /**
     * @param array<string,mixed>|null $structured
     * @param array{input_tokens:int,cached_tokens:int,output_tokens:int,cost_usd:?float} $usage
     */
    public function __construct(
        public string $status,
        public ?string $providerResponseId = null,
        public ?string $providerFileId = null,
        public ?array $structured = null,
        public string $markdown = '',
        public array $usage = [
            'input_tokens' => 0,
            'cached_tokens' => 0,
            'output_tokens' => 0,
            'cost_usd' => null,
        ],
        public ?string $progressLabel = null,
    ) {
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }
}
