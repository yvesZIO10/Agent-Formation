<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\Response\JsonResponse;
use Presentation\Services\DocumentPresentationBlocks;
use Presentation\Services\EditorAssetAccess;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Present to the client » (e25): the document's blocks, as the client page
 * shows them, in a new presentation of its folder or added to the latest one;
 * read with the author's rights, so a media they cannot see stays out.
 */
#[Route(path: '/[uuid:id]/present', method: RequestMethod::POST)]
final class PresentEditorDocumentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    use FindsWorkFolder;
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private WorkFolderRepositoryInterface $folders,
        private ClientPresentationRepositoryInterface $presentations,
        private EditorAssetAccess $assets,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_READ);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $folderId = $document->getWorkFolder()?->getId() ?? $document->getMeta('work_folder_id');
        if (!$folderId) {
            throw new ValidationException('Put the document in a folder to present it.', 'id');
        }
        $folder = $this->findWorkFolder(
            $request->withAttribute('work_folder_id', (string) $folderId),
            $this->folders,
            'work_folder_id',
            Permission::WORK_FOLDER_EDIT
        );

        $title = trim((string) ($document->getTitle()->value ?? '')) ?: __('Untitled document');
        [$value] = $this->assets->forViewer($document->getEditorValue(), $user, $document);
        $blocks = DocumentPresentationBlocks::from(is_array($value['blocks'] ?? null) ? $value['blocks'] : []);
        // The page's own title opens the presentation once.
        if (($blocks[0]['type'] ?? '') === 'header' && trim(html_entity_decode(strip_tags((string) ($blocks[0]['data']['text'] ?? '')), ENT_QUOTES)) === $title) {
            array_shift($blocks);
        }
        $heading = ['id' => 'doc-' . bin2hex(random_bytes(5)), 'type' => 'header', 'data' => ['text' => htmlspecialchars($title, ENT_QUOTES), 'level' => 1]];

        $presentation = null;
        if ((((array) $request->getParsedBody())['mode'] ?? '') === 'append') {
            foreach ($this->presentations->filterByFolder($folder)->filterByUser($user)->sortByUpdated(SortDirection::DESC)->setMaxResults(new MaxResults(1)) as $candidate) {
                $presentation = $candidate;
            }
        }

        $appended = $presentation instanceof ClientPresentationEntity;
        if ($appended) {
            $content = $presentation->getContent();
            $content['blocks'] = [...(is_array($content['blocks'] ?? null) ? $content['blocks'] : []), [...$heading, 'data' => ['text' => $heading['data']['text'], 'level' => 2]], ...$blocks];
            $content['time'] = (int) floor(microtime(true) * 1000);
            $presentation->setContent($content);
        } else {
            $presentation = new ClientPresentationEntity($workspace, $user, $folder, $title, [
                'time' => (int) floor(microtime(true) * 1000),
                'blocks' => [$heading, ...$blocks],
                'version' => '2.0.0',
            ]);
            $presentation->setMetadata(['template' => 'document', 'source_document_id' => (string) $document->getId()]);
            $this->presentations->add($presentation);
        }
        $this->presentations->flush();

        $id = (string) $presentation->getId();

        return new JsonResponse([
            'id' => $id,
            'url' => '/app/presentations/' . $id,
            'preview_url' => '/app/presentations/' . $id . '?preview=1',
            // « Add to the folder's presentation » makes one when the folder has none: the page says so (r29).
            'appended' => $appended,
        ], StatusCode::CREATED);
    }
}
