<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateSpeechCommand;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Easy\Http\Message\StatusCode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\VoiceAccessControl;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\AiProviderUnreachableException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\SpeechResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\Exceptions\VoiceNotAccessibleException;
use Voice\Domain\VoiceRepositoyInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/speeches', method: RequestMethod::POST)]
class SpeechesApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private VoiceRepositoyInterface $voiceRepo,
        private VoiceAccessControl $voiceAccessControl,
        private ?\Presentation\Services\StudioFeatureGate $features = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        // Closed by the plan, closed here too, not only on its page (r01).
        $this->features?->assert($ws, 'voiceover');

        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();
        $requestedModel = property_exists($payload, 'model')
            ? trim((string) $payload->model)
            : '';

        /** @var VoiceEntity */
        $voice = $this->voiceRepo->ofId(new Id($payload->voice_id));
        $this->voiceAccessControl->denyUnlessGranted(
            Permission::VOICE_USE,
            $user,
            $voice,
            $ws
        );

        if ($requestedModel !== '' && $voice->getModel()->value !== $requestedModel) {
            throw new UnprocessableEntityException(
                'Selected voice is not compatible with the selected speech model.',
                'voice_id'
            );
        }

        $cmd = new GenerateSpeechCommand(
            $ws,
            $user,
            $voice,
        );

        $cmd->param('prompt', $payload->prompt);
        if ($requestedModel !== '') {
            $cmd->param('model', $requestedModel);
        }
        if (property_exists($payload, 'visual_studio_node')) {
            $cmd->param('visual_studio_node', (string) $payload->visual_studio_node);
        }

        try {
            /** @var SpeechEntity */
            $speech = $this->dispatcher->dispatch($cmd);
        } catch (InsufficientCreditsException $th) {
            throw new HttpException(
                'Insufficient credits',
                StatusCode::FORBIDDEN
            );
        } catch (ModelNotAccessibleException $th) {
            throw new HttpException(
                'Selected model is not available for this workspace.',
                StatusCode::FORBIDDEN,
                previous: $th,
                errorCode: 'model_not_accessible',
            );
        } catch (VoiceNotAccessibleException $th) {
            throw new HttpException(
                'Voice is not accessible.',
                StatusCode::FORBIDDEN,
                previous: $th
            );
        } catch (ApiException $th) {
            throw new AiProviderException($th);
        } catch (ClientExceptionInterface $th) {
            throw new AiProviderUnreachableException($th);
        }

        return new JsonResponse(
            new SpeechResource($speech)
        );
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'prompt' => 'required|string',
            'voice_id' => 'required|string',
            'model' => 'sometimes|nullable|string',
            'visual_studio_node' => 'sometimes|nullable|string'
        ]);
    }
}
