<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\GuideLayouts;
use Agent\Application\MediaPlayback;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The layout the creator forces on a step of the guide (decided on 10/11:
 * chosen by the platform, changed by the creator). `auto` gives the step back
 * to the platform. The guide is rendered again.
 */
#[Route(path: '/[uuid:id]/media/[uuid:mid]/layouts', method: RequestMethod::PUT)]
class GuideLayoutsRequestHandler extends MediaApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->asset($this->ac, $this->em, $request);
        $payload = json_decode((string) $request->getBody(), true);
        $layouts = is_array($payload) ? ($payload['layouts'] ?? null) : null;
        $steps = count($asset->getScenario()?->getScenario()['etapes'] ?? []);
        if (!is_array($layouts) || $layouts === []) {
            throw new ValidationException('A layout per step is expected.', 'layouts');
        }
        $chosen = $asset->getPresentation()['chosen'] ?? [];
        foreach ($layouts as $step => $kind) {
            $n = (int) $step;
            if ($n < 1 || $n > $steps || !in_array($kind, ['auto', ...GuideLayouts::KINDS], true)) {
                throw new ValidationException('A step of this video, and one of: auto, ' . implode(', ', GuideLayouts::KINDS) . '.', 'layouts');
            }
            if ($kind === 'auto') {
                unset($chosen[(string) $n]);
            } else {
                $chosen[(string) $n] = $kind;
            }
        }
        $asset->choose($chosen);
        $asset->queueRender();
        $this->em->flush();

        return new JsonResponse($this->playback->view($asset, $this->base($request))['presentation']);
    }
}
