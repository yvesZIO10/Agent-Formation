<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\CaptchaMiddleware;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Response\JsonResponse;
use Presentation\Security\ClientPresentationPasswordGuard;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;
use Shared\Infrastructure\Email\EmailService;

#[Middleware(ClientIpMiddleware::class)]
#[Middleware(CaptchaMiddleware::class)]
#[Route(path: '/api/public/presentations/[*:token]/comments', method: RequestMethod::POST)]
class PublicClientPresentationCommentRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    private const COMMENT_WINDOW_SECONDS = 600;
    private const COMMENT_WINDOW_LIMIT = 5;
    private const EMAIL_COOLDOWN_SECONDS = 30;
    private CanonicalPublicUrl $publicUrls;

    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationCommentRepositoryInterface $comments,
        private EmailService $email,
        private ClientPresentationPasswordGuard $passwordGuard,
        private ClientPresentationPublicAccess $publicAccess,
        private CacheInterface $cache,
        ?CanonicalPublicUrl $publicUrls = null,
    ) {
        $this->publicUrls = $publicUrls ?? new CanonicalPublicUrl();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:120',
            'email' => 'required|string|max:254',
            'message' => 'sometimes|nullable|string|max:4000',
            'annotations' => 'sometimes|nullable|array',
            'website' => 'sometimes|nullable|string|max:255',
            'captcha-token' => 'sometimes|nullable|string',
            'recipient_token' => 'sometimes|nullable|string',
            'password' => 'sometimes|nullable|string|max:255',
            'block_id' => 'sometimes|nullable|string|max:128',
            'asset_type' => 'sometimes|nullable|string|max:64',
            'asset_id' => 'sometimes|nullable|string|max:128',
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
        if (trim((string) ($payload->website ?? '')) !== '') {
            return new JsonResponse(['ok' => true], StatusCode::OK);
        }

        // Essais ratés comptés par lien et par adresse (audit C2-33).
        $refusal = $this->passwordGuard->refusal($presentation, (string) ($payload->password ?? ''), $request);
        if ($refusal !== null) {
            return $refusal;
        }

        // Points placed on a render (e26) need the render they were placed on; their numbered remarks
        // follow the comment's own words, so the e-mail and the bell read them too.
        $annotations = ClientPresentationCommentEntity::cleanAnnotations(json_decode(json_encode($payload->annotations ?? null), true));
        $message = trim((string) ($payload->message ?? ''));
        if ($annotations !== null && trim((string) ($payload->block_id ?? '')) === '') {
            throw new ValidationException(__('Points can only be placed on a picture or a video.'), 'annotations');
        }
        if ($annotations !== null) {
            $message = ($message === '' ? '' : $message . "\n\n") . implode("\n", array_map(fn (array $point, int $n) => ($n + 1) . '. '
                . ($point['t'] !== null ? sprintf('(%d:%02d) ', intdiv((int) $point['t'], 60), (int) $point['t'] % 60) : '')
                . $point['text'], $annotations, array_keys($annotations)));
        }
        if ($message === '') {
            throw new ValidationException(__('Write your comment.'), 'message');
        }

        $email = trim((string) ($payload->email ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException(__('Invalid email address.'), 'email');
        }

        if (!$this->allowComment($presentation->getPublicToken() ?: '', $email, $this->clientIp($request))) {
            return new JsonResponse(
                ['message' => __('Too many comments sent. Try again in a few minutes.')],
                StatusCode::TOO_MANY_REQUESTS
            );
        }

        $blockId = null;
        $assetType = null;
        $assetId = null;
        $requestedBlockId = trim((string) ($payload->block_id ?? ''));
        if ($requestedBlockId !== '') {
            [$blockId, $assetType, $assetId] = $this->publicAccess->validateCommentTarget(
                $presentation,
                $requestedBlockId,
                isset($payload->asset_id) ? (string) $payload->asset_id : null,
                isset($payload->asset_type) ? (string) $payload->asset_type : null
            );

            if ($blockId === null) {
                return new JsonResponse(
                    ['message' => __('The section you commented on can’t be found.')],
                    StatusCode::UNPROCESSABLE_ENTITY
                );
            }
        }

        $recipient = null;
        $recipientToken = trim((string) ($payload->recipient_token ?? ''));
        if ($recipientToken !== '') {
            try {
                $candidate = $this->recipients->ofToken($recipientToken);
                if ($candidate->getPresentation()->getId()->equals($presentation->getId())) {
                    $recipient = $candidate;
                }
            } catch (ClientPresentationRecipientNotFoundException) {
                $recipient = null;
            }
        }

        $comment = new ClientPresentationCommentEntity(
            $presentation,
            trim((string) $payload->name),
            $email,
            $message,
            $recipient,
            $blockId,
            $assetType,
            $assetId
        );
        if ($annotations !== null && in_array($assetType, ['image', 'video'], true)) {
            $comment->setAnnotations($annotations);
        }

        $this->comments->add($comment)->flush();
        $this->notifyOwner($request, $presentation, $comment, $email, $message);

        return new JsonResponse(
            $this->publicAccess->publicComment((new ClientPresentationCommentResource($comment))->jsonSerialize()),
            StatusCode::CREATED
        );
    }

    private function absoluteUrl(ServerRequestInterface $request, string $path): string
    {
        return $this->publicUrls->forPath($path);
    }

    private function clientIp(ServerRequestInterface $request): string
    {
        return (string) ($request->getAttribute(ClientIpMiddleware::class) ?: 'unknown');
    }

    private function allowComment(string $token, string $email, string $ip): bool
    {
        $key = 'client_presentation.comment.count.' . sha1($token . '|' . $ip . '|' . strtolower($email));
        $count = (int) $this->cache->get($key, 0);
        if ($count >= self::COMMENT_WINDOW_LIMIT) {
            return false;
        }

        $this->cache->set($key, $count + 1, self::COMMENT_WINDOW_SECONDS);
        return true;
    }

    private function notifyOwner(
        ServerRequestInterface $request,
        ClientPresentationEntity $presentation,
        ClientPresentationCommentEntity $comment,
        string $authorEmail,
        string $message
    ): void {
        $key = 'client_presentation.comment.email.' . sha1(
            (string) $presentation->getId() . '|' . strtolower($authorEmail)
        );
        if ($this->cache->get($key, false)) {
            return;
        }

        // In the owner's bell (e21), in their language.
        $owner = $presentation->getUser();
        \Application::make(\Shared\Infrastructure\Notifications\Notifications::class)->notify(
            (string) $owner->getId(),
            (string) $presentation->getWorkspace()->getId(),
            'client_comment',
            \Application::make(\Shared\Infrastructure\I18n\LocaleTranslator::class)->within(
                $owner->getLanguage()->value,
                fn (): string => __('New client feedback on :title', [':title' => (string) $presentation->getTitle()])
            ),
            '/app/presentations/' . (string) $presentation->getId(),
            $message
        );

        $this->email->sendTemplate(
            $presentation->getUser()->requireContactEmail()->value,
            '@emails/client-presentation-feedback.twig',
            [
                'presentation' => $presentation,
                'comment' => $comment,
                'presentation_url' => $this->absoluteUrl(
                    $request,
                    '/app/presentations/' . (string) $presentation->getId()
                ),
                'locale' => $presentation->getUser()->getLanguage()->value,
            ]
        );

        $this->cache->set($key, true, self::EMAIL_COOLDOWN_SECONDS);
    }
}
