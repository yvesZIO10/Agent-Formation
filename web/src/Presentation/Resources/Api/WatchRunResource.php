<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Watch\Domain\Entities\WatchRunEntity;

final class WatchRunResource implements JsonSerializable
{
    public function __construct(private WatchRunEntity $run)
    {
    }
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'object' => 'watch_run',
            'id' => (string) $this->run->getId(),
            'watch_id' => (string) $this->run->getWatch()->getId(),
            'workflow_id' => $this->run->getWorkflowId(),
            'status' => $this->run->getStatus()->value,
            'trigger' => $this->run->getTrigger(),
            'stage' => $this->run->getStage(),
            'summary' => $this->run->getSummary(),
            'follow_ups' => $this->run->getFollowUps(),
            'counts' => [
                'discovered' => $this->run->getDocumentsDiscovered(),
                'collected' => $this->run->getDocumentsCollected(),
                'signals' => $this->run->getSignalsCreated(),
            ],
            'usage' => $this->run->getUsage(),
            'errors' => $this->run->getErrors(),
            'started_at' => new DateTimeResource($this->run->getStartedAt()),
            'completed_at' => new DateTimeResource($this->run->getCompletedAt()),
            'created_at' => new DateTimeResource($this->run->getCreatedAt()),
        ];
    }
}
