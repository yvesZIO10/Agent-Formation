<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Dataset\Application\Commands\CountDataUnitsCommand;
use Dataset\Domain\ValueObjects\Type;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\CountResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/count', method: RequestMethod::GET)]
class CountSources extends SourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $type = $request->getAttribute('type');
        $params = (object) $request->getQueryParams();

        $cmd = new CountDataUnitsCommand();
        $cmd->user = $user;
        $cmd->workspace = $workspace;

        if (property_exists($params, 'type')) {
            $type = $params->type;
            match ($type) {
                'file' => $cmd->type = Type::FILE,
                'link' => $cmd->type = Type::LINK,
                default => null,
            };
        }

        if (property_exists($params, 'query')) {
            $cmd->query = $params->query;
        }

        /** @var int */
        $count = $this->dispatcher->dispatch($cmd);

        return new JsonResponse(new CountResource($count));
    }
}
