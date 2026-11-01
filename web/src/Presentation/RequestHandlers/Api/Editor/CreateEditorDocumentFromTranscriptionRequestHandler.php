<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/from-transcription', method: RequestMethod::POST)]
class CreateEditorDocumentFromTranscriptionRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $em,
        private LibraryItemReadPolicy $libraryReadPolicy,
        ?EditorDocumentFormatter $formatter = null
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'transcription_id' => 'required|uuid',
        ]);

        $payload = (object) $request->getParsedBody();

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $transcription = $this->readTranscription((string) $payload->transcription_id);

        if (!$transcription->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'transcription_id');
        }

        try {
            $this->accessControl->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $transcription
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'transcription_id');
        }

        if (!$this->libraryReadPolicy->isGranted($user, $transcription, $workspace)) {
            throw new NotFoundException(param: 'transcription_id');
        }

        $externalId = new ExternalId(sprintf(
            'editor:transcription:%s:user:%s',
            $transcription->getId(),
            $user->getId()
        ));

        try {
            $existing = $this->documents->ofExternalId($externalId);
            if ($existing instanceof DocumentEntity) {
                return new JsonResponse(
                    new EditorDocumentResource($existing, $this->formatter)
                );
            }
        } catch (LibraryItemNotFoundException) {
        }

        $content = trim($transcription->getContent()->text);

        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model($transcription->getModel()->value),
            new Title($transcription->getTitle()->value)
        );
        $document->setExternalId($externalId);
        $document->setContent(new Content($content));
        $document->setEditorValue($this->formatter->markdownToEditorValue($content));

        $this->documents->add($document);
        $this->em->flush();

        return new JsonResponse(
            new EditorDocumentResource($document, $this->formatter),
            StatusCode::CREATED
        );
    }

    private function readTranscription(string $id): TranscriptionEntity
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand(new Id($id)));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'transcription_id');
        }

        if ($item instanceof TranscriptionEntity) {
            return $item;
        }

        throw new NotFoundException(param: 'transcription_id');
    }
}
