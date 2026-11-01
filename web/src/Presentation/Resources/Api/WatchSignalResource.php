<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Watch\Domain\Entities\WatchSignalEntity;

final class WatchSignalResource implements JsonSerializable
{
    public function __construct(private WatchSignalEntity $signal)
    {
    }
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'object' => 'watch_signal',
            'id' => (string) $this->signal->getId(),
            'watch_id' => (string) $this->signal->getWatch()->getId(),
            'run_id' => (string) $this->signal->getRun()->getId(),
            'claim' => $this->signal->getClaim(),
            'article' => $this->signal->getArticle(),
            'signal_type' => $this->signal->getType()?->value,
            'event_date' => new DateTimeResource($this->signal->getEventDate()),
            'severity' => $this->signal->getSeverity()->value,
            'confidence' => $this->signal->getConfidence(),
            'novelty' => $this->signal->getNovelty(),
            'corroboration_count' => $this->signal->getCorroborationCount(),
            'primary_official' => $this->signal->isPrimaryOfficial(),
            'semantic_key' => $this->signal->getSemanticKey(),
            'evidence_refs' => $this->signal->getEvidenceRefs(),
            'source_domains' => $this->signal->getSourceDomains(),
            'source_urls' => $this->signal->getSourceUrls(),
            'source_quote' => $this->signal->getSourceQuote(),
            'published_at' => new DateTimeResource($this->signal->getPublishedAt()),
            'disposition' => $this->signal->getDisposition()->value,
            'reviewed_at' => new DateTimeResource($this->signal->getReviewedAt()),
            'review_note' => $this->signal->getReviewNote(),
            'created_at' => new DateTimeResource($this->signal->getCreatedAt()),
        ];
    }
}
