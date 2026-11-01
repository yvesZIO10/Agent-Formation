<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use DateTimeImmutable;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Services\WatchOperationalStateResolver;
use Watch\Domain\Entities\WatchEntity;

final class WatchResource implements JsonSerializable
{
    public function __construct(
        private WatchEntity $watch,
        private ?string $folderName = null,
        private ?DateTimeImmutable $now = null,
        private ?WatchOperationalStateResolver $states = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $operational = ($this->states ?? new WatchOperationalStateResolver())
            ->resolve($this->watch, $this->now);

        return [
            'object' => 'watch',
            'id' => (string) $this->watch->getId(),
            'workspace_id' => (string) $this->watch->getWorkspace()->getId(),
            'folder_id' => (string) $this->watch->getFolder()->getId(),
            'folder_name' => $this->folderName,
            'owner_user_id' => $this->watch->getOwner() ? (string) $this->watch->getOwner()->getId() : null,
            'name' => $this->watch->getName(),
            'mode' => $this->watch->getMode()->value,
            'topic' => $this->watch->getTopic(),
            'objective' => $this->watch->getObjective(),
            'frequency_minutes' => $this->watch->getFrequencyMinutes(),
            'status' => $this->watch->getStatus()->value,
            'health' => $this->watch->getHealth()->value,
            'operational_status' => $operational->status,
            'overdue' => $operational->overdue,
            'min_confidence' => $this->watch->getMinConfidence(),
            'min_novelty' => $this->watch->getMinNovelty(),
            'notify_urgent' => $this->watch->shouldNotifyUrgent(),
            'digest_enabled' => $this->watch->isDigestEnabled(),
            'digest_time' => $this->watch->getDigestTime(),
            'alert_recipients' => $this->watch->getAlertRecipients(),
            'every_change' => $this->watch->reportsEveryChange(),
            'muted_recipients' => $this->watch->getMutedRecipients(),
            'timezone' => $this->watch->getTimezone(),
            'next_run_at' => new DateTimeResource($this->watch->getNextRunAt()),
            'next_digest_at' => new DateTimeResource($this->watch->getNextDigestAt()),
            'last_run_at' => new DateTimeResource($this->watch->getLastRunAt()),
            'last_error' => $this->watch->getLastErrorCode() === null ? null : [
                'code' => $this->watch->getLastErrorCode(),
                'message' => $this->watch->getLastErrorMessage(),
            ],
            'config' => $this->watch->getConfig(),
            'created_at' => new DateTimeResource($this->watch->getCreatedAt()),
            'updated_at' => new DateTimeResource($this->watch->getUpdatedAt()),
        ];
    }
}
