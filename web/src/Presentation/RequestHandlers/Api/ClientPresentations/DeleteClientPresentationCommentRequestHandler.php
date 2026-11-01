<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use ClientPresentation\Domain\Exceptions\ClientPresentationCommentNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/comments/[uuid:comment_id]', method: RequestMethod::DELETE)]
final class DeleteClientPresentationCommentRequestHandler extends ClientPresentationsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private AccessDecisionService $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $user,
            AccessCapability::COMMENT,
        );
        try {
            $comment = $this->comments->ofId(new Id((string) $request->getAttribute('comment_id')));
        } catch (ClientPresentationCommentNotFoundException $exception) {
            throw new NotFoundException(previous: $exception);
        }
        if (!$comment->getPresentation()->getId()->equals($presentation->getId())) {
            throw new NotFoundException();
        }
        $manager = $this->access->decide($user, $presentation)->role?->includes(AccessRole::MANAGER) ?? false;
        if (!$manager && !$comment->getAuthorUser()?->getId()->equals($user->getId())) {
            throw new HttpException(statusCode: \Easy\Http\Message\StatusCode::FORBIDDEN);
        }
        $this->comments->remove($comment)->flush();

        return new JsonResponse(['deleted' => true]);
    }
}
