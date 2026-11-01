<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateTranscriptionCommand;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\TranscriptionResource;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Uploads\UploadValidationException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/transcriptions', method: RequestMethod::POST)]
class TranscriptionsApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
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
        $this->features?->assert($ws, 'transcriber');

        $this->validateRequest($request);
        // Once received, the meeting is transcribed and kept even if the tab closes meanwhile (t05).
        ignore_user_abort(true);

        /** @var UploadedFileInterface */
        $file = $request->getUploadedFiles()['file'];
        $payload = (object) ($request->getParsedBody() ?: []);
        // Réunions tells the speakers apart by default (t05, 28/09).
        $model = trim((string) ($payload->model ?? '')) ?: \Ai\Infrastructure\Services\OpenAi\TranscriptionService::DIARIZE;

        $cmd = new GenerateTranscriptionCommand(
            $ws,
            $user,
            $file,
            $model,
        );

        try {
            /** @var TranscriptionEntity */
            $transcription = $this->dispatcher->dispatch($cmd);
        } catch (InsufficientCreditsException $th) {
            throw new HttpException(
                message: 'Insufficient credits to perform this operation.',
                statusCode: StatusCode::FORBIDDEN,
                previous: $th,
                errorCode: 'insufficient_credits',
            );
        } catch (ModelNotAccessibleException $th) {
            throw new HttpException(
                message: 'The selected transcription model is not available.',
                statusCode: StatusCode::FORBIDDEN,
                previous: $th,
                errorCode: 'model_not_accessible',
            );
        } catch (UploadValidationException $th) {
            throw new HttpException(
                message: 'The uploaded audio file is invalid.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'file',
                previous: $th,
                errorCode: 'upload_invalid',
            );
        } catch (ApiException $th) {
            throw new HttpException(
                'The audio file could not be decoded or its format is not supported.',
                StatusCode::UNPROCESSABLE_ENTITY,
                param: 'file',
                previous: $th,
            );
        }


        return new JsonResponse(new TranscriptionResource(
            $transcription
        ), StatusCode::CREATED);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'file' => 'required|uploaded_file',
            'model' => 'sometimes|nullable|string',
        ]);
    }
}
