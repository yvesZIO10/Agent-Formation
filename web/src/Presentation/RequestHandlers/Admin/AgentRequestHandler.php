<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;

#[Route('/agents', RequestMethod::GET)]
#[Route('/agents/resources', RequestMethod::GET)]
#[Route('/agents/resources/new', RequestMethod::GET)]
#[Route('/agents/resources/[uuid:resourceId]', RequestMethod::GET)]
#[Route('/agents/skills', RequestMethod::GET)]
#[Route('/agents/skills/new', RequestMethod::GET)]
#[Route('/agents/collaborators', RequestMethod::GET)]
#[Route('/agents/collaborators/new', RequestMethod::GET)]
#[Route('/agents/environments', RequestMethod::GET)]
#[Route('/agents/environments/new', RequestMethod::GET)]
#[Route('/agents/new', RequestMethod::GET)]
#[Route('/agents/[uuid:id]', RequestMethod::GET)]
final class AgentRequestHandler extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (str_ends_with($path, '/agents')) {
            return new ViewResponse('/templates/admin/agents.twig');
        }

        if (str_contains($path, '/agents/resources')) {
            if (str_ends_with($path, '/resources')) {
                return new ViewResponse('/templates/admin/agent-resources.twig');
            }

            return new ViewResponse('/templates/admin/agent-resource.twig', ['resource_id' => $request->getAttribute('resourceId')]);
        }

        $resourcePages = [
            '/agents/skills' => ['skill', __('Skills')],
            '/agents/collaborators' => ['collaborator', __('Collaborators')],
            '/agents/environments' => ['environment', __('Environments')],
        ];
        foreach ($resourcePages as $route => [$kind, $title]) {
            // The handler is mounted below /admin.  Comparing against the
            // relative route made every dedicated list fall through to the
            // agent editor.
            if (!str_starts_with($path, '/admin' . $route)) { continue; }
            if (str_ends_with($path, '/new')) {
                return new ViewResponse('/templates/admin/agent-resource.twig', ['resource_kind' => $kind, 'resource_title' => $title]);
            }

            return new ViewResponse('/templates/admin/agent-resources.twig', ['resource_kind' => $kind, 'resource_title' => $title, 'resource_path' => '/admin' . $route]);
        }

        return new ViewResponse('/templates/admin/agent.twig', ['agent_id' => $request->getAttribute('id')]);
    }
}
