<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\AiProviderUnreachableException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/falai/kling-voices', method: RequestMethod::POST)]
class FalAiKlingVoiceApi extends AiServicesApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private KlingVoiceService $voices,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $payload = (array) $request->getParsedBody();
        $mode = (string) ($payload['mode'] ?? KlingVoiceService::MODE_AUTO);

        try {
            $voice = match ($mode) {
                KlingVoiceService::MODE_AVATAWORK => $this->prepareAvataworkVoice(
                    $request,
                    $workspace,
                    $user,
                ),
                KlingVoiceService::MODE_RECORD => $this->prepareUploadedVoice(
                    $request,
                    $workspace,
                    $user,
                    KlingVoiceService::SOURCE_RECORDING,
                ),
                KlingVoiceService::MODE_UPLOAD => $this->prepareUploadedVoice(
                    $request,
                    $workspace,
                    $user,
                    KlingVoiceService::SOURCE_UPLOAD,
                ),
                default => throw new UnprocessableEntityException('Choose a voice mode.', 'mode'),
            };
        } catch (UnprocessableEntityException $th) {
            throw $th;
        } catch (ApiException | DomainException $th) {
            throw new AiProviderException($th);
        } catch (ClientExceptionInterface $th) {
            throw new AiProviderUnreachableException($th);
        }

        return new JsonResponse($this->voices->toSafeArray($voice));
    }

    private function prepareAvataworkVoice(
        ServerRequestInterface $request,
        WorkspaceEntity $workspace,
        UserEntity $user
    ) {
        $this->validator->validateRequest($request, [
            'mode' => 'required|string',
            'voice_id' => 'required|string',
        ]);

        $payload = (array) $request->getParsedBody();

        return $this->voices->prepareFromAvataworkVoice(
            $workspace,
            $user,
            trim((string) $payload['voice_id'])
        );
    }

    private function prepareUploadedVoice(
        ServerRequestInterface $request,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $sourceType
    ) {
        $this->validator->validateRequest($request, [
            'mode' => 'required|string',
            'file' => 'required|uploaded_file',
            'label' => 'sometimes|nullable|string|max:255',
            // g01: the person's consent, required server-side and kept as proof.
            'consent' => 'required|integer|in:1',
        ]);

        /** @var UploadedFileInterface|null $file */
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface) {
            throw new UnprocessableEntityException('Choose an audio sample.', 'file');
        }

        $payload = (array) $request->getParsedBody();
        $label = trim((string) ($payload['label'] ?? ''));

        return $this->voices->prepareFromUploadedAudio(
            $workspace,
            $user,
            $file,
            $sourceType,
            $label !== '' ? $label : null,
            true,
        );
    }
}
