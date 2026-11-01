<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Watch\Domain\Entities\WatchDocumentEntity;

/**
 * A source as the reader sees it: where it comes from, what it says, when it
 * was published. Never exposes the evidence key or the stored raw content.
 */
final class WatchDocumentResource implements JsonSerializable
{
    public function __construct(private WatchDocumentEntity $document)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $metadata = $this->document->getMetadata();
        $url = $this->document->getUrl();

        return [
            'object' => 'watch_document',
            'id' => (string) $this->document->getId(),
            'watch_id' => (string) $this->document->getWatch()->getId(),
            'run_id' => (string) $this->document->getRun()->getId(),
            'url' => $url,
            'domain' => mb_strtolower((string) parse_url($url, PHP_URL_HOST)),
            'title' => $this->document->getTitle(),
            'excerpt' => $this->document->getExcerpt(),
            'image' => is_string($metadata['image'] ?? null) ? $metadata['image'] : null,
            'site_name' => is_string($metadata['site_name'] ?? null) ? $metadata['site_name'] : null,
            'published_at' => new DateTimeResource($this->document->getPublishedAt()),
            'collected_at' => new DateTimeResource($this->document->getCollectedAt()),
        ];
    }
}
