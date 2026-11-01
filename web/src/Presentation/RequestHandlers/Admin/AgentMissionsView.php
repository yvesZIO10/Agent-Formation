<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Admin;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
#[Route('/settings/missions', RequestMethod::GET)]
#[Route('/settings/agents', RequestMethod::GET)]
#[Route('/settings/agents/model', RequestMethod::GET)]
final class AgentMissionsView extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface {
        if (str_ends_with($request->getUri()->getPath(), '/missions')) { return new ViewResponse('/templates/admin/settings/missions.twig'); }
        if (str_ends_with($request->getUri()->getPath(), '/model')) { return new ViewResponse('/templates/admin/settings/agent-model.twig'); }
        return new ViewResponse('/templates/admin/settings/agents.twig');
    }
}
