<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\GenerationRunService;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\GenerationInProgressException;
use Ai\Domain\Exceptions\MessageNotFoundException;
use Ai\Domain\Exceptions\WorkspaceGenerationLimitException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Generator;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\EventStream\Streamer;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Presentation\Services\BrainstormFeatureGate;
use Presentation\Services\ChatFeatureGate;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Ramsey\Uuid\Uuid;

#[Route(path: '/[uuid:cid]/messages', method: RequestMethod::POST)]
class MessageApi extends ConversationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private AssistantAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private Streamer $streamer,
        private LibraryItemRepositoryInterface $libraryItems,
        private BrainstormFeatureGate $brainstorm,
        private ?GenerationRunService $generationRuns = null,
        private ?LibraryItemAccessControl $libraryAccess = null,
        private ?UploadPolicy $uploadPolicy = null,
        private ?ChatFeatureGate $chat = null,
        private ?AssistantRepositoryInterface $assistants = null,
        private ?\File\Infrastructure\FileService $fileService = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        // The chat view redirected when the feature was off, but the API
        // kept creating conversations and burning credits.
        $this->chat?->assertEnabled($ws);

        $conversation = $this->getConversation(
            (string) $request->getAttribute('cid'),
            $ws,
            $user
        );

        $payload = $request->getParsedBody();

        $cmd = new GenerateMessageCommand(
            $ws,
            $user,
            $conversation,
            $payload->model
        );

        $content = property_exists($payload, 'content')
            ? trim((string) $payload->content)
            : '';

        if ($content !== '') {
            $cmd->setPrompt($payload->content);
        }

        if (property_exists($payload, 'quote')) {
            $cmd->setQuote($payload->quote);
        }

        // Canvas comments arrive as a JSON list because several passages ride
        // on one message; the single `quote` field cannot hold a list.
        if (property_exists($payload, 'comments')) {
            $comments = is_string($payload->comments)
                ? json_decode($payload->comments, true)
                : $payload->comments;

            if (is_array($comments)) {
                $cmd->setComments($comments);
            }
        }

        if (property_exists($payload, 'reasoning')) {
            $reasoning = $payload->reasoning;
            $formBoolean = is_string($reasoning)
                ? strtolower(trim($reasoning))
                : null;

            if (is_bool($reasoning)) {
                $cmd->setReasoning($reasoning);
            } elseif (in_array($formBoolean, ['true', 'false'], true)) {
                $cmd->setReasoning($formBoolean === 'true');
            } else {
                $effort = Effort::tryFrom((string) $reasoning);
                if ($effort === null) {
                    throw new ValidationException(__('Invalid reasoning level.'), 'reasoning');
                }
                $cmd->setReasoning($effort);
            }
        }

        $assistant = null;

        if (property_exists($payload, 'assistant_id')) {
            $this->ac->denyUnlessGranted(
                Permission::ASSISTANT_USE,
                $user,
                $payload->assistant_id
            );

            $cmd->setAssistant($payload->assistant_id);
            $assistant = $this->findAssistant((string) $payload->assistant_id);
        }

        if (property_exists($payload, 'parent_id')) {
            $cmd->setParent($payload->parent_id);

            if (!property_exists($payload, 'assistant_id')) {
                try {
                    $parent = $conversation->findMessage(new Id(
                        (string) $payload->parent_id
                    ));
                } catch (MessageNotFoundException $error) {
                    throw new NotFoundException(previous: $error);
                }

                if ($parent->getRole() === MessageRole::ASSISTANT) {
                    $parent = $parent->getParent();
                }

                $inheritedAssistant = $parent?->getAssistant();
                if ($inheritedAssistant !== null) {
                    $this->ac->denyUnlessGranted(
                        Permission::ASSISTANT_USE,
                        $user,
                        $inheritedAssistant
                    );
                    $assistant = $inheritedAssistant;
                }
            }
        }

        if (property_exists($payload, 'work_folder_id') && $payload->work_folder_id) {
            $cmd->setWorkFolder($payload->work_folder_id);
        }

        // Answers to a clarifying-questions call left pending on parent_id.
        // Like `comments`, this is a list riding on a multipart field, so it
        // arrives JSON-encoded.
        if (property_exists($payload, 'answers')) {
            $answers = is_string($payload->answers)
                ? json_decode($payload->answers, true)
                : $payload->answers;

            if (is_array($answers)) {
                $cmd->setAnswers($answers);
            }
        }

        /** @var UploadedFileInterface[] */
        $files = $request->getUploadedFiles()['files'] ?? [];
        // Une image choisie dans la Bibliothèque suit le chemin d'une pièce jointe :
        // le modèle la voit, et un Agent lancé la reçoit parmi ses sources.
        $files = [...array_values($files), ...$this->libraryAttachments($payload, $ws, $user, $cmd)];
        if (count($files) > 10) {
            throw new ValidationException(__('You can attach up to 10 files.'), 'files');
        }
        $cmd->files = $files;

        /** @var UploadedFileInterface */
        $recording = $request->getUploadedFiles()['recording'] ?? null;

        if ($recording) {
            $cmd->recording = $recording;
        }

        // Refuse a bad upload here, as a 400 the composer can show next to
        // the file, rather than inside the event stream where it surfaced as
        // "generation failed, retry" (and a retry could never succeed).
        $this->assertUploadsAcceptable($files, $recording);

        if (!$cmd->prompt && !$cmd->parent && !$cmd->recording) {
            throw new ValidationException(
                __('Type a message or record audio before sending.'),
                'content'
            );
        }

        $idempotencyKey = trim($request->getHeaderLine('Idempotency-Key'));
        if ($idempotencyKey === '') {
            $idempotencyKey = Uuid::uuid7()->toString();
        } elseif (!Uuid::isValid($idempotencyKey)) {
            throw new ValidationException(
                __('The idempotency key must be a valid UUID.'),
                'Idempotency-Key'
            );
        }

        $runId = $idempotencyKey;
        if ($this->generationRuns !== null) {
            try {
                $run = $this->generationRuns->start(
                    $conversation,
                    $ws,
                    $user,
                    $idempotencyKey
                );
            } catch (GenerationInProgressException $th) {
                throw new HttpException(
                    'A response is already being generated for this conversation.',
                    StatusCode::CONFLICT,
                    previous: $th,
                    errorCode: 'generation_in_progress'
                );
            } catch (WorkspaceGenerationLimitException $th) {
                throw new HttpException(
                    __(
                        'This workspace already has %d generations running. Wait for one of them to finish.',
                        $th->limit
                    ),
                    StatusCode::TOO_MANY_REQUESTS,
                    previous: $th,
                    errorCode: 'too_many_generations'
                );
            }

            $runId = $run->id;
            $cmd->setGenerationRun(
                $run->id,
                $idempotencyKey,
                $run->status,
                $run->messageId
            );
        } else {
            $cmd->idempotencyKey = $idempotencyKey;
        }

        // La capacité, elle, ne se décide jamais dans le navigateur : elle
        // vient de la configuration publiée que le serveur vient d'autoriser.
        // Le mode d'autorisation, lui, est une décision de la personne pour
        // cette demande-ci ; le serveur le valide et le fige à la création.
        $authorizationMode = property_exists($payload, 'authorization_mode')
            && is_string($payload->authorization_mode) && $payload->authorization_mode !== ''
                ? $payload->authorization_mode
                : null;
        $cmd->authorizationMode = $authorizationMode;
        $cmd->agentId = property_exists($payload, 'agent_id') && is_string($payload->agent_id)
            && preg_match('/^[0-9a-f-]{36}$/i', $payload->agent_id) ? $payload->agent_id : null;
        // Le mode Image ou Vidéo du composeur : une liste sur un champ multipart, donc en JSON.
        if (property_exists($payload, 'studio')) {
            $studio = is_string($payload->studio) ? json_decode($payload->studio, true) : json_decode((string) json_encode($payload->studio), true);
            $cmd->studio = \Ai\Infrastructure\Services\StudioBrief::fromArray($studio)?->toArray();
        }
        $generator = $this->dispatcher->dispatch($cmd);

        $resp = (new Response())
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Connection', 'keep-alive')

            // Disable buffering for nginx servers to allow for streaming
            // This is required for the event stream to work
            ->withHeader('X-Accel-Buffering', 'no')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->withHeader('X-Generation-Run-Id', $runId);

        $stream = new CallbackStream(
            $this->callback(...),
            $generator
        );

        return $resp->withBody($stream);
    }

    private function findAssistant(string $id): ?AssistantEntity
    {
        if ($this->assistants === null) {
            return null;
        }

        try {
            return $this->assistants->ofId(new Id($id));
        } catch (AssistantNotFoundException) {
            throw new NotFoundException(param: 'assistant_id');
        }
    }

    private function getConversation(
        string $id,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ConversationEntity {
        try {
            $item = $this->libraryItems->ofId(new Id($id));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'cid');
        }

        if (
            !$item instanceof ConversationEntity
            || !$workspace->hasUser($user)
            || !$item->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'cid');
        }

        // Only someone who may edit the conversation may add to it -- which
        // also keeps a private-mode chat closed to every other session.
        try {
            ($this->libraryAccess ??= new LibraryItemAccessControl($this->dispatcher))
                ->denyUnlessGranted(
                    Permission::LIBRARY_ITEM_EDIT,
                    $user,
                    $item
                );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'cid');
        }

        if ($item->hasMeta('coach_runtime')) {
            throw new HttpException('This conversation is reserved for the Coach.', StatusCode::FORBIDDEN);
        }

        if ($item->hasMeta('brainstorm_module')) {
            $this->brainstorm->assertEnabled($workspace);
        }

        return $item;
    }

    /**
     * Same rules the generation handler applies, run before the stream opens
     * so the answer is a 400 with a field name instead of a stream error.
     *
     * @param UploadedFileInterface[] $files
     * @throws ValidationException
     */
    private function assertUploadsAcceptable(array $files, ?UploadedFileInterface $recording): void
    {
        if ($this->uploadPolicy === null) {
            return;
        }

        try {
            $validated = [];
            foreach ($files as $file) {
                $validated[] = $this->uploadPolicy->validate($file, UploadKind::CHAT);
            }
            $this->uploadPolicy->assertChatCollection($validated);
        } catch (UploadValidationException $error) {
            throw new ValidationException($error->userMessage(), 'files', previous: $error);
        }

        if ($recording === null) {
            return;
        }

        try {
            $this->uploadPolicy->validate($recording, UploadKind::AUDIO);
        } catch (UploadValidationException $error) {
            throw new ValidationException($error->userMessage(), 'recording', previous: $error);
        }
    }

    /**
     * @param Generator<int,StreamPartInterface|MessageEntity> $generator
     */
    private function callback(Generator $generator)
    {
        $this->streamer->stream($generator);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'model' => 'required|string',
            // Unbounded text was accepted: 400k characters cost two minutes
            // of tokenizer CPU per request and locked the conversation.
            'content' => 'sometimes|string|max:100000',
            'quote' => 'sometimes|string|max:100000',
            'reasoning' => 'sometimes',
            'comments' => 'sometimes',
            'assistant_id' => 'sometimes|uuid',
            'parent_id' => 'sometimes|uuid',
            'work_folder_id' => 'sometimes|uuid',
            'authorization_mode' => 'sometimes|string|max:20',
            'answers' => 'sometimes',
            'files' => 'sometimes|array',
            'files.*' => 'uploaded_file',
            'recording' => 'sometimes|uploaded_file',
        ]);
    }

    /**
     * Les images de la Bibliothèque jointes au message, relues comme des fichiers
     * envoyés : même accès que les Studios (lecture, même espace), rien de téléchargé
     * côté navigateur.
     *
     * @return list<UploadedFileInterface>
     */
    private function libraryAttachments(object $payload, WorkspaceEntity $ws, UserEntity $user, GenerateMessageCommand $cmd): array
    {
        $raw = $payload->library_item_ids ?? ($payload->{'library_item_ids[]'} ?? null);
        if ($raw === null || $raw === '' || !$this->libraryAccess || !$this->fileService) {
            return [];
        }

        $attachments = [];
        foreach (array_slice(array_values(array_unique(is_array($raw) ? $raw : [$raw])), 0, 10) as $value) {
            $id = is_scalar($value) ? trim((string) $value) : '';
            try {
                $item = Uuid::isValid($id) ? $this->libraryItems->ofId(new Id($id)) : null;
            } catch (LibraryItemNotFoundException) {
                $item = null;
            }
            $media = $item instanceof \Ai\Domain\Entities\VideoEntity || $item instanceof \Ai\Domain\Entities\SpeechEntity
                || $item instanceof \Ai\Domain\Entities\CompositionEntity;
            $file = $item instanceof \Ai\Domain\Entities\ImageEntity || $media ? $item->getOutputFile() : null;
            if (!$file || !$item->getWorkspace()->getId()->equals($ws->getId())) {
                throw new ValidationException(__('An item chosen from the Library can’t be found.'), 'library_item_ids');
            }
            try {
                $this->libraryAccess->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $item);
            } catch (NotFoundException) {
                throw new ValidationException(__('An item chosen from the Library can’t be found.'), 'library_item_ids');
            }
            // Une vidéo ou un son ne se lit pas dans le chat : il va tel quel, par son identifiant,
            // aux sources d'un Agent (qui revérifie l'accès), sans copie.
            if ($media) {
                $cmd->librarySources[] = (string) $item->getId();
                continue;
            }

            $contents = $this->fileService->getFileContents($file);
            $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents));
            $extension = match ($mime) { 'image/gif' => 'gif', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
                default => throw new ValidationException(__('An image chosen from the Library isn’t in a supported format.'), 'library_item_ids') };
            // Son nom dans la Bibliothèque, pour que l'Agent et la personne la reconnaissent.
            $name = trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', (string) ($item->getTitle()->value ?? ''))) ?: 'image';
            $stream = new \Laminas\Diactoros\Stream('php://temp', 'w+b');
            $stream->write($contents);
            $stream->rewind();
            $attachments[] = new \Laminas\Diactoros\UploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, mb_substr($name, 0, 80) . '.' . $extension, $mime);
        }

        return $attachments;
    }
}
