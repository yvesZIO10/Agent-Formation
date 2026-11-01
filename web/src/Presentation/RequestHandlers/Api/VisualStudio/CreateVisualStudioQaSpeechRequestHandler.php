<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Infrastructure\OptionResolver;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\SpeechResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\VoiceRepositoyInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/speeches', method: RequestMethod::POST)]
class CreateVisualStudioQaSpeechRequestHandler extends VisualStudioQaApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private VisualStudioQaMediaFactory $mediaFactory,
        private VoiceRepositoyInterface $voiceRepo,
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
        $this->denyUnlessFeatureEnabled('tts');
        $this->validator->validateRequest($request, [
            'model' => 'required|string',
            'prompt' => 'required|string',
            'voice_id' => 'required|string',
        ]);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $payload = $this->normalizePayload($request);

        if ($this->shouldForceFailure($payload)) {
            throw new UnprocessableEntityException('QA dry run forced speech failure.');
        }

        /** @var VoiceEntity $voice */
        try {
            $voiceId = new Id((string) $payload->voice_id);
        } catch (\Ramsey\Uuid\Exception\InvalidUuidStringException $th) {
            throw new \Presentation\Validation\ValidationException(__('Invalid voice ID.'), 'voice_id', previous: $th);
        }
        $voice = $this->voiceRepo->ofId($voiceId);

        if ($voice->getModel()->value !== (string) $payload->model) {
            throw new UnprocessableEntityException(
                'Selected voice is not compatible with the selected speech model.',
                'voice_id'
            );
        }

        $this->assertModelAvailable($workspace, (string) $payload->model, 'tts');

        return new JsonResponse(new SpeechResource(
            $this->mediaFactory->createSpeech(
                $workspace,
                $user,
                $voice,
                $this->payloadToArray($payload)
            )
        ));
    }
}
