<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/conversation', method: RequestMethod::POST)]
class CreateEditorConversationRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $libraryItems,
        private EntityManagerInterface $em
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_READ
        );

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $externalId = new ExternalId(sprintf(
            'editor:document:%s:user:%s',
            $document->getId(),
            $user->getId()
        ));

        try {
            $existing = $this->libraryItems->ofExternalId($externalId);
            if ($existing instanceof ConversationEntity) {
                // What the agent makes here joins the document's folder (e12).
                if ($existing->getWorkFolder() === null && ($folder = $this->folderOf($document)) !== null) {
                    $existing->setWorkFolder($folder);
                    $this->em->flush();
                }
                // A meeting's report: the chat beside it can read the transcript too (01/11).
                if ($this->linkMeeting($existing, $document)) {
                    $this->em->flush();
                }

                return new JsonResponse(new ConversationResource($existing, ['messages']));
            }
        } catch (LibraryItemNotFoundException) {
        }

        $conversation = new ConversationEntity($document->getWorkspace(), $user);
        $conversation->setExternalId($externalId);
        $conversation->setTitle(new Title(
            trim('Editor - ' . (string) ($document->getTitle()->value ?? 'Document'))
        ));
        $conversation->addMeta('editor_document_id', (string) $document->getId());
        $conversation->addMeta('editor_document_context_enabled', true);
        $conversation->setWorkFolder($this->folderOf($document));
        $this->linkMeeting($conversation, $document);

        foreach (['work_folder_id', 'work_folder_parent_id', 'work_folder_task_id'] as $key) {
            $value = $document->getMeta($key);
            if (is_string($value) && trim($value) !== '') {
                $conversation->addMeta($key, trim($value));
            }
        }

        $this->libraryItems->add($conversation);
        $this->em->flush();

        return new JsonResponse(
            new ConversationResource($conversation, ['messages']),
            StatusCode::CREATED
        );
    }

    private function linkMeeting(ConversationEntity $conversation, \Ai\Domain\Entities\DocumentEntity $document): bool
    {
        $key = \Ai\Infrastructure\Services\Tools\MeetingTranscript::META;
        $meeting = $document->getMeta(\Ai\Application\Services\MeetingReportService::META);
        if (!is_string($meeting) || $conversation->getMeta($key) === $meeting) {
            return false;
        }
        $conversation->addMeta($key, $meeting);

        return true;
    }

    /** The document's folder: its column, or the folder it was written from, in the same workspace. */
    private function folderOf(\Ai\Domain\Entities\DocumentEntity $document): ?\WorkFolder\Domain\Entities\WorkFolderEntity
    {
        if ($document->getWorkFolder() !== null) {
            return $document->getWorkFolder();
        }

        $id = $document->getMeta('work_folder_id');
        if (!is_string($id) || trim($id) === '') {
            return null;
        }

        $folder = $this->em->find(\WorkFolder\Domain\Entities\WorkFolderEntity::class, new \Shared\Domain\ValueObjects\Id(trim($id)));

        return $folder instanceof \WorkFolder\Domain\Entities\WorkFolderEntity
            && $folder->getWorkspace()->getId()->equals($document->getWorkspace()->getId()) ? $folder : null;
    }
}
