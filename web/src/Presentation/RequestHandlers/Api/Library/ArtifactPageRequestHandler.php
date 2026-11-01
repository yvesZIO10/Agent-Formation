<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Application\Services\CanvasDocuments;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ArtifactResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A Canvas document edited in the document editor (02/10): its page of the Library, opened in
 * the Canvas (`page`), written back as a new version of the document (`save`), or brought back
 * to the document when the changes are given up (`discard`). Whoever may edit the document.
 */
#[Route(path: '/[uuid:id]/page', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/page/[save|discard:action]', method: RequestMethod::POST)]
final class ArtifactPageRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $ac,
        private Dispatcher $dispatcher,
        private CanvasDocuments $pages,
        private ?\AgentWork\Application\DeliverableEdits $deliverableEdits = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute('id');

        try {
            $artifact = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }
        if (!$artifact instanceof ArtifactEntity) {
            throw new NotFoundException(param: 'id');
        }
        $this->ac->denyUnlessGranted(Permission::LIBRARY_ITEM_EDIT, $user, $artifact);

        $action = $request->getAttribute('action');
        $page = $action === null
            ? $this->pages->page($artifact, $request->getAttribute(WorkspaceEntity::class), $user)
            : $this->pages->find($artifact);
        if ($page === null) {
            throw new NotFoundException(param: 'id');
        }
        // Made by someone else, who keeps it to themselves: it cannot be opened here.
        if (!$this->ac->isGranted(Permission::LIBRARY_ITEM_EDIT, $user, $page)) {
            throw new HttpException(__('This document is being edited on a page you cannot open.'), StatusCode::FORBIDDEN);
        }

        if ($action === null) {
            return new JsonResponse(['id' => (string) $page->getId(), 'url' => '/app/editor/' . $page->getId() . '?embed=canvas']);
        }

        if ($action === 'discard') {
            $this->pages->discard($page, $artifact);

            return new JsonResponse(new ArtifactResource($artifact));
        }

        $markdown = $this->pages->markdown($page);
        if ($markdown !== (string) $artifact->getContent()->value) {
            $cmd = new UpdateLibraryItemCommand($id);
            $cmd->setContent($markdown);
            $artifact = $this->dispatcher->dispatch($cmd);
            // An Agent's deliverable edited in the chat's Canvas (measure, 26/09).
            $this->deliverableEdits?->record($artifact);
        }
        $this->pages->saved($page, $artifact);

        return new JsonResponse(new ArtifactResource($artifact));
    }
}
