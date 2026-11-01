<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Application\Services\ClientPresentationReviewAudit;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/review-request', method: RequestMethod::POST)]
class RequestClientPresentationReviewRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    private CanonicalPublicUrl $publicUrls;

    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationReviewAudit $reviewAudit,
        private EmailService $email,
        ?CanonicalPublicUrl $publicUrls = null,
    ) {
        $this->publicUrls = $publicUrls ?? new CanonicalPublicUrl();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $workspace,
            $user,
            \Access\Domain\ValueObjects\AccessCapability::PUBLISH,
        );

        $recipients = $this->sentRecipients($presentation);
        if ($recipients === []) {
            return new JsonResponse(
                ['message' => __('Add a recipient to request approval.')],
                StatusCode::UNPROCESSABLE_ENTITY
            );
        }

        if ($presentation->getStatus() !== ClientPresentationEntity::STATUS_PUBLISHED) {
            $this->recordPublishedVersion($presentation);
        }
        $presentation->publish($presentation->getExpiresAt());
        $presentation->setReviewStatus(ClientPresentationEntity::REVIEW_REQUESTED);
        $this->reviewAudit->record(
            $presentation,
            ClientPresentationEntity::REVIEW_REQUESTED,
            'user',
            (string) $user->getId()
        );

        $invitations = [];
        foreach ($recipients as $recipient) {
            $recipientToken = $recipient->issueToken();
            $reviewTokens = $recipient->issueReviewTokens();
            $invitations[] = [
                'recipient' => $recipient,
                'public_url' => $this->reviewUrl($request, $presentation, $recipientToken, $reviewTokens),
            ];
        }

        // Persist the hashed capabilities before sending links that depend on
        // them. Raw tokens remain confined to this request's email payloads.
        $this->presentations->flush();

        foreach ($invitations as $invitation) {
            $recipient = $invitation['recipient'];
            $this->email->sendTemplate(
                $recipient->getEmail(),
                '@emails/client-presentation-review-request.twig',
                [
                    'presentation' => $presentation,
                    'recipient' => $recipient,
                    'sender' => $user,
                    'public_url' => $invitation['public_url'],
                ]
            );
        }

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }

    /**
     * @return ClientPresentationRecipientEntity[]
     */
    private function sentRecipients(ClientPresentationEntity $presentation): array
    {
        $recipients = [];
        foreach ($this->recipients->filterByPresentation($presentation) as $recipient) {
            if (!($recipient instanceof ClientPresentationRecipientEntity) || !$recipient->getSentAt()) {
                continue;
            }

            $key = strtolower($recipient->getEmail());
            $current = $recipients[$key] ?? null;
            if (!$current || $recipient->getSentAt() > $current->getSentAt()) {
                $recipients[$key] = $recipient;
            }
        }

        return array_values($recipients);
    }

    private function absoluteUrl(ServerRequestInterface $request, string $path): string
    {
        return $this->publicUrls->forPath($path);
    }

    /**
     * @param array{approved:string,changes_requested:string} $reviewTokens
     */
    private function reviewUrl(
        ServerRequestInterface $request,
        ClientPresentationEntity $presentation,
        string $recipientToken,
        array $reviewTokens
    ): string {
        $fragment = http_build_query([
            'recipient' => $recipientToken,
            'review_approved' => $reviewTokens[ClientPresentationEntity::REVIEW_APPROVED],
            'review_changes_requested' => $reviewTokens[ClientPresentationEntity::REVIEW_CHANGES_REQUESTED],
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->publicUrls->forPath(
            '/p/' . rawurlencode((string) $presentation->getPublicToken()),
            $fragment
        );
    }
}
