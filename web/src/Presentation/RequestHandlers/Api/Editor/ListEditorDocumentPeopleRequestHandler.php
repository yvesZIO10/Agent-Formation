<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\CommentMentions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/** Who « @ » in a comment can name (e21): the workspace's people who can read the document. */
#[Route(path: '/[uuid:id]/people', method: RequestMethod::GET)]
final class ListEditorDocumentPeopleRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private CommentMentions $mentions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_COMMENT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse(['data' => array_map(
            static fn (UserEntity $person): array => ['id' => (string) $person->getId(), 'name' => CommentMentions::name($person)],
            array_values(array_filter($this->mentions->people($document, $user), static fn (UserEntity $person): bool => CommentMentions::name($person) !== ''))
        )]);
    }
}
