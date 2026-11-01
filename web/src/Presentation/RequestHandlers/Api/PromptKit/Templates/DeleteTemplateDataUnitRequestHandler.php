<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\DeletePresetDataUnitCommand;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/data-units/[uuid:unitId]', method: RequestMethod::DELETE)]
class DeleteTemplateDataUnitRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private PresetAccessControl $ac,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $request->getAttribute('id'));

        $this->dispatcher->dispatch(new DeletePresetDataUnitCommand(
            $request->getAttribute('id'),
            $request->getAttribute('unitId')
        ));

        return new JsonResponse(['status' => 'ok']);
    }
}
