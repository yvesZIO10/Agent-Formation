<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * The Library media of a document, as one person may see them. The rights on
 * the item come first, then the workspace: a media block whose item this
 * person cannot read (private to someone else, from another workspace, in the
 * trash, gone) keeps its place in the page and nothing else — no title, no
 * link. A save by that person cannot change it or put such an item in.
 */
final class EditorAssetAccess
{
    private const BLOCK = 'avataworkAsset';

    /** What a held-back block carries instead of its item (the card says so). */
    public const RESTRICTED = 'restricted';

    /** @var array<string,bool> */
    private array $readable = [];

    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private LibraryItemAccessControl $access,
        private EditorDocumentFormatter $formatter = new EditorDocumentFormatter(),
    ) {
    }

    /**
     * The value as `$viewer` sees it.
     *
     * @return array{0: mixed, 1: bool} the value, and whether anything was held back
     */
    public function forViewer(mixed $value, UserEntity $viewer, DocumentEntity $document): array
    {
        if (!is_array($value) || !is_array($value['blocks'] ?? null)) {
            return [$value, false];
        }

        $hidden = false;
        foreach ($value['blocks'] as $index => $block) {
            if ($this->isHiddenFrom($block, $viewer, $document)) {
                $value['blocks'][$index] = array_filter([
                    'id' => $block['id'] ?? null,
                    'type' => self::BLOCK,
                    'data' => ['asset_id' => self::RESTRICTED],
                ], fn ($field) => $field !== null);
                $hidden = true;
                continue;
            }

            // A link to another page (e19): named as that page is now.
            $title = $this->pageTitle($block);
            if ($title !== null) {
                $value['blocks'][$index]['data']['title'] = $title;
            }
        }

        return [$value, $hidden];
    }

    private function pageTitle(mixed $block): ?string
    {
        $data = is_array($block) && ($block['type'] ?? '') === self::BLOCK && is_array($block['data'] ?? null) ? $block['data'] : [];
        $itemId = trim((string) ($data['library_item_id'] ?? ''));
        if (($data['asset_type'] ?? '') !== 'document' || $itemId === '') {
            return null;
        }

        try {
            $title = trim((string) ($this->items->ofId(new Id($itemId))->getTitle()->value ?? ''));
        } catch (Throwable) {
            return null;
        }

        return $title !== '' ? $title : null;
    }

    /** The Markdown `$viewer` may read: the stored one, or rebuilt without what is held back. */
    public function contentFor(DocumentEntity $document, UserEntity $viewer): string
    {
        $content = $document->getContent()->value ?? '';
        [$value, $hidden] = $this->forViewer($document->getEditorValue(), $viewer, $document);

        return $hidden ? $this->formatter->editorValueToMarkdown($value) : $content;
    }

    /**
     * What a save by `$author` may write: a media they cannot read stays as
     * stored (or goes, if they removed its block); one they cannot read is
     * never put in.
     *
     * @return array{0: array, 1: bool} the value, and whether anything was put back or left out
     */
    public function keepHidden(array $incoming, mixed $stored, UserEntity $author, DocumentEntity $document): array
    {
        $before = [];
        foreach ((is_array($stored) ? $stored['blocks'] ?? [] : []) as $block) {
            if (($block['type'] ?? '') === self::BLOCK && isset($block['id'])) {
                $before[(string) $block['id']] = $block;
            }
        }

        $changed = false;
        $blocks = [];
        foreach ($incoming['blocks'] ?? [] as $block) {
            if (($block['type'] ?? '') !== self::BLOCK) {
                $blocks[] = $block;
                continue;
            }

            $original = isset($block['id']) ? ($before[(string) $block['id']] ?? null) : null;
            if ($original !== null && $this->isHiddenFrom($original, $author, $document)) {
                $changed = $changed || $original !== $block;
                $blocks[] = $original;
                continue;
            }

            if ($this->isHiddenFrom($block, $author, $document)) {
                $changed = true;
                continue;
            }

            $blocks[] = $block;
        }

        $incoming['blocks'] = $blocks;

        return [$incoming, $changed];
    }

    private function isHiddenFrom(mixed $block, UserEntity $user, DocumentEntity $document): bool
    {
        if (!is_array($block) || ($block['type'] ?? '') !== self::BLOCK) {
            return false;
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        if (($data['asset_id'] ?? '') === self::RESTRICTED) {
            return true;
        }

        // A folder's link, a contact or a file: not a Library item, its own rules.
        $itemId = trim((string) ($data['library_item_id'] ?? ''));
        if ($itemId === '') {
            return false;
        }

        $key = $user->getId() . ':' . $document->getWorkspace()->getId() . ':' . $itemId;

        return !($this->readable[$key] ??= $this->canRead($itemId, $user, $document));
    }

    /**
     * A media block's data for a Library item this person may read, as the
     * page builds it from the item (e12): null when it may not be shown.
     *
     * @return null|array<string,mixed>
     */
    public function mediaBlockData(string $itemId, UserEntity $user, DocumentEntity $document): ?array
    {
        if (!$this->canRead($itemId, $user, $document)) {
            return null;
        }

        $item = $this->items->ofId(new Id($itemId));
        $asset = (new \ClientPresentation\Application\Services\ClientPresentationAssetFormatter())->libraryItemAsset([
            'id' => 'library:' . $itemId,
            'type' => 'asset',
            'title' => (string) ($item->getTitle()->value ?? ''),
            'description' => '',
            'thumbnail_url' => null,
            'preview_url' => null,
            'source' => 'library_item',
            'presentation_mode' => 'attachment',
            'metadata' => ['library_item_id' => $itemId],
        ], $item);
        // A picture, a shot or a sound still being made has no file yet: its kind is its class.
        $type = match (true) {
            $item instanceof \Ai\Domain\Entities\ImageEntity => 'image',
            $item instanceof \Ai\Domain\Entities\VideoEntity => 'video',
            $item instanceof \Ai\Domain\Entities\CompositionEntity,
            $item instanceof \Ai\Domain\Entities\SpeechEntity,
            $item instanceof \Ai\Domain\Entities\IsolatedVoiceEntity => 'audio',
            default => (string) ($asset['type'] ?? 'asset'),
        };
        $meta = is_array($asset['metadata'] ?? null) ? $asset['metadata'] : [];

        return array_filter([
            'asset_id' => 'library:' . $itemId,
            'library_item_id' => $itemId,
            'asset_type' => $type,
            'presentation_mode' => in_array($type, ['image', 'video', 'audio'], true) ? 'media' : 'attachment',
            'layout' => $type === 'image' ? 'image-feature' : 'card',
            'title' => (string) ($asset['title'] ?? ''),
            'caption' => (string) ($asset['description'] ?? ''),
            'thumbnail_url' => $asset['thumbnail_url'] ?? null,
            'preview_url' => $asset['preview_url'] ?? null,
            'file_id' => $asset['file_id'] ?? $meta['file_id'] ?? null,
            'cover_file_id' => $asset['cover_file_id'] ?? $meta['cover_file_id'] ?? null,
            'width' => $asset['width'] ?? $meta['width'] ?? null,
            'height' => $asset['height'] ?? $meta['height'] ?? null,
            'source' => 'library_item',
        ], fn ($value) => $value !== null && $value !== '');
    }

    /** Whether this person may see, or put in this document, the Library item. */
    public function canRead(string $itemId, UserEntity $user, DocumentEntity $document): bool
    {
        try {
            $item = $this->items->ofId(new Id($itemId));
        } catch (Throwable) {
            return false;
        }

        return !$item->isTrashed()
            && $item->getWorkspace()->getId()->equals($document->getWorkspace()->getId())
            && $this->access->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item);
    }
}
