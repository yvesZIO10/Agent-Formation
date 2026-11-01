<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
class UpdateClientPresentationRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|string|max:255',
            'content' => 'sometimes|array',
            'metadata' => 'sometimes|nullable|array',
            'review_status' => 'sometimes|string|in:open,requested,approved,changes_requested',
            'status' => 'sometimes|string|in:draft,published,disabled',
        ]);

        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class),
            \Access\Domain\ValueObjects\AccessCapability::EDIT,
        );
        $payload = (object) ($request->getParsedBody() ?: []);

        if (property_exists($payload, 'title')) {
            $presentation->setTitle((string) $payload->title);
        }

        if (property_exists($payload, 'content')) {
            $presentation->setContent($this->normalizeContent($payload->content));
        }

        if (property_exists($payload, 'metadata')) {
            $presentation->setMetadata(is_array($payload->metadata ?? null) ? $payload->metadata : null);
        }

        if (property_exists($payload, 'review_status')) {
            $presentation->setReviewStatus((string) $payload->review_status);
        }

        if (property_exists($payload, 'status') && $payload->status === ClientPresentationEntity::STATUS_DISABLED) {
            $presentation->disableShare();
        }

        $this->presentations->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }
}
