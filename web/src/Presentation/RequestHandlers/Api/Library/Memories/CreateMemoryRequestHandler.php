<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library\Memories;

use Ai\Application\Services\Memory\MemoryWriteService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Services\MemoryFeatureGate;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Creation manuelle d'un souvenir.
 *
 * Passe par le meme service que l'outil du chat, donc herite de la
 * deduplication : ecrire a la main un fait deja connu ne cree pas de doublon.
 */
/*
 * Le prefixe litteral ne suffit pas : `memories` est aussi un type de la
 * bibliotheque, donc `POST /library/memories` matche aussi le televersement
 * d'images, titulaire de `POST /` sous `/library/[...:type]?`. A priorite
 * egale le routeur depart les ex aequo par l'ordre de parcours du disque, qui
 * n'est pas trie : sous Linux l'appel tombait sur le televersement et
 * repondait « Uploads are only supported for image and video library items ».
 */
#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/', method: RequestMethod::POST, priority: Priority::HIGH)]
class CreateMemoryRequestHandler extends MemoriesApi implements RequestHandlerInterface
{
    /** Un souvenir est un fait, pas un document. */
    private const MAX_LENGTH = 2000;

    private MemoryCreationResponder $responder;

    public function __construct(
        private Validator $validator,
        private MemoryWriteService $memories,
        private MemoryFeatureGate $feature,
        ?MemoryCreationResponder $responder = null,
    ) {
        $this->responder = $responder
            ?? new MemoryCreationResponder();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->feature->assertEnabled($workspace);

        $this->validator->validateRequest($request, [
            'content' => 'required|string|max:' . self::MAX_LENGTH,
        ]);

        $payload = (object) $request->getParsedBody();
        $content = trim((string) ($payload->content ?? ''));

        $result = $this->memories->save($user, $workspace, $content);

        return $this->responder->respond($result);
    }
}
