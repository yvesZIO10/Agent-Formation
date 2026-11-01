<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Assistants;

use Assistant\Application\Commands\CountAssistantsCommand;
use Assistant\Domain\Scope;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Resources\CountResource;
use Presentation\Validation\ValidationException;
use Presentation\Validation\ValidatesUuidInput;

#[Route(path: '/count', method: RequestMethod::GET)]
class CountAssistantsRequestHandler extends AssistantsApi implements
    RequestHandlerInterface
{
    use ValidatesUuidInput;

    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    /**
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cmd = new CountAssistantsCommand();
        $cmd->scope = null;
        $params = (object) $request->getQueryParams();

        if (property_exists($params, 'scope')) {
            match ($params->scope) {
                'private' => $cmd->scope = Scope::PRIVATE,
                'team' => $cmd->scope = Scope::TEAM,
                'community' => $cmd->scope = Scope::COMMUNITY,
                'system' => $cmd->scope = Scope::SYSTEM,
                default => $cmd->scope,
            };
        }


        if (property_exists($params, 'workspace')) {
            $cmd->scope = null;
            $cmd->setWorkspace($params->workspace);
        }

        if (property_exists($params, 'status')) {
            $cmd->setStatus((int) $params->status);
        }

        if (property_exists($params, 'query') && $params->query) {
            $cmd->query = $params->query;
        }

        if (property_exists($params, 'category') && $params->category) {
            if (!$this->isValidUuidInput($params->category)) {
                throw new ValidationException('Invalid category', 'category');
            }

            $cmd->setCategory($params->category);
        }

        $count = $this->dispatcher->dispatch($cmd);
        return new JsonResponse(new CountResource($count));
    }
}
