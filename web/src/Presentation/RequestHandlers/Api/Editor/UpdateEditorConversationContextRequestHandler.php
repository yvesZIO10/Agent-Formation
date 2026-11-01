<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/conversation/[uuid:conversationId]/context', method: RequestMethod::PATCH)]
class UpdateEditorConversationContextRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private EntityManagerInterface $em
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'enabled' => 'required|boolean',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_READ
        );

        try {
            $item = $this->dispatcher->dispatch(
                new ReadLibraryItemCommand($request->getAttribute('conversationId'))
            );
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(param: 'conversationId', previous: $th);
        }

        if (!$item instanceof ConversationEntity) {
            throw new NotFoundException(param: 'conversationId');
        }

        $this->assertSameWorkspace($request, $item->getWorkspace());
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->accessControl->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $item);

        $linkedDocumentId = $item->getMeta('editor_document_id');
        if ($linkedDocumentId !== (string) $document->getId()) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $payload = (object) $request->getParsedBody();
        $item->addMeta('editor_document_context_enabled', (bool) $payload->enabled);
        $this->em->flush();

        return new JsonResponse(new ConversationResource($item, ['messages']));
    }
}
