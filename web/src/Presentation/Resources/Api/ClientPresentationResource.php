<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ClientPresentationResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private ClientPresentationEntity $presentation,
        private array $comments = [],
        private array $recipients = []
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $presentation = $this->presentation;
        $folder = $presentation->getFolder();
        $parent = $folder->getParent();
        if ($parent !== null && !$this->canSerializeResource($parent)) {
            $parent = null;
        }

        return [
            'object' => 'client_presentation',
            'id' => $presentation->getId(),
            'title' => $presentation->getTitle(),
            'content' => $presentation->getContent(),
            'metadata' => $this->publicMetadata($presentation->getMetadata()),
            'status' => $presentation->getStatus(),
            'review_status' => $presentation->getReviewStatus(),
            'share_options' => $this->shareOptions($presentation->getMetadata()),
            'analytics' => $this->analytics($presentation->getMetadata()),
            'history' => $this->history($presentation->getMetadata()),
            'public_url' => $presentation->getPublicToken()
                ? '/p/' . $presentation->getPublicToken()
                : null,
            'published_at' => $presentation->getPublishedAt()
                ? new DateTimeResource($presentation->getPublishedAt())
                : null,
            'expires_at' => $presentation->getExpiresAt()
                ? new DateTimeResource($presentation->getExpiresAt())
                : null,
            'created_at' => new DateTimeResource($presentation->getCreatedAt()),
            'updated_at' => new DateTimeResource($presentation->getUpdatedAt()),
            'workspace_id' => $presentation->getWorkspace()->getId(),
            'user_id' => $presentation->getUser()->getId(),
            'folder' => [
                'id' => (string) $folder->getId(),
                'type' => $folder->getType()->value,
                'name' => $folder->getName(),
                'href' => '/app/work-folders/' . (string) $folder->getId(),
                'parent' => $parent ? [
                    'id' => (string) $parent->getId(),
                    'type' => $parent->getType()->value,
                    'name' => $parent->getName(),
                    'href' => '/app/work-folders/' . (string) $parent->getId(),
                ] : null,
            ],
            'comments' => $this->comments,
            'recipients' => $this->recipients,
            ...$this->resourceAccessEnvelope($presentation),
        ];
    }

    private function publicMetadata(array $metadata): array
    {
        if (is_array($metadata['share'] ?? null)) {
            unset($metadata['share']['password_hash']);
        }

        return $metadata;
    }

    private function shareOptions(array $metadata): array
    {
        $share = is_array($metadata['share'] ?? null) ? $metadata['share'] : [];

        return [
            'password_enabled' => !empty($share['password_hash']),
            'branding_title' => (string) ($share['branding_title'] ?? ''),
            'branding_note' => (string) ($share['branding_note'] ?? ''),
        ];
    }

    private function analytics(array $metadata): array
    {
        $analytics = is_array($metadata['analytics'] ?? null) ? $metadata['analytics'] : [];
        $opened = 0;
        foreach ($this->recipients as $recipient) {
            if (!empty($recipient['opened_at'])) {
                $opened++;
            }
        }

        $openComments = 0;
        foreach ($this->comments as $comment) {
            if (($comment['status'] ?? null) === 'open') {
                $openComments++;
            }
        }

        return [
            'link_opens' => (int) ($analytics['link_opens'] ?? 0),
            'last_opened_at' => $analytics['last_opened_at'] ?? null,
            'section_views' => is_array($analytics['section_views'] ?? null) ? $analytics['section_views'] : [],
            'comments' => count($this->comments),
            'open_comments' => $openComments,
            'recipients_sent' => count($this->recipients),
            'recipients_opened' => $opened,
            'exports' => [
                'html' => (int) ($analytics['exports']['html'] ?? 0),
                'pdf' => (int) ($analytics['exports']['pdf'] ?? 0),
            ],
        ];
    }

    private function history(array $metadata): array
    {
        return [
            'published_versions' => is_array($metadata['published_versions'] ?? null)
                ? array_slice($metadata['published_versions'], 0, 12)
                : [],
        ];
    }
}
