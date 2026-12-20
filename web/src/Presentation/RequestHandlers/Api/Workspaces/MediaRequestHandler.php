<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\FilmColorExports;
use Agent\Application\MediaPlayback;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Catalogue;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A video for the player: its state, its chapters, and where to read it once ready. */
#[Route(path: '/[uuid:id]/media/[uuid:mid]', method: RequestMethod::GET)]
class MediaRequestHandler extends MediaApi implements RequestHandlerInterface
{
    public function __construct(
        private FilmColorExports $colors,
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->asset($this->ac, $this->em, $request, ready: false, catalogue: $this->catalogue);

        $view = $this->playback->view($asset, $this->base($request));
        $user = $request->getAttribute(\User\Domain\Entities\UserEntity::class);
        if ($asset->isFilm() && $asset->getTrainingRequest()->getRequestedBy()?->getId()->equals($user->getId())) {
            $view['rgb_export'] = $this->colors->view($asset, $this->base($request));
            $charged = $this->em->getConnection()->fetchOne(
                "SELECT -SUM(amount) FROM credit_entry WHERE workspace_id=UUID_TO_BIN(?) AND kind='film' AND reference=?",
                [(string) $asset->getWorkspace()->getId(), (string) $asset->getId()],
            );
            $view['film_credits'] = $charged === null ? null : (float) $charged;
        }

        return new JsonResponse(['data' => $view], headers: ['Cache-Control' => 'no-store']);
    }
}
