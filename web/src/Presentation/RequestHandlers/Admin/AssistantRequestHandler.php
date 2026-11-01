<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Admin\Api\AssistantResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/assistants/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/assistants/new', method: RequestMethod::GET)]
class AssistantRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // L'administration garde son propre écran. Lui prêter celui de
        // l'application chargeait un gabarit que le script admin ne connaît pas.
        $id = $request->getAttribute('id');
        $data = [];

        if ($id) {
            $cmd = new ReadAssistantCommand($id);

            try {
                $assistant = $this->dispatcher->dispatch($cmd);
            } catch (AssistantNotFoundException $th) {
                return new RedirectResponse('/admin/assistants');
            }

            $data['assistant'] = new AssistantResource(
                $assistant,
                ['user', 'workspace', 'dataset']
            );
        }

        return new ViewResponse(
            '/templates/admin/assistant.twig',
            $data
        );
    }

}
