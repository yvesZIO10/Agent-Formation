<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentCollaborationService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/presence/[*:tabId]', method: RequestMethod::DELETE)]
final class DeleteEditorPresenceRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
        private EditorDocumentCollaborationService $collaboration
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
        $this->collaboration->leave($document, $user, (string) $request->getAttribute('tabId'));
        $this->em->flush();

        return new JsonResponse([], StatusCode::NO_CONTENT);
    }
}
