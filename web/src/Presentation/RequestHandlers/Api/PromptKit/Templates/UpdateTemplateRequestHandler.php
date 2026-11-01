<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Exceptions\CategoryNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\PromptKitTemplateResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Commands\UpdatePresetCommand;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Exceptions\TemplateExistsException;
use Preset\Domain\ValueObjects\Scope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private PromptKitPlanService $plans,
        private WorkspaceModelAccessService $modelAccess,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        try {
            /** @var PresetEntity */
            $preset = $this->dispatcher->dispatch(new ReadPresetCommand(
                $request->getAttribute('id')
            ));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $preset);

        $payload = (object) $this->payload($request);
        $scope = property_exists($payload, 'scope') && $payload->scope
            ? Scope::from($payload->scope)
            : null;

        if ($scope === Scope::WORKSPACE && !$this->plans->allowsWorkspaceTemplates($workspace)) {
            throw new ValidationException(
                'Workspace-shared PromptKit templates are not available on this plan.',
                'scope'
            );
        }

        if (property_exists($payload, 'default_model') && $payload->default_model) {
            $this->assertModelAccess($workspace, (string) $payload->default_model);
        }

        $cmd = new UpdatePresetCommand((string) $preset->getId()->getValue());
        $this->applyContentFields($cmd, $payload);
        $this->applyClassificationFields($cmd, $payload);
        $this->applyOutputFields($cmd, $payload);

        try {
            /** @var PresetEntity $updated */
            $updated = $this->dispatcher->dispatch($cmd);
        } catch (
            CategoryNotFoundException | CategoryNotAvailableForTargetException $error
        ) {
            throw new ValidationException(
                'The selected category is not available for PromptKit.',
                'category',
                previous: $error
            );
        } catch (TemplateExistsException $error) {
            throw new HttpException(
                message: 'A PromptKit template with this prompt already exists.',
                statusCode: StatusCode::CONFLICT,
                param: 'template',
                previous: $error,
            );
        }

        return new JsonResponse(new PromptKitTemplateResource(
            $updated,
            ['template', 'dataset', 'output_templates']
        ));
    }

    private function applyContentFields(
        UpdatePresetCommand $cmd,
        object $payload,
    ): void {
        if (property_exists($payload, 'title')) {
            $cmd->setTitle($payload->title);
        }

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description);
        }

        if (property_exists($payload, 'template')) {
            $cmd->setTemplate($payload->template ?: null);
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }
    }

    private function applyClassificationFields(
        UpdatePresetCommand $cmd,
        object $payload,
    ): void {
        if (property_exists($payload, 'scope') && $payload->scope) {
            $cmd->setScope($payload->scope);
        }

        if (property_exists($payload, 'category')) {
            $cmd->setCategoryId($payload->category ?: null);
        }

        if (property_exists($payload, 'color')) {
            $cmd->setColor($payload->color ?: null);
        }
    }

    private function applyOutputFields(
        UpdatePresetCommand $cmd,
        object $payload,
    ): void {
        if (property_exists($payload, 'image')) {
            $cmd->setImage($payload->image ?: null);
        }

        if (property_exists($payload, 'settings')) {
            $cmd->setSettings(json_decode(json_encode($payload->settings), true) ?: []);
        }

        if (property_exists($payload, 'default_model')) {
            $cmd->setModel($payload->default_model ?: null);
        }
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'template' => 'sometimes|nullable|string',
            'status' => 'nullable|integer|in:0,1',
            'scope' => 'nullable|string|in:user,workspace',
            'category' => 'nullable|uuid',
            'color' => 'nullable|string',
            'image' => 'nullable|string',
            'settings' => 'nullable|array',
            'default_model' => 'nullable|string',
        ]);
    }

    private function assertModelAccess(WorkspaceEntity $workspace, string $model): void
    {
        if ($this->modelAccess->isAccessible($workspace, $model, 'llm')) {
            return;
        }

        throw new ValidationException('Model not available in this workspace', 'default_model');
    }
}
