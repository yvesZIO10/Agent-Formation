<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Styles;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\StyleResource;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ListPresetsCommand;
use Preset\Application\Services\StylePlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
class ListStylesRequestHandler extends StyleApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private StylePlanService $plans,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $enabled = $this->plans->isEnabled($workspace);

        return new JsonResponse([
            'object' => 'style_list',
            'enabled' => $enabled,
            'can_create' => $enabled && $this->plans->canCreateStyle($workspace, $user),
            'can_share' => $enabled && $this->plans->allowsWorkspaceStyles($workspace),
            'system' => $enabled ? $this->list(Scope::SYSTEM) : [],
            'mine' => $enabled ? $this->list(null, $workspace, $user) : [],
            'workspace' => $enabled ? $this->list(null, $workspace, $user, true) : [],
        ]);
    }

    /** @return array<int, StyleResource> */
    private function list(
        ?Scope $scope,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $user = null,
        bool $shared = false,
    ): array {
        $cmd = new ListPresetsCommand();
        $cmd->type = Type::STYLE;
        $cmd->status = Status::ACTIVE;
        $cmd->setLimit(MaxResults::MAX);

        if ($scope) {
            $cmd->setScope($scope);
        }

        $cmd->workspace = $workspace;
        $cmd->user = $user;
        $cmd->sharedWithWorkspace = $shared;

        return array_map(
            static fn(PresetEntity $preset): StyleResource => new StyleResource($preset),
            iterator_to_array($this->dispatcher->dispatch($cmd), false)
        );
    }
}
