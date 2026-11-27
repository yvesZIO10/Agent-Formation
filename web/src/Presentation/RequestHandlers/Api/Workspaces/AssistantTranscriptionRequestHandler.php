<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Infrastructure\Whisper;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Voice-to-text dictation for the Learner Assistant composer: identical to the creator chat's
 * Whisper dictation, accessible to any workspace member or marketplace buyer.
 */
#[Route(path: '/[uuid:id]/assistant/transcriptions', method: RequestMethod::POST)]
class AssistantTranscriptionRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    /** About ten minutes of speech in Opus. */
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private Whisper $whisper,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }

        $audio = $request->getUploadedFiles()['audio'] ?? null;
        if (!$audio instanceof UploadedFileInterface || $audio->getError() !== UPLOAD_ERR_OK || ($audio->getSize() ?? 0) > self::MAX_BYTES) {
            throw new ValidationException('A recording of at most 10 MB is expected.', 'audio');
        }
        $body = (array) $request->getParsedBody();
        $language = is_string($body['language'] ?? null) ? $body['language'] : 'fr';
        $path = (string) tempnam(sys_get_temp_dir(), 'dictation');
        try {
            $audio->moveTo($path);

            return new JsonResponse(['text' => $this->whisper->transcribe($path, $language)]);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'transcription_unavailable',
            );
        } finally {
            @unlink($path);
        }
    }
}
