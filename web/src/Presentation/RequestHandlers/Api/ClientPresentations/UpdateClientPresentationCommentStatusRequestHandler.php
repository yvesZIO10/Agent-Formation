<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use ClientPresentation\Domain\Exceptions\ClientPresentationCommentNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/comments/[uuid:comment_id]', method: RequestMethod::PATCH)]
class UpdateClientPresentationCommentStatusRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private AccessDecisionService $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'sometimes|string|in:open,resolved',
            'message' => 'sometimes|string',
        ]);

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
        } catch (ClientPresentationCommentNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if (!$comment->getPresentation()->getId()->equals($presentation->getId())) {
            throw new NotFoundException();
        }

        $payload = (object) ($request->getParsedBody() ?: []);
        if (!property_exists($payload, 'status') && !property_exists($payload, 'message')) {
            throw new \Presentation\Validation\ValidationException(
                __('A status or message is required.'),
                'status',
            );
        }

        $manager = $this->access->decide($user, $presentation)->role?->includes(AccessRole::MANAGER) ?? false;
        if (property_exists($payload, 'status')) {
            if (!$manager) {
                throw new HttpException(statusCode: \Easy\Http\Message\StatusCode::FORBIDDEN);
            }
            ((string) $payload->status) === 'resolved'
                ? $comment->resolve()
                : $comment->reopen();
        }
        if (property_exists($payload, 'message')) {
            $ownsComment = $comment->getAuthorUser()?->getId()->equals($user->getId()) ?? false;
            if (!$manager && !$ownsComment) {
                throw new HttpException(statusCode: \Easy\Http\Message\StatusCode::FORBIDDEN);
            }
            $comment->setMessage((string) $payload->message);
        }

        $this->comments->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }
}
