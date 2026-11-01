<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Infrastructure\Identity\MicrosoftSsoIdentityProvider;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;

/** Product-facing owner setup: Microsoft discovers the signed tenant. */
#[Route(path: '/setup/start', method: RequestMethod::GET)]
final class StartWorkspaceMicrosoftSetupRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private IdentityProviderFactoryInterface $providers,
        private OAuthTransactionStore $transactions,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $owner */
        $owner = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $owner,
            (string) $request->getAttribute('workspace_id'),
        );
        $provider = $this->providers->getIdentityProvider('microsoft');
        if (!$provider instanceof MicrosoftSsoIdentityProvider) {
            throw new \RuntimeException('Microsoft connection is unavailable.');
        }
        $transaction = $this->transactions->beginWorkspaceMicrosoftSetup(
            'microsoft',
            $workspace->getId(),
            $owner,
        );
        $cookie = new OAuthTransactionCookie(
            $transaction->state,
            $transaction->browserBinding,
            $transaction->expiresAt,
            'microsoft',
        );

        return (new RedirectResponse($provider->getAuthUrl($transaction)))
            ->withHeader('Cache-Control', 'no-store')
            ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue());
    }
}
