<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use ClientPresentation\Application\Services\ClientPresentationAssetFormatter;
use ClientPresentation\Application\Services\ClientPresentationAssetProvider;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Presentation\AccessControls\WorkFolderAccessControl;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\EditorAssetAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * What a document can show as a media block, in the Presenter's asset shape:
 * the items of the document's work folder, or — with `items=id,id` — items of
 * the Library picked in the page's Library picker: only those the person may
 * read, from the document's workspace (EditorAssetAccess).
 */
#[Route(path: '/[uuid:id]/assets', method: RequestMethod::GET)]
class ListEditorDocumentAssetsRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private const MAX_ITEMS = 24;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private ClientPresentationAssetProvider $provider,
        private LibraryItemRepositoryInterface $libraryItems,
        private WorkFolderRepositoryInterface $folders,
        private EditorAssetAccess $assets,
        private \AgentWork\Infrastructure\Persistence\MissionStore $works,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $ids = array_filter(explode(',', (string) ($request->getQueryParams()['items'] ?? '')));
        if ($ids !== []) {
            return new JsonResponse(['object' => 'list', 'data' => $this->libraryAssets(array_slice($ids, 0, self::MAX_ITEMS), $user, $document)]);
        }

        $folder = $this->folderOf($document);
        if ($folder !== null && !$this->canReadFolder($user, $folder)) {
            $folder = null;
        }

        return new JsonResponse([
            'object' => 'list',
            'folder' => $folder ? ['id' => (string) $folder->getId(), 'name' => $folder->getName()] : null,
            'data' => $folder ? $this->provider->assetsForFolder($folder, $user) : [],
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function libraryAssets(array $ids, UserEntity $user, DocumentEntity $document): array
    {
        $formatter = new ClientPresentationAssetFormatter();
        $assets = [];
        // A film edited from the other media asked for (by the page, an Agent or the montage editor) would
        // repeat them: « Edit the film » leaves it out by default, however it reached the page. A film edited
        // from elsewhere and used here as a shot stays one (02/10).
        $asked = array_flip(array_map('trim', $ids));
        $films = [];
        foreach ($this->works->all('timeline', (string) $document->getWorkspace()->getId()) as $edit) {
            try { $shots = \Ai\Application\Editing\Timeline::takes(\Ai\Application\Editing\Timeline::normalize($edit['payload']['timeline'] ?? null)); }
            catch (Throwable) { continue; }
            if (array_intersect_key(array_flip($shots), $asked) !== []) { $films[(string) ($edit['payload']['take_id'] ?? '')] = true; }
        }

        foreach ($ids as $id) {
            // The account's rights on the item, then the document's workspace.
            if (!$this->assets->canRead(trim($id), $user, $document)) {
                continue;
            }

            $item = $this->libraryItems->ofId(new Id(trim($id)));

            $assets[] = $formatter->libraryItemAsset($this->baseAsset($item), $item) + ['edited_film' => isset($films[(string) $item->getId()])];
        }

        return $assets;
    }

    private function baseAsset(AbstractLibraryItemEntity $item): array
    {
        return [
            'id' => 'library:' . (string) $item->getId(),
            'type' => 'asset',
            'title' => (string) ($item->getTitle()->value ?? ''),
            'description' => '',
            'thumbnail_url' => null,
            'preview_url' => null,
            'source' => 'library_item',
            'presentation_mode' => 'attachment',
            'metadata' => ['library_item_id' => (string) $item->getId()],
        ];
    }

    /** The same rule as the folder's own page (AuthorizesWorkFolderAccess). */
    private function canReadFolder(UserEntity $user, WorkFolderEntity $folder): bool
    {
        $access = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        return $access->isGranted(Permission::WORK_FOLDER_READ, $user, $folder);
    }

    /** The folder the document lives in: its column, or the folder it was written from. */
    private function folderOf(DocumentEntity $document): ?WorkFolderEntity
    {
        if ($document->getWorkFolder() !== null) {
            return $document->getWorkFolder();
        }

        $id = $document->getMeta('work_folder_id');
        if (!is_string($id) || $id === '') {
            return null;
        }

        try {
            $folder = $this->folders->ofId(new Id($id));
        } catch (Throwable) {
            return null;
        }

        return $folder->getWorkspace()->getId()->equals($document->getWorkspace()->getId()) ? $folder : null;
    }
}
