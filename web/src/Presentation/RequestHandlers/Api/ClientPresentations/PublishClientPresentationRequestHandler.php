<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use DateTimeImmutable;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/publish', method: RequestMethod::POST)]
class PublishClientPresentationRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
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
            'expires_at' => 'sometimes|nullable|string',
            'password_enabled' => 'sometimes|boolean',
            'password' => 'sometimes|nullable|string|max:255',
            'branding_title' => 'sometimes|nullable|string|max:255',
            'branding_note' => 'sometimes|nullable|string|max:1000',
        ]);

        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class),
            \Access\Domain\ValueObjects\AccessCapability::PUBLISH,
        );
        $payload = (object) ($request->getParsedBody() ?: []);
        $expiresAt = null;

        if (property_exists($payload, 'expires_at') && trim((string) $payload->expires_at) !== '') {
            $expiresAt = new DateTimeImmutable((string) $payload->expires_at);
        }

        $this->mergeMetadata($presentation, [
            'share' => $this->shareMetadataFromPayload($presentation, $payload),
        ]);
        $this->recordPublishedVersion($presentation);

        $presentation->publish($expiresAt);
        $this->presentations->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }
}
