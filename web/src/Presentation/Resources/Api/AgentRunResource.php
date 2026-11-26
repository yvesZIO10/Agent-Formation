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
        /** @var array<string,mixed>|null What a retouch run does to the OpenScreen project (23/11), for the agent only. */
        private ?array $retouch = null,
        /** @var array<string,mixed>|null What a replay check or selective chapter recording targets (Lot 8). */
        private ?array $replay = null,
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
                + ($this->forbiddenActions === null ? [] : ['forbidden_actions' => $this->forbiddenActions])
                + ($this->retouch === null ? [] : ['retouch' => $this->retouch])
                + ($this->replay === null ? [] : ['replay' => $this->replay]),
        ];
    }
}
