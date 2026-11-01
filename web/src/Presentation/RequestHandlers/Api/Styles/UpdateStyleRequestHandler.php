<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Styles;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\StyleResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Commands\UpdatePresetCommand;
use Preset\Application\Services\StylePlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Rendre un style privé ou partagé, ou retoucher son nom et sa consigne. */
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
class UpdateStyleRequestHandler extends StyleApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private StylePlanService $plans,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|string|max:40',
            'template' => 'sometimes|string|max:2000',
            'scope' => 'sometimes|string|in:user,workspace',
        ]);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch(new ReadPresetCommand($request->getAttribute('id')));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if ($preset->getType() !== Type::STYLE) {
            throw new NotFoundException(param: 'id');
        }

        $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $preset);

        $payload = (object) $request->getParsedBody();
        $cmd = new UpdatePresetCommand((string) $preset->getId()->getValue());

        if (property_exists($payload, 'title')) {
            $cmd->setTitle(CreateStyleRequestHandler::normalizeTitle((string) $payload->title));
        }

        if (property_exists($payload, 'template')) {
            $cmd->setTemplate(trim((string) $payload->template));
        }

        if (property_exists($payload, 'scope')) {
            $scope = Scope::from($payload->scope);

            if ($scope === Scope::WORKSPACE && !$this->plans->allowsWorkspaceStyles($workspace)) {
                throw new HttpException('Sharing styles with the team isn’t included in this plan.', StatusCode::FORBIDDEN, param: 'scope');
            }

            $cmd->setScope($scope);
        }

        /** @var PresetEntity $updated */
        $updated = $this->dispatcher->dispatch($cmd);

        return new JsonResponse(new StyleResource($updated));
    }
}
