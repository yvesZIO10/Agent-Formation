<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Exceptions\WorkFolderContactNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/send', method: RequestMethod::POST)]
class SendClientPresentationRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    private CanonicalPublicUrl $publicUrls;

    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private WorkFolderContactRepositoryInterface $contacts,
        private EmailService $email,
        ?CanonicalPublicUrl $publicUrls = null,
    ) {
        $this->publicUrls = $publicUrls ?? new CanonicalPublicUrl();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'contact_id' => 'sometimes|nullable|string',
            'name' => 'sometimes|nullable|string|max:255',
            'email' => 'sometimes|nullable|string|max:255',
        ]);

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
        if ($presentation->getStatus() !== ClientPresentationEntity::STATUS_PUBLISHED) {
            $this->recordPublishedVersion($presentation);
        }
        $presentation->publish($presentation->getExpiresAt());

        $payload = (object) ($request->getParsedBody() ?: []);
        $contact = $this->contact($payload, $presentation);
        $name = $contact?->getName() ?: trim((string) ($payload->name ?? ''));
        $email = $contact?->getEmail() ?: trim((string) ($payload->email ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException(__('Invalid email address.'), 'email');
        }

        $recipient = new ClientPresentationRecipientEntity($presentation, $name ?: $email, $email, $contact);
        $recipientToken = $recipient->getIssuedToken() ?? $recipient->issueToken();
        $reviewTokens = $recipient->issueReviewTokens();
        $this->recipients->add($recipient)->flush();

        // Marked as sent only once the transport took the message; otherwise
        // the owner is told and can send again (audit C2-37).
        try {
            $this->email->sendTemplateOrFail(
                $recipient->getEmail(),
                '@emails/client-presentation-share.twig',
                [
                    'presentation' => $presentation,
                    'recipient' => $recipient,
                    'sender' => $user,
                    'public_url' => $this->reviewUrl($request, $presentation, $recipientToken, $reviewTokens),
                ]
            );
        } catch (\Throwable) {
            return new JsonResponse(
                ['message' => __('The e-mail could not be sent. Try again in a moment.')],
                StatusCode::BAD_GATEWAY
            );
        }

        $recipient->markSent();
        $this->recipients->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }

    private function contact(object $payload, ClientPresentationEntity $presentation): ?WorkFolderContactEntity
    {
        $contactId = trim((string) ($payload->contact_id ?? ''));
        if ($contactId === '') {
            return null;
        }

        try {
            $contact = $this->contacts->ofId(new Id($contactId));
        } catch (WorkFolderContactNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        $folder = $presentation->getFolder();
        $allowedFolderIds = [(string) $folder->getId()];
        foreach ($folder->getAncestors() as $ancestor) {
            $allowedFolderIds[] = (string) $ancestor->getId();
        }

        if (!in_array((string) $contact->getFolder()->getId(), $allowedFolderIds, true)) {
            throw new NotFoundException();
        }

        return $contact;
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
