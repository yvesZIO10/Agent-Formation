<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Styles;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use LogicException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Preset\Application\Commands\DeletePresetCommand;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteStyleRequestHandler extends StyleApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private ?ResourceTrashService $trash = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch(new ReadPresetCommand($request->getAttribute('id')));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if ($preset->getType() !== Type::STYLE) {
            throw new NotFoundException(param: 'id');
        }

        $this->ac->denyUnlessGranted(Permission::PRESET_DELETE, $user, $preset);

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            ($this->trash ?? throw new LogicException('Resource trash service is unavailable.'))
                ->trash($user, $preset);
        } else {
            $this->dispatcher->dispatch(new DeletePresetCommand((string) $preset->getId()->getValue()));
        }

        return new JsonResponse(['status' => 'ok']);
    }
}
