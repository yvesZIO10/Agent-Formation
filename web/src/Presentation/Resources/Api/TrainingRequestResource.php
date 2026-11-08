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
            'software' => $this->request->getSoftware(),
            'url' => $this->request->getUrl(),
            'status' => $this->request->getStatus(),
            'failure_reason' => $this->request->getFailureReason(),
            'scenario' => $this->request->getScenario(),
            'scenario_version' => $this->request->getCurrentScenario()?->getNumber(),
            'is_rehearsed' => $this->request->isRehearsed(),
            'created_at' => new DateTimeResource($this->request->getCreatedAt()),
        ];
    }
}
