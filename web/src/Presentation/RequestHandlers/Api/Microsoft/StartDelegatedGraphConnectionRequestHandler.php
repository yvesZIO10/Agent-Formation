<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphScopeSet;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;

#[Route(path: '/connections/[uuid:connection_id]/delegated/start', method: RequestMethod::GET)]
final class StartDelegatedGraphConnectionRequestHandler extends MicrosoftWorkspaceApi implements
    RequestHandlerInterface
{
    private const PROVIDER = 'microsoft_graph';
    private const CALLBACK_PATH = '/microsoft/graph/callback';

    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private OAuthTransactionStore $transactions,
        #[Inject('option.microsoft.graph.delegated.redirect_uri')]
        private ?string $redirectUri = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        $connection = $this->connections->findForWorkspaceAndId(
            $workspace->getId(),
            new Id((string) $request->getAttribute('connection_id')),
        );
        if ($connection === null || !$connection->isActive()) {
            throw new NotFoundException();
        }
        $clientId = $connection->getDelegatedClientId();
        if ($clientId === null || $this->redirectUri === null) {
            throw new NotFoundException();
        }

        $transaction = $this->transactions->beginWorkspaceScoped(
            self::PROVIDER,
            $workspace->getId(),
            $connection->getTenantId(),
            OAuthTransaction::INTENT_GRAPH_CONNECT,
            $operator,
        );
        $parameters = [
            'client_id' => $clientId->value,
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri,
            'response_mode' => 'query',
            'scope' => GraphScopeSet::delegated()->asOAuthValue(),
            'state' => $transaction->state,
            'nonce' => $transaction->nonce,
            'code_challenge' => $transaction->codeChallenge,
            'code_challenge_method' => 'S256',
            // Always let the person choose the professional account. This is
            // essential when several Microsoft sessions exist in the browser
            // and prevents an opaque loop on an identity linked elsewhere.
            'prompt' => 'select_account',
        ];
        $authorizationUrl = 'https://login.microsoftonline.com/'
            . $connection->getTenantId()->value
            . '/oauth2/v2.0/authorize?'
            . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $cookie = new OAuthTransactionCookie(
            $transaction->state,
            $transaction->browserBinding,
            $transaction->expiresAt,
            self::PROVIDER,
            self::CALLBACK_PATH,
        );

        return (new RedirectResponse($authorizationUrl))
            ->withHeader('Cache-Control', 'no-store')
            ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue());
    }
}
