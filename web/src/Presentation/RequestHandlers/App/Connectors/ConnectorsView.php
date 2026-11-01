<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Connectors;

use Billing\Domain\ValueObjects\PlanConfig\ConnectorsConfig;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Application\Services\ConnectorPolicy;
use Presentation\AccessControls\ConnectorAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Connectors\ConnectorPresenter;
use Presentation\RequestHandlers\App\AppView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The connectors a member can add (/connectors) and their own connections
 * (/connections), one page with a tab each; a connector's listing, where
 * they learn what it is and connect; and a connection's page, where they
 * choose when the assistant may use its tools.
 *
 * Shown when the administrator has switched connectors on. A plan that
 * does not include them gets the page anyway, saying so, so members can
 * find out what an upgrade would give them.
 */
#[Route(path: '/settings/[connectors|connections:section]/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/settings/[connectors|connections:section]', method: RequestMethod::GET)]
class ConnectorsView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private ConnectorPolicy $policy,
        private ConnectorAccessControl $ac,
        private ConnectorPresenter $presenter,
        private \Presentation\RequestHandlers\Api\Connectors\ConnectorAgents $agents,
        private \Composio\Application\ComposioConnectionService $composio,
        #[Inject('option.features.tools.connectors.is_enabled')]
        private ?bool $isEnabled = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $ws */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        // Avatawork (k07): the person's apps (Composio) live here too, with or without MCP servers.
        $composioGranted = $this->composio->isGrantedFor($ws);
        if (!$this->isEnabled && !$composioGranted) {
            return new RedirectResponse('/app/settings');
        }
        $query = $request->getQueryParams();

        $isAvailable = $this->policy->isAvailable($ws);
        $config = $ws->getSubscription()?->getPlan()->getConfig()->connectors
            ?? new ConnectorsConfig();

        $data = [
            'mcp_enabled' => (bool) $this->isEnabled,
            'composio_granted' => $composioGranted,
            'composio_connections' => $composioGranted ? $this->composio->overview($user, $ws) : [],
            // The return of a Composio authorization (ComposioCallbackRequestHandler).
            'composio_status' => match (true) {
                isset($query['connected']) => 'connected',
                ($query['error'] ?? null) === 'refused' => 'refused',
                isset($query['error']) => 'unavailable',
                default => null,
            },
            // Avatawork (k05): the Agents a workspace's connector can be opened to.
            'connector_agents' => $this->agents->options($ws),
            'connectors' => [
                'is_available' => $isAvailable,
                'is_turned_off' => in_array(
                    'connectors',
                    $user->getPreferences()->disabledTools,
                    true
                ),
                'custom' => [
                    'is_allowed' => $config->allowsCustom(),
                    'can_add' => $isAvailable && $this->policy->canAddCustom($ws),
                    'cap' => $config->customCap,
                    'count' => $isAvailable ? $this->policy->customCount($ws) : 0,
                ],
            ],
        ];

        $section = $request->getAttribute('section');
        $id = $request->getAttribute('id');

        if (!$id || !$this->isEnabled) {
            $data['tab'] = $section === 'connections' ? 'connections' : 'discover';
            return new ViewResponse('/templates/app/settings/connectors.twig', $data);
        }

        $back = new RedirectResponse('/app/settings/' . $section);

        if (!$isAvailable) {
            return $back;
        }

        if ($section === 'connections') {
            try {
                $connection = $this->ac->connectionOfId($id, $ws, $user);
            } catch (NotFoundException) {
                return $back;
            }

            $data['connector'] = $this->presenter->present(
                $connection->getConnector(),
                $ws,
                $user,
                true,
                $connection
            );

            return new ViewResponse('/templates/app/settings/connection.twig', $data);
        }

        try {
            $connector = $this->ac->connector($id, $ws, $user);
        } catch (NotFoundException) {
            return $back;
        }

        $data['connector'] = $this->presenter->present($connector, $ws, $user, true);

        return new ViewResponse('/templates/app/settings/connector.twig', $data);
    }
}
