<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Account;

use Composio\Application\ComposioConnectionService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\RequestHandlers\App\AppView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\I18n\LocaleSettings;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;

/**
 * The account pages moved under /app/settings. This keeps the old URLs
 * working — they are linked from emails, plugin templates and bookmarks —
 * by redirecting each to its replacement.
 *
 * /app/account/verification is intentionally not handled here: it still has
 * its own handler and stays where it is.
 *
 * /app/account/connections stays an Avatawork page: the Composio OAuth
 * callback returns to it. It also carries the login methods (Microsoft
 * linking) that the removed overview page used to show.
 */
#[Path('/account')]
#[Route(
    path: '/[overview|email|password|profile|memories|connections|progression:name]?',
    method: RequestMethod::GET,
    priority: Priority::HIGH
)]
class AccountView extends AppView implements
    RequestHandlerInterface
{
    /**
     * Old page name => new path under /app/settings.
     */
    private const DESTINATIONS = [
        'overview' => '/app/settings',
        'profile' => '/app/settings/account',
        'email' => '/app/settings/security/email',
        'password' => '/app/settings/security/password',
        'memories' => '/app/settings/memories',
        'progression' => '/app/coach',
    ];

    public function __construct(
        private LocaleSettings $localeSettings,
        private ?EntityManagerInterface $entityManager = null,
        private ?IdentityProviderFactoryInterface $identityProviders = null,
        #[Inject('option.microsoft.sso.login_v2_enabled')]
        private bool $microsoftLoginV2Enabled = true,
        private ?ComposioConnectionService $composio = null,
        private ?\Presentation\AccessControls\WorkspaceAccessControl $access = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $name = $request->getAttribute('name') ?? 'overview';

        $query = $request->getQueryParams();

        // The SSO linking callback still returns to /app/account with
        // ?error=sso or ?linked=; the login methods now live on the
        // connections page, so send it there with its query intact.
        if (
            $name === 'overview'
            && (($query['error'] ?? null) === 'sso' || isset($query['linked']))
        ) {
            return new RedirectResponse(
                '/app/account/connections?' . http_build_query($query)
            );
        }

        if ($name !== 'connections') {
            return new RedirectResponse(
                self::DESTINATIONS[$name] ?? '/app/settings',
                StatusCode::MOVED_PERMANENTLY
            );
        }

        $user = $request->getAttribute(UserEntity::class);

        // A Composio return still aimed here: the apps moved to the Connectors page (k07).
        if (isset($query['connected']) || (isset($query['error']) && $query['error'] !== 'sso')) {
            return new RedirectResponse('/app/settings/connections?' . http_build_query($query));
        }

        $connections = [];
        $composioGranted = false;
        if (
            $user instanceof UserEntity
            && $this->composio !== null
            && $user->getCurrentWorkspace() !== null
        ) {
            $workspace = $user->getCurrentWorkspace();
            $composioGranted = $this->composio->isGrantedFor($workspace);

            // Nothing is listed when the plan does not carry the right: the
            // screen would otherwise offer a Connect button for a tool the
            // assistant is never allowed to use.
            $connections = $composioGranted
                ? $this->composio->overview($user, $workspace)
                : [];
        }

        return new ViewResponse(
            '/templates/app/account/connections.twig',
            [
                'locales' => $this->localeSettings->all(),
                'login_methods' => $user instanceof UserEntity
                    ? $this->loginMethods($user) : [],
                'composio_connections' => $connections,
                'composio_granted' => $composioGranted,
            ]
        );
    }

    private function canManage(mixed $user): bool
    {
        $workspace = $user instanceof UserEntity ? $user->getCurrentWorkspace() : null;
        if (!$workspace || !$this->access) { return false; }
        try {
            $this->access->denyUnlessGranted(\Presentation\AccessControls\Permission::WORKSPACE_MANAGE, $user, $workspace);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function loginMethods(UserEntity $user): array
    {
        $linked = [];
        if ($this->entityManager !== null) {
            $repository = $this->entityManager->getRepository(FederatedIdentityEntity::class);
            foreach ($repository->findBy(['user' => $user]) as $identity) {
                if ($identity instanceof FederatedIdentityEntity) {
                    $linked[$identity->getProvider()] = true;
                }
            }
        }

        $methods = [];
        foreach ($this->identityProviders?->listAll() ?? [] as $key => $provider) {
            if ($key === 'microsoft' && !$this->microsoftLoginV2Enabled) {
                continue;
            }
            if (!$provider->supportsAccountLinking()) {
                continue;
            }
            $methods[] = [
                'key' => $key,
                'name' => $provider->getName(),
                'icon' => $provider->getIconSrc(),
                'linked' => isset($linked[$key]),
            ];
        }

        return $methods;
    }
}
