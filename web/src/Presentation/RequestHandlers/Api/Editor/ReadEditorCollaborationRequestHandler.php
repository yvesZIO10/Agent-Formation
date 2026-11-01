<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentCollaborationService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\EditorDocumentSessionResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/[uuid:id]/collaboration', method: RequestMethod::GET)]
final class ReadEditorCollaborationRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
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

        return new JsonResponse([
            'document_version' => $document->getEditorVersion(),
            'review_version' => $document->getEditorReviewVersion(),
            'sessions' => array_map(
                fn($session): EditorDocumentSessionResource => new EditorDocumentSessionResource($session),
                $this->collaboration->activeSessions($document)
            ),
        ]);
    }
}
