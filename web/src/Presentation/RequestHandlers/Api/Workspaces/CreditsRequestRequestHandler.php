<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Notifications\Notifications;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;

/**
 * Crédit unifié, PR 4: a member refused for want of credit asks the owner to recharge, in one click. The owner gets an
 * e-mail with the button to the Subscription page; once an hour per member at most. With `cap`, the member reached
 * the cap the owner set for them: the e-mail asks to raise it.
 */
#[Route(path: '/[uuid:id]/credits/request', method: RequestMethod::POST)]
class CreditsRequestRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EmailService $emails,
        private PersistentRateLimiter $limiter,
        private CanonicalPublicUrl $publicUrls,
        private Notifications $notifications,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));
        $key = $workspace->getId()->getValue()->toString() . ':' . $user->getId()->getValue()->toString();
        if (!$this->limiter->consume('credits-request', $key, 1, 3600)->allowed) {
            throw new HttpException(
                message: 'The owner was already asked this hour.',
                statusCode: StatusCode::TOO_MANY_REQUESTS,
                errorCode: 'credits_request_sent',
            );
        }
        $isCap = !empty(((array) $request->getParsedBody())['cap'] ?? false);
        $memberName = trim((string) $user->getFirstName()->value . ' ' . (string) $user->getLastName()->value) ?: (string) $user->getEmail()?->value;
        $this->notifications->notify(
            $workspace->getOwner()->getId()->getValue()->toString(),
            $workspace->getId()->getValue()->toString(),
            $isCap ? 'credits_cap_request' : 'credits_request',
            $memberName,
            '/app/billing',
            $workspace->getName()->value,
        );
        $this->emails->sendTemplate(
            (string) $workspace->getOwner()->getEmail()?->value,
            '@emails/credits-request.twig',
            [
                'workspace_name' => $workspace->getName()->value,
                'member_name' => $memberName,
                'recharge_url' => $this->publicUrls->forPath('/app/billing'),
                // PR 4b: the member reached their own cap, not the company its credit.
                'cap' => $isCap,
            ],
        );

        return new JsonResponse(['sent' => true]);
    }
}
