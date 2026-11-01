<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\StudioModels;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Services\StudioModels;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Les modèles d'un Studio, chargés par le chat quand on y active le mode Image ou Vidéo. */
#[Path('/studio-models')]
#[Route(path: '/[:type]', method: RequestMethod::GET)]
class ListStudioModelsRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private StudioModels $models) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $type = (string) $request->getAttribute('type');
        // Music (t24): the Music studio's models, for the edit editor's « Create » panel. Voice (e08): the
        // voice-over models, priced per character, so the price shows before a voice-over is made.
        $registryType = ['image' => 'image', 'video' => 'video', 'music' => 'composition', 'voice' => 'tts'][$type] ?? null;
        if ($registryType === null) {
            throw new NotFoundException();
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->models->services($request->getAttribute(WorkspaceEntity::class), $registryType)]);
    }
}
