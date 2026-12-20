<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Billing\Application\Services\CreditMeter;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Shared\Domain\ValueObjects\Id;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The creator writes; Claude answers after the response, in the same
 * process. The page reads the answer from the events: closing it stops
 * nothing.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/messages', method: RequestMethod::POST)]
class ConversationMessagesRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
        private AfterResponse $after,
        private AiModels $models,
        private CreditMeter $meter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $this->validator->validateRequest($request, [
            'text' => 'nullable|string|max:20000',
            'model' => 'nullable|string|max:191',
            'effort' => 'nullable|string|max:16',
            'creation_mode' => 'nullable|string|in:tutorial,capsule,webinar,course',
            'execution_target' => 'nullable|string|in:workstation,cloud',
            'aspect_ratio' => 'nullable|string|in:16:9,1:1,9:16',
            'target_duration_s' => 'nullable|integer|min:5|max:600',
            'course_from_video' => 'nullable|string|uuid',
            'client_message_id' => 'nullable|string|max:128',
            'files' => 'nullable|array|max:10',
            'files.*' => 'string|uuid',
        ]);
        $body = $request->getParsedBody();
        $text = trim((string) ($body->text ?? ''));
        $model = $body->model ?? null;
        $effort = $body->effort ?? null;
        $creationMode = $body->creation_mode ?? null;
        $executionTarget = $body->execution_target ?? null;
        $hasAspect = is_object($body) && property_exists($body, 'aspect_ratio');
        $aspectRatio = $hasAspect ? ($body->aspect_ratio === null ? null : (string) $body->aspect_ratio) : null;
        $hasDuration = is_object($body) && property_exists($body, 'target_duration_s');
        $targetDurationS = $hasDuration ? ($body->target_duration_s === null ? null : (int) $body->target_duration_s) : null;
        if ($model !== null) {
            $offered = $this->models->forConversation($workspace, (string) $model);
            if ($offered === null) {
                throw new ValidationException("Ce modèle n'est pas proposé à votre forfait.", 'model');
            }
            if ($effort !== null && !in_array($effort, $offered->getEfforts(), true)) {
                throw new ValidationException("Ce modèle ne propose pas cet effort.", 'effort');
            }
        }
        $files = $this->files($conversation, (array) ($request->getParsedBody()->files ?? []));
        $videoJob = $body->course_from_video ?? null;
        if ($videoJob !== null && ($text !== '' || $files !== [])) {
            throw new ValidationException('Envoyez le message ou les fichiers séparément.', 'course_from_video');
        }
        if ($videoJob === null && $text === '' && $files === []) {
            throw new ValidationException('Écrivez un message ou joignez au moins un fichier.', 'text');
        }

        $idemRaw = trim($request->getHeaderLine('Idempotency-Key'));
        if ($idemRaw === '' && is_object($body) && is_string($body->client_message_id ?? null)) {
            $idemRaw = trim($body->client_message_id);
        }
        $idemKey = $idemRaw !== '' && strlen($idemRaw) <= 128 && preg_match('/\A[A-Za-z0-9._:-]+\z/', $idemRaw) === 1
            ? $idemRaw
            : null;

        // Crédit unifié: a company with nothing left is refused before its message is kept (402, credits_exhausted).
        $this->meter->assertCanSpend();

        $db = $this->em->getConnection();
        $idemLock = $idemKey !== null ? 'chat_idem:' . sha1((string) $conversation->getId() . "\0" . $idemKey) : null;
        $gotIdemLock = $idemLock !== null && (int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [$idemLock]) === 1;
        try {
            if ($idemKey !== null) {
                $existing = $this->events->findIdempotentUserMessage($conversation, $idemKey);
                if ($existing !== null) {
                    return new JsonResponse([
                        'message_id' => $existing['message_id'],
                        'after' => $existing['after'],
                        'deduplicated' => true,
                    ], StatusCode::ACCEPTED);
                }
            }

            $since = $this->events->last($conversation);
            if (!$this->turns->claim($conversation)) {
                throw $this->busy();
            }
            $user = $this->user($request);
            if ($videoJob !== null) {
                try {
                    $message = $this->turns->proposeVideoCourse($conversation, $user, $videoJob);
                    if ($message === null) {
                        throw new ValidationException('Ce tutoriel ne peut plus être assemblé depuis cette conversation. Actualisez la page.', 'course_from_video');
                    }

                    return new JsonResponse(['message_id' => (string) $message->getId(), 'after' => $since], StatusCode::ACCEPTED);
                } finally {
                    $this->turns->release($conversation);
                }
            }
            try {
                if ($model !== null) {
                    $conversation->useModel((string) $model);
                    $conversation->useEffort($effort === null ? null : (string) $effort);
                }
                if ($creationMode !== null) {
                    $conversation->useCreationMode((string) $creationMode);
                }
                if ($executionTarget !== null) {
                    $conversation->useExecutionTarget((string) $executionTarget);
                }
                if ($hasAspect) {
                    $conversation->useAspectRatio($aspectRatio);
                }
                if ($hasDuration) {
                    $conversation->useTargetDurationS($targetDurationS);
                }
                $message = $this->turns->say($conversation, $user, $text, $files, $idemKey, $since);
            } catch (\Throwable $e) {
                $this->turns->release($conversation);
                throw $e;
            }
            $this->after->later($this->turns->later($conversation, $user));

            return new JsonResponse([
                'message_id' => (string) $message->getId(),
                // The events of this turn come after this one.
                'after' => $since,
            ], StatusCode::ACCEPTED);
        } finally {
            if ($gotIdemLock && $idemLock !== null) {
                $db->executeStatement('SELECT RELEASE_LOCK(?)', [$idemLock]);
            }
        }
    }

    /**
     * Files dropped in this thread and not sent yet: a file of another thread,
     * company or person, or one already sent, is refused.
     *
     * @param list<mixed> $ids
     * @return list<ConversationAttachmentEntity>
     */
    private function files(ConversationEntity $conversation, array $ids): array
    {
        $files = [];
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            $file = $this->em->find(ConversationAttachmentEntity::class, new Id($id));
            if (!$file instanceof ConversationAttachmentEntity || $file->getConversation() !== $conversation || $file->getMessage() !== null) {
                throw new ValidationException('This file cannot be sent in this conversation.', 'files');
            }
            $files[] = $file;
        }

        return $files;
    }
}
