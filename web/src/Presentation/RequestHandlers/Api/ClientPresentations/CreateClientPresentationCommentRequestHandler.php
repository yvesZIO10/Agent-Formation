<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use Access\Domain\ValueObjects\AccessCapability;
use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/comments', method: RequestMethod::POST)]
final class CreateClientPresentationCommentRequestHandler extends ClientPresentationsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'message' => 'required|string',
            'block_id' => 'sometimes|nullable|string',
            'asset_type' => 'sometimes|nullable|string',
            'asset_id' => 'sometimes|nullable|string',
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
        $payload = (array) $request->getParsedBody();
        $name = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);
        $comment = new ClientPresentationCommentEntity(
            $presentation,
            $name ?: 'User',
            $user->requireContactEmail()->value,
            (string) $payload['message'],
            null,
            isset($payload['block_id']) ? (string) $payload['block_id'] : null,
            isset($payload['asset_type']) ? (string) $payload['asset_type'] : null,
            isset($payload['asset_id']) ? (string) $payload['asset_id'] : null,
            $user,
        );
        $this->comments->add($comment)->flush();

        return new JsonResponse(
            new \Presentation\Resources\Api\ClientPresentationCommentResource($comment),
            StatusCode::CREATED,
        );
    }
}
