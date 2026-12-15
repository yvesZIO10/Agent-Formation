<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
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
 * Lets a creator switch the field/voice-over audio mixing mode of an ingested
 * video directly from the player and immediately queues a fresh montage.
 */
#[Route(path: '/[uuid:id]/media/[uuid:mid]/audio-mode', method: RequestMethod::PUT)]
class MediaAudioModeRequestHandler extends MediaApi implements RequestHandlerInterface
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
        if (!$asset->isIngested() || $asset->is2d() || $asset->isFilm()) {
            throw new ValidationException('Le mode audio terrain n’est disponible que sur les vidéos importées.', 'audio_mode');
        }

        $payload = json_decode((string) $request->getBody(), true);
        $mode = is_array($payload) && is_string($payload['audio_mode'] ?? null)
            ? trim($payload['audio_mode'])
            : '';

        if (!in_array($mode, Narrations::AUDIO_MODES, true)) {
            throw new ValidationException(
                'Mode audio invalide. Valeurs attendues : ' . implode(', ', Narrations::AUDIO_MODES) . '.',
                'audio_mode',
            );
        }

        $current = Narrations::audioMode($asset);
        if ($mode !== $current) {
            $narration = $asset->getNarration() ?? [];
            $edits = is_array($narration['edits'] ?? null) ? $narration['edits'] : [];
            $edits['audio_mode'] = $mode;
            $narration['edits'] = $edits;
            $asset->narrate($narration);
            $asset->queueMontage();
            $this->em->flush();
        }

        return new JsonResponse(
            ['data' => $this->playback->view($asset, $this->base($request))],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
