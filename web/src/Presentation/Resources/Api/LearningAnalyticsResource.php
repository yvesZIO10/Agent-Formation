<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;

class LearningAnalyticsResource implements JsonSerializable
{
    use Traits\TwigResource;

    /**
     * @param array<string,mixed> $analytics
     */
    public function __construct(
        private array $analytics
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return ['object' => 'progression_learning_analytics'] + $this->analytics;
    }
}
