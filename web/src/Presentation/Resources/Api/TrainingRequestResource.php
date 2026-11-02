<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Agent\Domain\Entities\TrainingRequestEntity;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;

class TrainingRequestResource implements JsonSerializable
{
    public function __construct(
        private TrainingRequestEntity $request,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->request->getId(),
            'prompt' => $this->request->getPrompt(),
            'status' => $this->request->getStatus(),
            'scenario' => $this->request->getScenario(),
            'created_at' => new DateTimeResource($this->request->getCreatedAt()),
        ];
    }
}
