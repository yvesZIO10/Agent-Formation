<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use JsonSerializable;
use Presentation\Resources\DateTimeResource;

class TrainingRequestResource implements JsonSerializable
{
    public function __construct(
        private TrainingRequestEntity $request,
        /** For the people of the company only: a workstation is never told about the video. */
        private ?MediaAssetEntity $video = null,
        /** A short link to the poster of its video, for the cards of the recent creations. */
        private ?string $posterUrl = null,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->request->getId(),
            'title' => $this->request->getTitle(),
            'prompt' => $this->request->getPrompt(),
            'software' => $this->request->getSoftware(),
            'url' => $this->request->getUrl(),
            'application' => $this->request->getApplication(),
            'status' => $this->request->getStatus(),
            'failure_reason' => $this->request->getFailureReason(),
            'pause' => $this->request->getStatus()->isPaused() ? $this->request->getPauseState(false) : null,
            'scenario' => $this->request->getScenario(),
            'scenario_version' => $this->request->getCurrentScenario()?->getNumber(),
            // The sample file: the agent fetches it from /api/agent/requests/{id}/file when a page asks for a file.
            'fichier' => ($sample = $this->request->getSample()) === null ? null : ['nom' => $sample->getName(), 'taille' => $sample->getSize()],
            'is_rehearsed' => $this->request->isRehearsed(),
            'auto_pii_blur' => $this->request->getWorkspace()->isAutoPiiBlur(),
            'created_at' => new DateTimeResource($this->request->getCreatedAt()),
        ] + ($this->video === null ? [] : [
            'video' => ['id' => (string) $this->video->getId(), 'status' => $this->video->getStatus()],
            'poster_url' => $this->posterUrl,
        ]);
    }
}
