<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Application\Services\EditorBlockAuthors;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Presentation\Security\AccessSerializationContext;
use Presentation\Services\EditorAssetAccess;

class EditorDocumentResource implements JsonSerializable
{
    use Traits\SerializesResourceAccess;
    use Traits\TwigResource;

    public function __construct(
        private DocumentEntity $document,
        private ?EditorDocumentFormatter $formatter = null,
        private array $extra = []
    ) {
        $this->formatter ??= new EditorDocumentFormatter();
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $document = $this->document;
        $content = $document->getContent()->value ?? '';
        $editorValue = $this->formatter->ensureEditorValue(
            $document->getEditorValue(),
            $content
        );
        // The Library media this reader may not see keep their place, nothing else.
        $viewer = AccessSerializationContext::viewer();
        if ($viewer !== null) {
            $assets = \Application::make(EditorAssetAccess::class);
            [$editorValue, $hidden] = $assets->forViewer($editorValue, $viewer, $document);
            if ($hidden) {
                $content = $this->formatter->editorValueToMarkdown($editorValue);
            }
        }
        $base = [
            'object' => 'editor_document',
            'id' => $document->getId(),
            'model' => $document->getModel(),
            'visibility' => $document->getVisibility(),
            'cost' => $document->getCost(),
            'created_at' => new DateTimeResource($document->getCreatedAt()),
            'updated_at' => new DateTimeResource($document->getUpdatedAt()),
            'params' => $document->getRequestParams(),
            'title' => $document->getTitle(),
            'content' => $content,
            'preset' => $document->getPreset()
                ? new PresetResource($document->getPreset())
                : null,
            'user' => new UserResource($document->getUser()),
            'editor' => [
                'value' => $editorValue,
                'version' => $document->getEditorVersion(),
                // Who last wrote each block, keyed by block id.
                'authors' => (object) (is_array($document->getMeta(EditorBlockAuthors::META_KEY))
                    ? $document->getMeta(EditorBlockAuthors::META_KEY)
                    : []),
                'updated_at' => $document->getEditorUpdatedAt()
                    ? new DateTimeResource($document->getEditorUpdatedAt())
                    : null,
            ],
            'review' => [
                'state' => $document->getEditorReviewState(),
                'version' => $document->getEditorReviewVersion(),
                'updated_at' => $document->getEditorReviewUpdatedAt()
                    ? new DateTimeResource($document->getEditorReviewUpdatedAt())
                    : null,
            ],
            ...$this->resourceAccessEnvelope($document),
        ];

        $workFolderMeta = $this->workFolderMeta($document);
        if ($workFolderMeta !== null) {
            $base['work_folder'] = $workFolderMeta;
        }

        return array_replace($base, $this->extra);
    }

    /**
     * @return null|array<string,string>
     */
    private function workFolderMeta(DocumentEntity $document): ?array
    {
        $folderId = $document->getMeta('work_folder_id');
        if (!is_string($folderId) || trim($folderId) === '') {
            return null;
        }

        $folderId = trim($folderId);
        $meta = [
            'id' => $folderId,
            'href' => '/app/work-folders/' . $folderId,
        ];

        $this->addMetaString($meta, 'name', $document->getMeta('work_folder_name'));
        $this->addMetaString($meta, 'task_id', $document->getMeta('work_folder_task_id'));
        $this->addMetaString($meta, 'source_task_id', $document->getMeta('work_folder_source_task_id'));
        $this->addMetaString($meta, 'parent_id', $document->getMeta('work_folder_parent_id'));
        $this->addMetaString($meta, 'parent_name', $document->getMeta('work_folder_parent_name'));

        if (isset($meta['parent_id'])) {
            $meta['parent_href'] = '/app/work-folders/' . $meta['parent_id'];
        }

        return $meta;
    }

    /**
     * @param array<string,string> $meta
     */
    private function addMetaString(array &$meta, string $key, mixed $value): void
    {
        if (!is_string($value) || trim($value) === '') {
            return;
        }

        $meta[$key] = trim($value);
    }
}
