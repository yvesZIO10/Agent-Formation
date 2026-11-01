<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\DocumentEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Security\AccessSerializationContext;
use Presentation\Services\EditorAssetAccess;

class DocumentResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private DocumentEntity $document
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $document = $this->document;
        if ($document->hasMeta('agent_privacy_review')) {
            return ['object' => 'document', 'id' => $document->getId(), 'title' => __('Document under review'), 'content' => null, 'file' => null, 'privacy_review_required' => true];
        }

        return [
            'object' => 'document',
            'id' => $document->getId(),
            'model' => $document->getModel(),
            'visibility' => $document->getVisibility(),
            'cost' => $document->getCost(),
            'created_at' => new DateTimeResource($document->getCreatedAt()),
            'updated_at' => new DateTimeResource($document->getUpdatedAt()),
            'params' => $document->getRequestParams(),

            'title' => $document->getTitle(),
            'content' => $this->content($document),
            'file' => $document->getAttachment() ? new FileResource($document->getAttachment(),
                '/api/library/documents/' . $document->getId() . '/files/' . $document->getAttachment()->getId() . '/content') : null,
            'preset' => $document->getPreset()
                ? new PresetResource($document->getPreset())
                : null,
            'editor' => [
                'has_value' => $document->getEditorValue() !== null,
                'version' => $document->getEditorVersion(),
                'updated_at' => $document->getEditorUpdatedAt()
                    ? new DateTimeResource($document->getEditorUpdatedAt())
                    : null,
            ],

            'user' => new UserResource($document->getUser()),
            ...$this->resourceAccessEnvelope($document),
        ];
    }

    /** The Markdown this reader may see: without the Library media they cannot read (EditorAssetAccess). */
    private function content(DocumentEntity $document): mixed
    {
        $viewer = AccessSerializationContext::viewer();
        if ($viewer === null || $document->getEditorValue() === null) {
            return $document->getContent();
        }

        return \Application::make(EditorAssetAccess::class)->contentFor($document, $viewer);
    }
}
