<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Agent\Domain\Entities\AgentRunEntity;
use JsonSerializable;

class AgentRunResource implements JsonSerializable
{
    public function __construct(
        private AgentRunEntity $run,
        /** @var list<string>|null What the guard of the agent refuses, for the agent only. */
        private ?array $forbiddenActions = null,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->run->getId(),
            'kind' => $this->run->getKind(),
            'status' => $this->run->getStatus(),
            'duration_seconds' => $this->run->getDurationSeconds(),
            'request' => (new TrainingRequestResource($this->run->getTrainingRequest()))->jsonSerialize()
                + ($this->forbiddenActions === null ? [] : ['forbidden_actions' => $this->forbiddenActions]),
        ];
    }
}
