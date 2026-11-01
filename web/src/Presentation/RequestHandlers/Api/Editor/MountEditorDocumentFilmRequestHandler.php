<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use AgentWork\Application\PageFilm;
use AgentWork\Domain\MissionException;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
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
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Edit the film » without an Agent (e24): the page's media chosen, in its
 * order, edited here; back come the film as a block of the page and the
 * address of its edit in the montage editor.
 */
#[Route(path: '/[uuid:id]/film', method: RequestMethod::POST)]
final class MountEditorDocumentFilmRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private const MAX_ITEMS = 30;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $libraryItems,
        private EditorAssetAccess $assets,
        private PageFilm $films,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $ids = ((array) $request->getParsedBody())['items'] ?? [];

        $items = [];
        foreach (array_slice(is_array($ids) ? array_values(array_unique(array_filter($ids, 'is_string'))) : [], 0, self::MAX_ITEMS) as $id) {
            // The account's rights on each one, then the document's workspace (lot 1).
            if (!$this->assets->canRead($id, $user, $document)) {
                continue;
            }
            $item = $this->libraryItems->ofId(new Id($id));
            if (($item instanceof VideoEntity || $item instanceof ImageEntity || $item instanceof SpeechEntity || $item instanceof CompositionEntity)
                && $item->getOutputFile() !== null && $item->getState()->isSuccess()) {
                $items[] = $item;
            }
        }

        // A film takes minutes to render: the person's browser waits, as in the montage editor.
        @set_time_limit(900);

        try {
            $film = $this->films->mount($document, $workspace, $user, $items);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason, 'message' => $error->message()], StatusCode::from($error->httpStatus));
        }

        return new JsonResponse($film + [
            'edit_url' => '/app/missions/' . $film['mission_id'] . '/timelines/' . $film['timeline_id'],
            'block' => $this->assets->mediaBlockData($film['take_id'], $user, $document),
        ], StatusCode::CREATED);
    }
}
