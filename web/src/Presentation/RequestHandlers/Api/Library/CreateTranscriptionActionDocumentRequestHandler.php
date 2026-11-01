<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\TranscriptionActionDocumentService;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/actions', method: RequestMethod::POST)]
class CreateTranscriptionActionDocumentRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private TranscriptionActionDocumentService $service,
        ?EditorDocumentFormatter $formatter = null,
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'action' => 'required|string|in:' . implode(',', TranscriptionWorkspaceAction::values()),
            'into_page' => 'sometimes|boolean',
        ]);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();

        $action = TranscriptionWorkspaceAction::tryFrom((string) $payload->action);
        if (!$action) {
            throw new ValidationException('Invalid transcription action.', 'action');
        }

        $transcription = $this->readTranscription((string) $request->getAttribute('id'));

        if (!$transcription->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'id');
        }

        try {
            $this->accessControl->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $transcription
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        // A document that recorded the meeting takes the text in its page (e09).
        if (!empty($payload->into_page)) {
            try {
                $text = $this->service->textFor($transcription, $action, $workspace, $user);
            } catch (LibraryItemNotFoundException) {
                throw new NotFoundException(param: 'id');
            }

            return new JsonResponse([
                'object' => 'transcription_action',
                'action' => $action->value,
                'markdown' => $text,
                'editor_value' => $this->formatter->markdownToEditorValue($text),
            ]);
        }

        try {
            $result = $this->service->createOrFind(
                $transcription,
                $action,
                $workspace,
                $user
            );
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        return new JsonResponse(
            new EditorDocumentResource($result['document'], $this->formatter),
            $result['created'] ? StatusCode::CREATED : StatusCode::OK
        );
    }

    private function readTranscription(string $id): TranscriptionEntity
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand(new Id($id)));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        if ($item instanceof TranscriptionEntity) {
            return $item;
        }

        throw new NotFoundException(param: 'id');
    }
}
