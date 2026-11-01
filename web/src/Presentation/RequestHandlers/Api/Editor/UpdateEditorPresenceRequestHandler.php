<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentCollaborationService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\EditorDocumentSessionResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/presence', method: RequestMethod::POST)]
final class UpdateEditorPresenceRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private EntityManagerInterface $em,
        private EditorDocumentCollaborationService $collaboration
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'tab_id' => 'required|string|max:80',
            'mode' => 'sometimes|string|in:viewing,editing',
            'focused_block_id' => 'sometimes|nullable|string|max:120',
            'selection_excerpt' => 'sometimes|nullable|string|max:240',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_READ
        );

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();

        $this->collaboration->touch(
            $document,
            $user,
            (string) $payload->tab_id,
            (string) ($payload->mode ?? 'viewing'),
            isset($payload->focused_block_id) ? (string) $payload->focused_block_id : null,
            isset($payload->selection_excerpt) ? (string) $payload->selection_excerpt : null
        );
        $this->em->flush();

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
