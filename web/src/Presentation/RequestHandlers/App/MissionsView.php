<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use AgentWork\Infrastructure\RuntimeProfile;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route('/missions', RequestMethod::GET)]
final class MissionsView extends AppView implements RequestHandlerInterface
{
    public function __construct(private RuntimeProfile $profile) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Les automatismes se gèrent dans Routines ; la page ne sert plus qu'à
        // lire un travail ouvert depuis un e-mail (?mission_id=).
        if (trim((string) ($request->getQueryParams()['mission_id'] ?? '')) === '') { return new RedirectResponse('/app/routines'); }
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        return new ViewResponse('/templates/app/missions.twig', ['missions_enabled' => $workspace && $this->profile->enabled((string) $workspace->getId())]);
    }
}
