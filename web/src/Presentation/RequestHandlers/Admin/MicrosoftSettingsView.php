<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Governance\MicrosoftLocalReadiness;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/settings/microsoft', method: RequestMethod::GET)]
final class MicrosoftSettingsView extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private MicrosoftLocalReadiness $readiness,
        private EntityManagerInterface $em,
        #[Inject('option.microsoft.sso.client_id')]
        private ?string $ssoClientId = null,
        #[Inject('option.microsoft.graph.delegated.client_id')]
        private ?string $delegatedClientId = null,
        #[Inject('option.microsoft.graph.service.client_id')]
        private ?string $serviceClientId = null,
        #[Inject('option.microsoft.graph.delegated.redirect_uri')]
        private ?string $delegatedRedirectUri = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $authority = $request->getUri()->getAuthority();
        $baseUrl = $authority !== '' ? 'https://' . $authority : '';
        $readiness = $this->readiness->inspect(
            $this->ssoClientId,
            $this->delegatedClientId,
            $this->serviceClientId,
            $this->delegatedRedirectUri,
        );

        return new ViewResponse('/templates/admin/settings/microsoft.twig', [
            'microsoft' => [
                'sso_redirect_uri' => $baseUrl . '/auth/microsoft',
                'delegated_redirect_uri' => $baseUrl . '/microsoft/graph/callback',
                'readiness' => $readiness,
                'steps' => $this->steps($readiness),
            ],
            // What applies when an admin field is left empty (t03, lot 3).
            'server_settings' => [
                'max_queue_workspace' => (string) (env('MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_WORKSPACE') ?: env('MICROSOFT_GRAPH_IMPORT_MAX_ACTIVE_WORKSPACE') ?: '2000'),
                'max_queue_tenant' => (string) (env('MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_TENANT') ?: env('MICROSOFT_GRAPH_IMPORT_MAX_ACTIVE_TENANT') ?: '10000'),
                'pilot_workspace_ids' => (string) env('SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS', ''),
            ],
        ]);
    }
    /**
     * What has to be done in Microsoft, each step with what Avatawork can
     * observe of it.
     *
     * @param array{checks:list<array{key:string,ready:bool}>} $readiness
     * @return list<array{title:string,detail:string,done:bool,status:string}>
     */
    private function steps(array $readiness): array
    {
        $ready = array_column($readiness['checks'], 'ready', 'key');
        $db = $this->em->getConnection();
        $connections = (int) $db->fetchOne("SELECT COUNT(*) FROM microsoft_tenant_connection WHERE state = 'active'");
        $consents = (int) $db->fetchOne("SELECT COUNT(DISTINCT tenant_connection_id) FROM microsoft_delegated_credential WHERE state = 'active'");
        $sites = (int) $db->fetchOne("SELECT COUNT(*) FROM sharepoint_site_connection WHERE state = 'active'");
        // A read grant Microsoft has not given yet (a write grant is optional).
        $waiting = (int) $db->fetchOne("SELECT COUNT(DISTINCT site_id) FROM microsoft_selected_grant WHERE required_role = 'read' AND state <> 'verified' AND observed_role IS NULL");
        $applications = ($ready['applications'] ?? false) && ($ready['sso_certificate'] ?? false)
            && ($ready['delegated_certificate'] ?? false) && ($ready['service_certificate'] ?? false);

        return [
            [
                'title' => __('Register the three apps'),
                'detail' => __('In Entra › App registrations, import each manifest, upload its public certificate, then paste its Application (client) ID above.'),
                'done' => $applications,
                'status' => $applications ? __('IDs and certificates in place') : __('To do'),
            ],
            [
                'title' => __('Grant admin consent'),
                'detail' => __('In each app › API permissions, click “Grant admin consent” for the organization.'),
                'done' => $consents > 0,
                'status' => $consents > 0 ? sprintf(__('Given for %d organization(s)'), $consents) : __('To do'),
            ],
            [
                'title' => __('Assign the Avatawork.TenantAdmin role'),
                'detail' => __('In Entra › Enterprise applications › Avatawork SSO › Users and groups, assign this role to each workspace owner.'),
                'done' => $connections > 0,
                'status' => $connections > 0 ? sprintf(__('%d organization(s) connected'), $connections) : __('To do'),
            ],
            [
                'title' => __('Open each SharePoint site'),
                'detail' => __('Sites.Selected: give the Delegated and Service apps read access to each site. The workspace owner gets the exact instructions when adding a site.'),
                'done' => $sites > 0 && $waiting === 0,
                'status' => $waiting > 0
                    ? sprintf(__('%d site(s) waiting for Microsoft'), $waiting)
                    : ($sites > 0 ? sprintf(__('%d site(s) open'), $sites) : __('To do')),
            ],
        ];
    }
}
