<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library\Memories;

use Ai\Application\Services\Memory\MemoryQuotaService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Services\MemoryFeatureGate;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Etat de remplissage de la memoire, pour que l'utilisateur sache ou il en est
 * avant d'etre refuse.
 */
#[Route(path: '/quota', method: RequestMethod::GET)]
class ReadMemoryQuotaRequestHandler extends MemoriesApi implements RequestHandlerInterface
{
    public function __construct(
        private MemoryQuotaService $quota,
        private MemoryFeatureGate $feature,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->feature->assertEnabled($workspace);

        return new JsonResponse($this->quota->usageFor($user, $workspace));
    }
}
