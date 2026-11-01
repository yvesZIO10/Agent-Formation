<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Infrastructure\OptionResolver;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\ImageResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/images', method: RequestMethod::POST)]
class CreateVisualStudioQaImageRequestHandler extends VisualStudioQaApi implements RequestHandlerInterface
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
        $this->denyUnlessFeatureEnabled('image');
        $this->validator->validateRequest($request, [
            'model' => 'required|string',
        ]);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $payload = $this->normalizePayload($request);

        if ($this->shouldForceFailure($payload)) {
            throw new UnprocessableEntityException('QA dry run forced image failure.');
        }

        $this->assertModelAvailable($workspace, (string) $payload->model, 'image');

        return new JsonResponse(new ImageResource(
            $this->mediaFactory->createImage(
                $workspace,
                $user,
                (string) $payload->model,
                $this->payloadToArray($payload)
            )
        ));
    }
}
