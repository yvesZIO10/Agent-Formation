<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\MicrosoftTokenEndpointException;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Microsoft\Application\Security\MicrosoftDelegatedConsentException;
use Microsoft\Application\Security\MicrosoftOidcClaimsValidator;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\GraphScopeSet;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\RedirectResponse;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;

#[Route(path: '/microsoft/graph/callback', method: RequestMethod::GET)]
final class MicrosoftDelegatedGraphCallbackRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    private const PROVIDER = 'microsoft_graph';
    private const CALLBACK_PATH = '/microsoft/graph/callback';

    public function __construct(
        private OAuthTransactionStore $transactions,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private MicrosoftTokenEndpointInterface $endpoint,
        private GraphClientAssertionProviderInterface $assertions,
        private MicrosoftOidcClaimsValidator $claimsValidator,
        private TokenVaultInterface $vault,
        private EntityManagerInterface $entityManager,
        private WorkspaceAccessControl $workspaceAccess,
        private ?SecurityAuditTrail $audit = null,
        #[Inject('option.microsoft.graph.delegated.redirect_uri')]
        private ?string $redirectUri = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $state = $query['state'] ?? null;
        $code = $query['code'] ?? null;
        $user = $request->getAttribute(UserEntity::class);
        $returnPath = '/app/chat';
        if (!is_string($state) || $state === '') {
            return new RedirectResponse($this->returnUrl($returnPath, 'connection_expired'));
        }
        $browserBinding = OAuthTransactionCookie::valueFromRequest($request, $state);
        if ($browserBinding === null) {
            return new RedirectResponse($this->returnUrl($returnPath, 'connection_expired'));
        }
        $cleanup = new OAuthTransactionCookie(
            $state,
            $browserBinding,
            new \DateTimeImmutable('@1'),
            self::PROVIDER,
            self::CALLBACK_PATH,
        );

        try {
            $transaction = $this->transactions->consume($state, self::PROVIDER, $browserBinding);
            if (!$user instanceof UserEntity || $user->getStatus() !== Status::ACTIVE) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::TRANSACTION);
            }
            if (
                $transaction->intent !== OAuthTransaction::INTENT_GRAPH_CONNECT
                || $transaction->expectedWorkspaceId === null
                || $transaction->expectedTenantId === null
                || $transaction->nonce === null
                || $this->redirectUri === null
            ) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::TRANSACTION);
            }
            if ($transaction->linkUserId === null || !$transaction->linkUserId->equals($user->getId())) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH);
            }
            $connection = $this->connections->findForWorkspaceAndTenant(
                $transaction->expectedWorkspaceId,
                $transaction->expectedTenantId,
            );
            if ($connection !== null && $connection->getWorkspace()->getOwner()->getId()->equals($user->getId())) {
                $returnPath = '/app/workspace/microsoft';
            }
            // Back to the conversation or page the link was started from.
            $returnPath = \Presentation\RequestHandlers\Api\Microsoft\StartWorkspaceMicrosoftLinkRequestHandler::safeReturnPath(
                $request->getCookieParams()[\Presentation\RequestHandlers\Api\Microsoft\StartWorkspaceMicrosoftLinkRequestHandler::RETURN_COOKIE] ?? null,
            ) ?? $returnPath;
            if ($connection === null || !$connection->isActive() || $connection->getDelegatedClientId() === null) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::CONNECTION);
            }
            if (!is_string($code) || trim($code) === '') {
                $reason = ($query['error'] ?? null) === 'access_denied'
                    ? 'consent_cancelled'
                    : 'microsoft_rejected';
                return (new RedirectResponse($this->returnUrl($returnPath, $reason)))
                    ->withAddedHeader('Set-Cookie', $cleanup->toHeaderValue(true));
            }
            // Consent can take minutes. Recheck access before exchanging tokens
            // because the user may have been removed from this workspace.
            $this->workspaceAccess->denyUnlessGranted(
                Permission::WORKSPACE_READ,
                $user,
                $connection->getWorkspace(),
            );
            $clientId = $connection->getDelegatedClientId();
            $tokenUrl = 'https://login.microsoftonline.com/'
                . $transaction->expectedTenantId->value
                . '/oauth2/v2.0/token';
            $result = $this->endpoint->exchangeDelegatedCode(
                $transaction->expectedTenantId,
                $clientId,
                $this->assertions->assertionFor(
                    GraphAccessMode::DELEGATED,
                    $transaction->expectedTenantId,
                    $clientId,
                    $tokenUrl,
                ),
                $code,
                $transaction->codeVerifier,
                $this->redirectUri,
                GraphScopeSet::delegated(),
            );
            if ($result->idToken === null || $result->refreshToken === null) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::TOKEN);
            }
            $claims = $this->claimsValidator->validate(
                $result->idToken,
                $clientId->value,
                $transaction->nonce,
                $transaction->expectedTenantId,
                false,
            );
            if (!GraphScopeSet::acceptsDelegatedTokenScopes($result->scopes)) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::PERMISSIONS);
            }
            $loginIdentity = $this->entityManager
                ->getRepository(FederatedIdentityEntity::class)
                ->findOneBy(['user' => $user, 'provider' => 'microsoft']);
            $expectedLoginSubject = strtolower(
                $claims->tenantId->value . ':' . $claims->objectId->value,
            );
            if (
                $loginIdentity instanceof FederatedIdentityEntity
                && !hash_equals($loginIdentity->getSubject(), $expectedLoginSubject)
            ) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH);
            }
            $identity = $this->identities->findForWorkspaceConnectionAndUser(
                $transaction->expectedWorkspaceId,
                $connection,
                $user,
            );
            $objectIdentity = $this->identities->findForWorkspaceConnectionAndObject(
                $transaction->expectedWorkspaceId,
                $connection,
                $claims->objectId,
            );
            if (
                $objectIdentity !== null
                && $objectIdentity->getUser()->getErasedAt() !== null
            ) {
                $this->entityManager->remove($objectIdentity);
                $this->entityManager->flush();
                $objectIdentity = null;
            }
            if ($objectIdentity !== null && !$objectIdentity->getUser()->getId()->equals($user->getId())) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_LINKED);
            }
            if ($identity !== null && !$claims->objectId->equals($identity->getObjectId())) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH);
            }
            if ($identity === null) {
                $identity = new MicrosoftWorkspaceIdentityEntity(
                    $connection->getWorkspace(),
                    $connection,
                    $user,
                    $claims->objectId,
                    $claims->displayName,
                );

            }
            if (!$identity->isActive()) {
                throw new MicrosoftDelegatedConsentException(MicrosoftDelegatedConsentException::IDENTITY);
            }

            $credential = $this->credentials->findForWorkspaceIdentityAndApplication(
                $transaction->expectedWorkspaceId,
                $connection,
                $identity,
                $clientId,
            );
            $this->entityManager->wrapInTransaction(function () use (
                &$credential,
                $connection,
                $identity,
                $clientId,
                $result,
            ): void {
                $this->identities->add($identity);
                if ($credential === null) {
                    $credential = new DelegatedCredentialEntity(
                        $connection->getWorkspace(),
                        $connection,
                        $identity,
                        $clientId,
                    );
                    $this->credentials->add($credential);
                    $this->vault->store($credential, $result->refreshToken ?? '');
                } else {
                    $credential->reconnect($result->expiresAt);
                    $this->vault->rotate(
                        $connection->getWorkspace()->getId(),
                        $credential,
                        $result->refreshToken ?? '',
                        $result->expiresAt,
                    );
                }
                $this->entityManager->flush();
            });
            $this->audit?->recordBestEffort(
                'microsoft.graph.delegated_consent',
                'success',
                'user',
                (string) $user->getId(),
                'microsoft_connection',
                (string) $connection->getId(),
                (string) $connection->getWorkspace()->getId(),
                ['tenant_ref' => substr(hash('sha256', $connection->getTenantId()->value), 0, 12)],
            );
        } catch (Throwable $error) {
            $reason = $this->publicFailureReason($error);
            $this->audit?->recordBestEffort(
                'microsoft.graph.delegated_consent',
                'failed',
                'user',
                $user instanceof UserEntity ? (string) $user->getId() : null,
                'oauth_transaction',
                hash('sha256', $state),
                metadata: ['reason' => $reason],
            );
            return (new RedirectResponse($this->returnUrl($returnPath, $reason)))
                ->withAddedHeader('Set-Cookie', $cleanup->toHeaderValue(true));
        }

        return (new RedirectResponse($this->returnUrl($returnPath)))
            ->withAddedHeader('Set-Cookie', $cleanup->toHeaderValue(true));
    }

    private function returnUrl(string $path, ?string $reason = null): string
    {
        if ($reason === null) {
            return $path . '?microsoft=connected';
        }
        return $path === '/app/workspace/microsoft'
            ? $path . '?error=' . rawurlencode($reason)
            : $path . '?microsoft=error&reason=' . rawurlencode($reason);
    }

    /**
     * Return only a stable, non-sensitive reason suitable for the audit trail
     * and the product UI. Exception messages and provider responses can contain
     * implementation details, so they must never be reflected into the URL.
     */
    private function publicFailureReason(Throwable $error): string
    {
        if ($error instanceof NotFoundException) {
            return 'connection_unavailable';
        }

        if ($error instanceof MicrosoftTokenEndpointException) {
            return match ($error->publicCode) {
                'REAUTH_REQUIRED' => 'connection_expired',
                'CONSENT_REQUIRED' => 'consent_required',
                'TOKEN_ENDPOINT_UNAVAILABLE' => 'temporarily_unavailable',
                default => 'microsoft_rejected',
            };
        }

        if ($error instanceof MicrosoftAuthenticationException) {
            return match ($error->publicCode) {
                MicrosoftAuthenticationException::TENANT_MISMATCH => 'wrong_organization',
                default => 'identity_verification_failed',
            };
        }

        if ($error instanceof MicrosoftDelegatedConsentException) {
            return match ($error->publicCode) {
                MicrosoftDelegatedConsentException::ACCOUNT_LINKED => 'account_already_linked',
                MicrosoftDelegatedConsentException::ACCOUNT_MISMATCH => 'account_mismatch',
                MicrosoftDelegatedConsentException::PERMISSIONS => 'permissions_invalid',
                MicrosoftDelegatedConsentException::TOKEN => 'consent_required',
                MicrosoftDelegatedConsentException::TRANSACTION => 'connection_expired',
                MicrosoftDelegatedConsentException::CONNECTION,
                MicrosoftDelegatedConsentException::IDENTITY => 'connection_unavailable',
                default => 'delegated_connection',
            };
        }

        return 'delegated_connection';
    }
}
