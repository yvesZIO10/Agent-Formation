<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Infrastructure\OptionResolver;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/videos', method: RequestMethod::POST)]
class CreateVisualStudioQaVideoRequestHandler extends VisualStudioQaApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private VisualStudioQaMediaFactory $mediaFactory,
        ModelRegistry $registry,
        OptionResolver $resolver,
        #[Inject('option.features.imagine.is_enabled')]
        bool $isImagineEnabled = false,
        #[Inject('option.features.video.is_enabled')]
        bool $isVideoEnabled = false,
        #[Inject('option.features.voiceover.is_enabled')]
        bool $isVoiceoverEnabled = false
    ) {
        parent::__construct($registry, $resolver, $isImagineEnabled, $isVideoEnabled, $isVoiceoverEnabled);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessQaEnabled($request);
        $this->denyUnlessFeatureEnabled('video');
        $this->validator->validateRequest($request, [
            'model' => 'required|string',
        ]);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $payload = $this->normalizePayload($request);

        $model = $this->assertModelAvailable($workspace, (string) $payload->model, 'video');
        $requiresPrompt = (($model['config']['prompt'] ?? true) !== false);

        if ($requiresPrompt && trim((string) ($payload->prompt ?? '')) === '') {
            throw new UnprocessableEntityException('Prompt is required for this video model.');
        }

        if ($this->shouldForceFailure($payload)) {
            throw new UnprocessableEntityException('QA dry run forced video failure.');
        }

        $video = $this->mediaFactory->createVideo(
            $workspace,
            $user,
            (string) $payload->model,
            $this->payloadToArray($payload)
        );

        return new JsonResponse(new VideoResource($video));
    }
}
