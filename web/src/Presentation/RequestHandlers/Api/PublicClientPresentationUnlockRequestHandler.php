<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Response\JsonResponse;
use Presentation\Security\ClientPresentationPasswordGuard;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\SortDirection;

// The password attempts are counted per client address, read behind trusted proxies (C2-33).
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/api/public/presentations/[*:token]/unlock', method: RequestMethod::POST)]
class PublicClientPresentationUnlockRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationPasswordGuard $passwordGuard,
        private ClientPresentationPublicAccess $publicAccess
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'password' => 'sometimes|nullable|string|max:255',
            'recipient_token' => 'sometimes|nullable|string',
        ]);

        try {
            $presentation = $this->presentations->ofPublicToken((string) $request->getAttribute('token'));
        } catch (ClientPresentationNotFoundException) {
            return new JsonResponse(['message' => __('Presentation not found.')], StatusCode::NOT_FOUND);
        }

        if (!$presentation->isPubliclyReadable()) {
            return new JsonResponse(['message' => __('Presentation unavailable.')], StatusCode::FORBIDDEN);
        }

        $payload = (object) ($request->getParsedBody() ?: []);
        // Essais ratés comptés par lien et par adresse (audit C2-33).
        $refusal = $this->passwordGuard->refusal($presentation, (string) ($payload->password ?? ''), $request);
        if ($refusal !== null) {
            return $refusal;
        }

        $this->recordOpen($presentation, $this->recipientForToken($presentation, (string) ($payload->recipient_token ?? '')));

        $commentResources = [];
        foreach ($this->comments->filterByPresentation($presentation)->sortByCreated(SortDirection::DESC) as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        return new JsonResponse($this->publicAccess->resource($presentation, $commentResources));
    }

    private function recipientForToken(ClientPresentationEntity $presentation, string $recipientToken): ?ClientPresentationRecipientEntity
    {
        $recipientToken = trim($recipientToken);
        if ($recipientToken === '') {
            return null;
        }

        try {
            $recipient = $this->recipients->ofToken($recipientToken);
        } catch (ClientPresentationRecipientNotFoundException) {
            return null;
        }

        return $recipient->getPresentation()->getId()->equals($presentation->getId())
            ? $recipient
            : null;
    }

    private function recordOpen(ClientPresentationEntity $presentation, ?ClientPresentationRecipientEntity $recipient): void
    {
        $metadata = $presentation->getMetadata();
        $analytics = is_array($metadata['analytics'] ?? null) ? $metadata['analytics'] : [];
        $analytics['link_opens'] = ((int) ($analytics['link_opens'] ?? 0)) + 1;
        $analytics['last_opened_at'] = date(DATE_ATOM);
        $presentation->setMetadata(array_replace($metadata, ['analytics' => $analytics]));

        $recipient?->markOpened();

        $this->presentations->flush();
    }
}
