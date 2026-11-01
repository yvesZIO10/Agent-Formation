<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/from-message', method: RequestMethod::POST)]
class CreateEditorDocumentFromMessageRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private Validator $validator,
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $em,
        private LibraryItemAccessControl $libraryAccess,
        private LibraryItemReadPolicy $libraryReadPolicy,
        ?EditorDocumentFormatter $formatter = null
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'message_id' => 'required|uuid',
            'title' => 'sometimes|nullable|string|max:255',
        ]);

        $payload = (object) $request->getParsedBody();

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $message = $this->em->find(MessageEntity::class, new Id((string) $payload->message_id));
        if (!$message instanceof MessageEntity) {
            throw new NotFoundException(param: 'message_id');
        }

        $conversation = $message->getConversation();
        if (!$conversation->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'message_id');
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $conversation
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'message_id');
        }

        // The domain policy is deliberately evaluated again immediately before
        // this transformation's repository and persistence side effects.
        if (!$this->libraryReadPolicy->isGranted($user, $conversation, $workspace)) {
            throw new NotFoundException(param: 'message_id');
        }

        if ($message->getRole() !== MessageRole::ASSISTANT) {
            throw new HttpException(
                'Only assistant messages can be opened in the editor.',
                StatusCode::UNPROCESSABLE_ENTITY,
                'message_id'
            );
        }

        $externalId = new ExternalId(sprintf(
            'editor:message:%s:user:%s',
            $message->getId(),
            $user->getId()
        ));

        try {
            $existing = $this->documents->ofExternalId($externalId);
            if ($existing instanceof DocumentEntity) {
                if ($this->copyWorkFolderContext($message, $existing)) {
                    $this->em->flush();
                }

                return new JsonResponse(
                    new EditorDocumentResource($existing, $this->formatter)
                );
            }
        } catch (LibraryItemNotFoundException) {
        }

        $markdown = $this->messageMarkdown($message);
        $title = (string) (
            $payload->title
            ?? $conversation->getTitle()->value
            ?? $this->titleFromMarkdown($markdown)
            ?? 'Assistant message'
        );

        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model($message->getModel()->value),
            new Title($title)
        );
        $document->setExternalId($externalId);
        $document->setContent(new Content($markdown));
        $document->setEditorValue($this->formatter->markdownToEditorValue($markdown));
        $this->copyWorkFolderContext($message, $document);

        $message->addLibraryItem($document);
        $this->documents->add($document);
        $this->em->flush();

        return new JsonResponse(
            new EditorDocumentResource($document, $this->formatter),
            StatusCode::CREATED
        );
    }

    private function copyWorkFolderContext(MessageEntity $message, DocumentEntity $document): bool
    {
        $changed = false;
        $conversation = $message->getConversation();

        // In the folder itself, not only its name: the page then inherits the folder's sharing (e19).
        if ($document->getWorkFolder() === null && $conversation->getWorkFolder() !== null) {
            $document->setWorkFolder($conversation->getWorkFolder());
            $changed = true;
        }

        foreach (
            [
                'work_folder_id',
                'work_folder_name',
                'work_folder_parent_id',
                'work_folder_parent_name',
            ] as $key
        ) {
            $value = $conversation->getMeta($key);
            if (!is_string($value) || trim($value) === '') {
                continue;
            }

            $value = trim($value);
            if ($document->getMeta($key) === $value) {
                continue;
            }

            $document->addMeta($key, $value);
            $changed = true;
        }

        $sourceTaskId = $conversation->getMeta('work_folder_task_id');
        if (
            is_string($sourceTaskId)
            && trim($sourceTaskId) !== ''
            && $document->getMeta('work_folder_source_task_id') !== trim($sourceTaskId)
        ) {
            $document->addMeta('work_folder_source_task_id', trim($sourceTaskId));
            $changed = true;
        }

        return $changed;
    }

    private function messageMarkdown(MessageEntity $message): string
    {
        $raw = (string) ($message->getContent()->value ?? '');
        $raw = preg_replace('/<think\b[^>]*>.*?<\/think>/su', '', $raw) ?? $raw;
        $raw = preg_replace('/<tool\b[^>]*>.*?<\/tool>/su', '', $raw) ?? $raw;

        return trim($raw);
    }

    private function titleFromMarkdown(string $markdown): ?string
    {
        $lines = preg_split('/\R/u', $markdown) ?: [];
        foreach ($lines as $line) {
            $line = trim(preg_replace('/^#{1,6}\s+/u', '', $line) ?? $line);
            if ($line !== '') {
                return mb_substr($line, 0, 80);
            }
        }

        return null;
    }
}
