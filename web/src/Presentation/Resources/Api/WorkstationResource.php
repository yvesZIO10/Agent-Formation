<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Agent\Domain\Entities\WorkstationEntity;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;

class WorkstationResource implements JsonSerializable
{
    /** @param array<string,mixed>|null $supervision */
    public function __construct(
        private WorkstationEntity $workstation,
        private ?array $supervision = null,
    ) {
    }

    public function jsonSerialize(): array
    {
        $owner = $this->workstation->getUser();

        return [
            'id' => $this->workstation->getId(),
            'name' => $this->workstation->getName(),
            // Who paired it: null before the PCs had an owner (they must be paired again).
            'owner' => $owner === null ? null : [
                'id' => $owner->getId(),
                'name' => trim($owner->getFirstName()->value . ' ' . $owner->getLastName()->value),
            ],
            'status' => $this->workstation->getStatus(),
            'live_status' => $this->supervision['live_status'] ?? $this->workstation->liveStatus(),
            'agent_version' => $this->workstation->getAgentVersion(),
            'os_version' => $this->workstation->getOsVersion(),
            'runtime_state' => $this->workstation->getRuntimeState(),
            'disk_free_mb' => $this->workstation->getDiskFreeMb(),
            'last_error' => $this->workstation->getLastError(),
            'outdated' => $this->supervision['outdated'] ?? false,
            'queued_requests' => $this->supervision['queued_requests'] ?? 0,
            'runs_7d' => $this->supervision['runs_7d'] ?? 0,
            'failed_7d' => $this->supervision['failed_7d'] ?? 0,
            'success_rate_7d' => $this->supervision['success_rate_7d'] ?? null,
            'recent_runs' => $this->supervision['recent_runs'] ?? [],
            'last_seen_at' => new DateTimeResource($this->workstation->getLastSeenAt()),
            'last_heartbeat_at' => new DateTimeResource($this->workstation->getLastHeartbeatAt()),
            'revoked_at' => new DateTimeResource($this->workstation->getRevokedAt()),
            'created_at' => new DateTimeResource($this->workstation->getCreatedAt()),
        ];
    }
}
