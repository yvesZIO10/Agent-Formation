<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Presets;

use Dataset\Application\Services\AccessibleDataUnitResolver;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\UpdateUserCommand;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/default-source', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/default-source', method: RequestMethod::POST)]
class UpdatePresetDefaultSourceRequestHandler extends PresetApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private Validator $validator,
        private PresetAccessControl $ac,
        private AccessibleDataUnitResolver $resolver,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'source_id' => 'nullable|uuid',
        ]);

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

        $payload = (object) $this->payload($request);
        $sourceId = property_exists($payload, 'source_id') && $payload->source_id
            ? (string) $payload->source_id
            : null;

        $source = $this->resolver->resolve($sourceId, $workspace, $user);
        if ($sourceId && !$source) {
            throw new HttpException(
                message: 'The selected source can’t be found or isn’t accessible.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'source_id'
            );
        }

        $preferences = $user->getPreferences()
            ->withTemplateSourceDefault(
                (string) $workspace->getId()->getValue(),
                (string) $preset->getId()->getValue(),
                $source ? (string) $source->getId()->getValue() : null,
            )
            ->jsonSerialize();

        $cmd = new UpdateUserCommand($user);
        $cmd->preferences = $preferences;
        $this->dispatcher->dispatch($cmd);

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
