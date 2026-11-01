<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\PromptKitTemplateResource;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        try {
            /** @var PresetEntity */
            $preset = $this->dispatcher->dispatch(new ReadPresetCommand(
                $request->getAttribute('id')
            ));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $this->ac->denyUnlessGranted(Permission::PRESET_READ, $user, $preset);

        return new JsonResponse(
            new PromptKitTemplateResource($preset, ['template', 'dataset', 'output_templates'])
        );
    }
}
