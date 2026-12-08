<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\CopilotResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Lot 16, PR 16.1 (C6): Workspace Copilot analytics (per-step friction stats & unanswered gaps)
 * and direct creator actions (dismiss gap / convert gap into a draft tutorial request).
 * Strictly restricted to workspace Creators, Admins, and Owners (never learners).
 */
#[Route(path: '/[uuid:id]/copilot/insights', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/copilot/gaps/[uuid:gid]/dismiss', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/copilot/gaps/[uuid:gid]/convert-draft', method: RequestMethod::POST)]
class WorkspaceCopilotInsightsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CopilotResolver $resolver,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TEAM_READ, $user, $request->getAttribute('id'));
        $path = $request->getUri()->getPath();

        if (str_ends_with($path, '/copilot/insights')) {
            return (new JsonResponse(['data' => $this->resolver->insights($workspace)]))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        $gid = (string) $request->getAttribute('gid');

        if (str_ends_with($path, '/dismiss')) {
            if (!$this->resolver->dismissGap($workspace, $gid)) {
                throw new HttpException('Question sans réponse introuvable.', StatusCode::NOT_FOUND);
            }

            return (new JsonResponse(['data' => ['dismissed' => true]]))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        if (str_ends_with($path, '/convert-draft')) {
            try {
                $created = $this->resolver->convertGapToDraft($workspace, $user, $gid);
            } catch (\InvalidArgumentException $e) {
                throw new HttpException($e->getMessage(), StatusCode::CONFLICT);
            }
            if ($created === null) {
                throw new HttpException('Question sans réponse introuvable.', StatusCode::NOT_FOUND);
            }

            return (new JsonResponse(['data' => $created], StatusCode::CREATED))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }

        throw new HttpException('Route Copilote inconnue.', StatusCode::NOT_FOUND);
    }
}
