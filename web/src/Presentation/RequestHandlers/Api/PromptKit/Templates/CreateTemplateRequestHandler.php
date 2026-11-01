<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Exceptions\CategoryNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\PromptKitTemplateResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\TemplateExistsException;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private PromptKitPlanService $plans,
        private WorkspaceModelAccessService $modelAccess,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $this->assertPromptKitEnabled($workspace);
        $this->assertTemplateQuota($workspace, $user);

        $payload = (object) $this->payload($request);
        $scope = Scope::from($payload->scope ?? Scope::USER->value);

        if ($scope === Scope::WORKSPACE && !$this->plans->allowsWorkspaceTemplates($workspace)) {
            throw new HttpException(
                message: 'Workspace-shared PromptKit templates are not available on this plan.',
                statusCode: StatusCode::FORBIDDEN,
                param: 'scope'
            );
        }

        if (property_exists($payload, 'default_model') && $payload->default_model) {
            $this->assertModelAccess($workspace, (string) $payload->default_model);
        }

        $cmd = new CreatePresetCommand(
            Type::COMPLETION->value,
            $payload->title
        );
        $cmd->workspace = $workspace;
        $cmd->user = $user;
        $cmd->setScope($scope);
        $cmd->setStatus((int) ($payload->status ?? 1));

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description);
        }

        if (property_exists($payload, 'template')) {
            $cmd->setTemplate($payload->template);
        }

        if (property_exists($payload, 'color')) {
            $cmd->setColor($payload->color ?: null);
        }

        if (property_exists($payload, 'image')) {
            $cmd->setImage($payload->image ?: null);
        }

        if (property_exists($payload, 'category') && $payload->category) {
            $cmd->setCategoryId($payload->category);
        }

        if (property_exists($payload, 'settings')) {
            $cmd->setSettings(json_decode(json_encode($payload->settings), true) ?: []);
        }

        if (property_exists($payload, 'default_model')) {
            $cmd->setModel($payload->default_model ?: null);
        }

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch($cmd);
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

        return new JsonResponse(
            new PromptKitTemplateResource($preset, ['template', 'dataset', 'output_templates']),
            StatusCode::CREATED
        );
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        $this->validator->validateRequest($request, [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'template' => 'required|string',
            'status' => 'nullable|integer|in:0,1',
            'scope' => 'nullable|string|in:user,workspace',
            'category' => 'nullable|uuid',
            'color' => 'nullable|string',
            'image' => 'nullable|string',
            'settings' => 'nullable|array',
            'default_model' => 'nullable|string',
        ]);
    }

    private function assertPromptKitEnabled(WorkspaceEntity $workspace): void
    {
        if ($this->plans->isEnabled($workspace)) {
            return;
        }

        throw new HttpException(
            message: 'PromptKit is not available on this plan.',
            statusCode: StatusCode::FORBIDDEN
        );
    }

    private function assertTemplateQuota(WorkspaceEntity $workspace, UserEntity $user): void
    {
        if ($this->plans->canCreateTemplate($workspace, $user)) {
            return;
        }

        throw new HttpException(
            message: 'The custom PromptKit template limit has been reached for this plan.',
            statusCode: StatusCode::UNPROCESSABLE_ENTITY
        );
    }

    private function assertModelAccess(WorkspaceEntity $workspace, string $model): void
    {
        if ($this->modelAccess->isAccessible($workspace, $model, 'llm')) {
            return;
        }

        throw new ValidationException('Model not available in this workspace', 'default_model');
    }
}
