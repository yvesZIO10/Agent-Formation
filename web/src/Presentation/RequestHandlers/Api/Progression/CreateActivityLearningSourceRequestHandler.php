<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\ActivityLearningSourceResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Progression\Application\Services\ActivityLearningSourceService;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateActivityLearningSourceRequestHandler extends ProgressionSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ActivityLearningSourceService $service
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'source_type' => 'required|string|in:ai_conversation,task,note,project,message,document,work_folder',
            'source_text' => 'required|string',
            'source_id' => 'sometimes|nullable|string|max:64',
            'source_title' => 'sometimes|nullable|string|max:255',
            'sensitivity_level' => 'sometimes|string|in:normal,private,sensitive',
            'metadata' => 'sometimes|array',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_EDIT, $request, $workspace);

        $payload = (object) $request->getParsedBody();
        $source = $this->service->create(
            $workspace,
            $user,
            ActivityLearningSourceType::from((string) $payload->source_type),
            (string) $payload->source_text,
            property_exists($payload, 'source_id') ? ($payload->source_id ?: null) : null,
            property_exists($payload, 'source_title') ? ($payload->source_title ?: null) : null,
            property_exists($payload, 'sensitivity_level') && $payload->sensitivity_level
                ? SensitivityLevel::from((string) $payload->sensitivity_level)
                : SensitivityLevel::NORMAL,
            property_exists($payload, 'metadata') && is_array($payload->metadata) ? $payload->metadata : null
        );

        return new JsonResponse(new ActivityLearningSourceResource($source), StatusCode::CREATED);
    }
}
