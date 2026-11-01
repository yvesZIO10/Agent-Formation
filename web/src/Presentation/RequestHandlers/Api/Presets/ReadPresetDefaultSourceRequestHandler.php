<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Presets;

use Dataset\Application\Services\AccessibleDataUnitResolver;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/default-source', method: RequestMethod::GET)]
class ReadPresetDefaultSourceRequestHandler extends PresetApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private AccessibleDataUnitResolver $resolver,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch(
                new ReadPresetCommand($request->getAttribute('id'))
            );
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $this->ac->denyUnlessGranted(Permission::PRESET_USE, $user, $preset);

        $sourceId = $user->getPreferences()->getTemplateSourceDefault(
            (string) $workspace->getId()->getValue(),
            (string) $preset->getId()->getValue(),
        );

        $source = $this->resolver->resolve($sourceId, $workspace, $user);

        return new JsonResponse([
            'object' => 'preset_default_source',
            'source' => $this->resource($source),
        ]);
    }

    private function resource(
        FileUnitEntity|LinkUnitEntity|null $source
    ): FileUnitResource|LinkUnitResource|null {
        return match (true) {
            $source instanceof FileUnitEntity => new FileUnitResource($source, ['user']),
            $source instanceof LinkUnitEntity => new LinkUnitResource($source, ['user']),
            default => null,
        };
    }
}
