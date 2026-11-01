<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\PageFilm;
use AgentWork\Domain\MissionException;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Monter en vidéo » (t27): the creations chosen, in the order they were chosen, become an edit that
 * opens in the montage editor at once, without an Agent and without a render. « Mes créations » in the
 * editor (lot 5) adds more of them to such a montage, under the same checks.
 */
#[Route('/missions/montages', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/montage-sources', RequestMethod::POST)]
final class CreateMontageRequestHandler extends Api implements RequestHandlerInterface
{
    private const MAX_ITEMS = 30;

    public function __construct(
        private LibraryItemAccessControl $access,
        private LibraryItemRepositoryInterface $libraryItems,
        private PageFilm $films,
        private MissionStore $store,
        private MissionAccess $missions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $body = (array) $request->getParsedBody();
        $ids = is_array($body['items'] ?? null) ? array_values(array_unique(array_filter($body['items'], 'is_string'))) : [];
        // Refused and said, not cut in silence (r17): the 31st creation on was dropped.
        if (count($ids) > self::MAX_ITEMS) {
            return new JsonResponse(['code' => 'montage_too_many_items', 'message' => __('A montage takes :max creations at most: keep fewer.', [':max' => self::MAX_ITEMS])], StatusCode::UNPROCESSABLE_ENTITY);
        }

        $items = [];
        foreach (array_slice($ids, 0, self::MAX_ITEMS) as $id) {
            try {
                $item = $this->libraryItems->ofId(new Id($id));
            } catch (Throwable) {
                continue;
            }
            // The person's own right to read each one, in this workspace.
            if (!$item->getWorkspace()->getId()->equals($workspace->getId()) || !$this->access->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item)) {
                continue;
            }
            if (($item instanceof VideoEntity || $item instanceof ImageEntity || $item instanceof SpeechEntity || $item instanceof CompositionEntity)
                && $item->getOutputFile() !== null && $item->getState()->isSuccess()) {
                $items[] = $item;
            }
        }

        try {
            if ($request->getAttribute('missionId')) {
                $mission = $this->store->get((string) $request->getAttribute('missionId'), (string) $workspace->getId());
                $this->missions->assert($mission, $workspace, $user);
                if (!$this->missions->canWrite($mission, $workspace, $user)) {
                    throw new MissionException('mission_write_forbidden', 403, __('You can watch this edit but not change it: ask the owner of the work to share it with you as an editor.'));
                }
                $this->films->addSources($mission, $items);

                return new JsonResponse(['items' => array_map(fn ($item) => (string) $item->getId(), $items)]);
            }
            $edit = $this->films->draft($workspace, $user, $items);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason, 'message' => $error->message()], StatusCode::from($error->httpStatus));
        }

        return new JsonResponse($edit + ['edit_url' => '/app/missions/' . $edit['mission_id'] . '/timelines/' . $edit['timeline_id']], StatusCode::CREATED);
    }
}
