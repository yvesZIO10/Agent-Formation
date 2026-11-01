<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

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
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Response\JsonResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/p/[*:token]', method: RequestMethod::GET)]
class ClientPresentationPublicView extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationPublicAccess $publicAccess
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $presentation = $this->presentations->ofPublicToken((string) $request->getAttribute('token'));
        } catch (ClientPresentationNotFoundException) {
            return $this->notFound();
        }

        if (!$presentation->isPubliclyReadable()) {
            return new JsonResponse(
                ['error' => 'Client presentation link is not active.'],
                StatusCode::FORBIDDEN,
                ['Cache-Control' => 'no-store']
            );
        }

        $recipientToken = trim((string) ($request->getQueryParams()['recipient'] ?? ''));
        $recipient = $this->recipientForToken($presentation, $recipientToken);
        $recipientPayload = $this->recipientPayload($recipient, $recipientToken);

        if ($this->requiresPassword($presentation->getMetadata())) {
            return new ViewResponse(
                '/templates/client-presentation-public.twig',
                [
                    'presentation' => [
                        'title' => $presentation->getTitle(),
                        'folder' => ['name' => $presentation->getFolder()->getName()],
                        'requires_password' => true,
                        'share_options' => [
                            'password_enabled' => true,
                            'branding_title' => (string) (
                                $presentation->getMetadata()['share']['branding_title'] ?? ''
                            ),
                            'branding_note' => (string) ($presentation->getMetadata()['share']['branding_note'] ?? ''),
                        ],
                    ],
                    'recipient' => $recipientPayload,
                ],
                StatusCode::OK,
                ['Cache-Control' => 'no-store']
            );
        }

        $this->recordOpen($presentation, $recipient);
        $this->presentations->flush();

        $commentResources = [];
        foreach ($this->comments->filterByPresentation($presentation) as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        return new ViewResponse(
            '/templates/client-presentation-public.twig',
            [
                'presentation' => $this->publicAccess->resource($presentation, $commentResources),
                'recipient' => $recipientPayload,
            ],
            StatusCode::OK,
            ['Cache-Control' => 'no-store']
        );
    }

    private function notFound(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'Client presentation not found.'],
            StatusCode::NOT_FOUND,
            ['Cache-Control' => 'no-store']
        );
    }

    private function requiresPassword(array $metadata): bool
    {
        return trim((string) ($metadata['share']['password_hash'] ?? '')) !== '';
    }

    private function recipientForToken(
        ClientPresentationEntity $presentation,
        string $recipientToken
    ): ?ClientPresentationRecipientEntity {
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

    private function recipientPayload(
        ?ClientPresentationRecipientEntity $recipient,
        string $recipientToken
    ): ?array {
        if (!$recipient) {
            return null;
        }

        return [
            'token' => $recipientToken,
            'name' => $recipient->getName(),
            'email' => $recipient->getEmail(),
            'review_token_expires_at' => $recipient->getReviewTokenExpiresAt()?->format(DATE_ATOM),
        ];
    }

    private function recordOpen(
        ClientPresentationEntity $presentation,
        ?ClientPresentationRecipientEntity $recipient
    ): void {
        $metadata = $presentation->getMetadata();
        $analytics = is_array($metadata['analytics'] ?? null) ? $metadata['analytics'] : [];
        $analytics['link_opens'] = ((int) ($analytics['link_opens'] ?? 0)) + 1;
        $analytics['last_opened_at'] = date(DATE_ATOM);
        $presentation->setMetadata(array_replace($metadata, ['analytics' => $analytics]));

        $recipient?->markOpened();
    }
}
