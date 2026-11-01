<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\DateTimeResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/[uuid:id]/review', method: RequestMethod::GET)]
class ReadEditorReviewRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher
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
            'state' => $document->getEditorReviewState(),
            'version' => $document->getEditorReviewVersion(),
            'updated_at' => $document->getEditorReviewUpdatedAt()
                ? new DateTimeResource($document->getEditorReviewUpdatedAt())
                : null,
        ]);
    }
}
