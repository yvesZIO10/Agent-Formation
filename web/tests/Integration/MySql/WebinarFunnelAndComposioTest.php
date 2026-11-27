<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use DateTimeImmutable;
use DateTimeZone;
use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\ComposioConnector;
use Learning\Application\WebinarFunnel;
use ReflectionProperty;
use RuntimeException;
use Tests\Support\FakeGuardedClient;

/**
 * Lot 10, PR 2 : Public Webinar Funnel (/w/{slug}, registration, seat cap, .ics, CTA clicks,
 * automated reminder sequence) + Composio v3.1 & MCP connector (ws_{workspaceId} isolation,
 * OAuth connect link, sync, MCP tools/list & tools/call, and live anti-injection whitelist).
 */
final class WebinarFunnelAndComposioTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    private function fakeComposio(FakeGuardedClient $http, string $apiKey = 'comp_test_key'): void
    {
        $composio = $this->service(ComposioConnector::class);
        (new ReflectionProperty(ComposioConnector::class, 'http'))->setValue($composio, $http);
        (new ReflectionProperty(ComposioConnector::class, 'apiKey'))->setValue($composio, $apiKey);
    }

    public function testComposioOAuthSyncDiscoveryLiveAntiInjectionGuardAndTenantIsolation(): void
    {
        // Only company managers may manage Composio integrations (403 for learner & creator; 404 for another company).
        self::assertSame(403, $this->request('GET', "$this->base/integrations/composio", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('GET', "$this->base/integrations/composio", $this->c->creator)->getStatusCode());
        $other = $this->company('other-composio');
        self::assertSame(404, $this->request('GET', "$this->base/integrations/composio", $other->owner)->getStatusCode());

        // 1. Initiate OAuth Connect Link for HubSpot scoped strictly to ws_{workspaceId}.
        $http = new FakeGuardedClient([
            new DiactorosJsonResponse([
                'id' => 'ca_hubspot_123',
                'status' => 'INITIATED',
                'redirect_url' => 'https://connect.composio.dev/link/abc123',
            ], 200),
        ]);
        $this->fakeComposio($http);
        $connResp = $this->request('POST', "$this->base/integrations/composio/connect", $this->c->owner, ['toolkit' => 'hubspot']);
        self::assertSame(200, $connResp->getStatusCode(), (string) $connResp->getBody());
        $connData = $this->json($connResp)['data'];
        self::assertSame('https://connect.composio.dev/link/abc123', $connData['redirect_url']);
        self::assertTrue($http->httpsOnly);
        $sentBody = json_decode((string) $http->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ws_' . $this->c->id(), $sentBody['connection']['user_id']);
        self::assertSame('comp_test_key', $http->requests[0]->getHeaderLine('x-api-key'));

        // 2. Sync connections from Composio -> HubSpot transitions to `active`.
        $syncHttp = new FakeGuardedClient([
            new DiactorosJsonResponse([
                'items' => [[
                    'id' => 'ca_hubspot_123',
                    'toolkit' => ['slug' => 'hubspot'],
                    'status' => 'ACTIVE',
                    'data' => ['email' => 'crm@acme.test'],
                ]],
            ], 200),
        ]);
        $this->fakeComposio($syncHttp);
        $syncResp = $this->request('POST', "$this->base/integrations/composio/sync", $this->c->owner);
        self::assertSame(200, $syncResp->getStatusCode(), (string) $syncResp->getBody());
        $hubspot = array_values(array_filter($this->json($syncResp)['data']['connections'], static fn(array $c): bool => $c['toolkit'] === 'hubspot'))[0];
        self::assertSame('active', $hubspot['status']);
        self::assertSame('crm@acme.test', $hubspot['account_label']);

        // 3. Discover MCP tools via Tool Router session + JSON-RPC `tools/list`.
        $discoverHttp = new FakeGuardedClient([
            new DiactorosJsonResponse([
                'session_id' => 'sess_1',
                'mcp' => ['url' => 'https://backend.composio.dev/mcp/session/sess_1', 'headers' => ['x-session-id' => 'sess_1']],
            ], 200),
            new DiactorosJsonResponse([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => [
                    'tools' => [
                        ['name' => 'HUBSPOT_CREATE_CONTACT', 'description' => 'Create CRM contact', 'inputSchema' => ['type' => 'object']],
                    ],
                ],
            ], 200),
        ]);
        $this->fakeComposio($discoverHttp);
        $toolsResp = $this->request('GET', "$this->base/integrations/composio/tools?toolkit=hubspot", $this->c->owner);
        self::assertSame(200, $toolsResp->getStatusCode(), (string) $toolsResp->getBody());
        self::assertSame('HUBSPOT_CREATE_CONTACT', $this->json($toolsResp)['data'][0]['name']);

        // 4. Prompt-injection defense: calling a non-whitelisted tool during `live_tool` is BLOCKED before any HTTP call!
        $blockedHttp = new FakeGuardedClient([]);
        $this->fakeComposio($blockedHttp);
        try {
            $this->service(ComposioConnector::class)->executeTool(
                $this->c->workspace,
                'hubspot',
                'HUBSPOT_DELETE_ALL_CONTACTS',
                [],
                'live_tool',
                null,
                [['toolkit' => 'hubspot', 'tool' => 'HUBSPOT_CREATE_CONTACT']],
            );
            self::fail('Expected live anti-injection guardrail to block unapproved MCP tool.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('autorisé', $e->getMessage());
        }
        self::assertCount(0, $blockedHttp->requests);
        self::assertSame('blocked', $this->connection()->fetchOne("SELECT status FROM composio_action_log WHERE tool_name = 'HUBSPOT_DELETE_ALL_CONTACTS'"));
    }

    public function testPublicRegistrationSeatCapIcsCtaComposioFunnelAndReminders(): void
    {
        // Activate HubSpot for this company so funnel_register triggers MCP automatically.
        $this->fakeComposio(new FakeGuardedClient([
            new DiactorosJsonResponse(['items' => [['id' => 'ca_hs', 'toolkit' => ['slug' => 'hubspot'], 'status' => 'ACTIVE']]], 200),
        ]));
        self::assertSame(200, $this->request('POST', "$this->base/integrations/composio/sync", $this->c->owner)->getStatusCode());

        // Create and schedule a webinar with max_seats = 1 and a HubSpot funnel_register MCP action.
        $startsAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+45 minutes');
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Webinaire Facturation Live',
            'subtitle' => 'Automatisez vos factures avec un animateur IA.',
            'schedule_mode' => 'fixed',
            'starts_at' => $startsAt->format('c'),
            'duration_min' => 30,
            'max_seats' => 1,
            'cta' => ['label' => 'Réserver une démo', 'url' => 'https://cal.example.com/demo'],
            'mcp_policy' => [
                'funnel_actions' => [[
                    'trigger' => 'funnel_register',
                    'toolkit' => 'hubspot',
                    'tool' => 'HUBSPOT_CREATE_CONTACT',
                    'params' => ['email' => '{email}', 'firstname' => '{first_name}', 'webinar' => '{webinar_title}'],
                ]],
                'live_tools' => [],
            ],
            'slides' => [
                ['kind' => 'slide', 'title' => 'Introduction', 'speaker_notes' => 'NOTE INTERNE CONFIDENTIELLE', 'content' => ['heading' => 'Bienvenue']],
            ],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $webinar = $this->json($created)['data'];
        $wid = $webinar['id'];
        $slug = $webinar['slug'];

        // Draft webinar is NOT visible publicly (404).
        self::assertSame(404, $this->request('GET', "/api/public/webinars/$slug", null)->getStatusCode());

        // Schedule webinar -> public page opens and never leaks internal speaker_notes.
        self::assertSame(200, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['status' => 'scheduled'])->getStatusCode());
        $pubResp = $this->request('GET', "/api/public/webinars/$slug", null);
        self::assertSame(200, $pubResp->getStatusCode(), (string) $pubResp->getBody());
        self::assertStringNotContainsString('NOTE INTERNE CONFIDENTIELLE', (string) $pubResp->getBody());
        self::assertSame(1, $this->json($pubResp)['data']['seats_left']);

        // Register prospect #1 -> fires Composio Tool Router + MCP tools/call with interpolated email & name!
        $funnelHttp = new FakeGuardedClient([
            new DiactorosJsonResponse(['mcp' => ['url' => 'https://backend.composio.dev/mcp/session/s_reg']], 200),
            new DiactorosJsonResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => 'ok']]]], 200),
        ]);
        $this->fakeComposio($funnelHttp);

        $regResp = $this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'awa.prospect@client.test',
            'first_name' => 'Awa',
            'last_name' => 'Diallo',
            'company_name' => 'Diallo SARL',
        ]);
        self::assertSame(201, $regResp->getStatusCode(), (string) $regResp->getBody());
        $regData = $this->json($regResp)['data'];
        self::assertStringContainsString("/w/$slug/live?token=", $regData['live_path']);

        // Verify Composio MCP received interpolated registrant params.
        self::assertCount(2, $funnelHttp->requests);
        $mcpPayload = json_decode((string) $funnelHttp->requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('HUBSPOT_CREATE_CONTACT', $mcpPayload['params']['name']);
        self::assertSame('awa.prospect@client.test', $mcpPayload['params']['arguments']['email']);
        self::assertSame('Awa', $mcpPayload['params']['arguments']['firstname']);

        // Prospect #2 is refused because max_seats = 1 is reached (422).
        $fullResp = $this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'second@client.test',
            'first_name' => 'Moussa',
        ]);
        self::assertSame(422, $fullResp->getStatusCode());

        // Download .ics calendar file.
        $icsResp = $this->request('GET', "/api/public/webinars/$slug/ics", null);
        self::assertSame(200, $icsResp->getStatusCode());
        self::assertStringContainsString('BEGIN:VCALENDAR', (string) $icsResp->getBody());
        self::assertStringContainsString('SUMMARY:Webinaire Facturation Live', (string) $icsResp->getBody());

        // Track CTA click with personal token.
        parse_str((string) parse_url($regData['live_path'], PHP_URL_QUERY), $q);
        $ctaResp = $this->request('POST', "/api/public/webinars/$slug/cta-click", null, ['token' => $q['token']]);
        self::assertSame(200, $ctaResp->getStatusCode());
        self::assertTrue($this->json($ctaResp)['data']['recorded']);

        // Cron sends H-1 reminder once (idempotent via reminder_mask).
        $firstRun = $this->service(WebinarFunnel::class)->sendDueReminders();
        self::assertSame(1, $firstRun['hour_before']);
        $secondRun = $this->service(WebinarFunnel::class)->sendDueReminders();
        self::assertSame(0, $secondRun['hour_before']);
    }

    public function testDynamicCatalogSearchAndArbitraryToolkitConnectionWithToolRouterFallback(): void
    {
        // 1. Dynamic catalog search proxies Composio /toolkits and normalizes nested meta fields.
        $catalogHttp = new FakeGuardedClient([
            new DiactorosJsonResponse([
                'items' => [
                    [
                        'slug' => 'salesforce',
                        'name' => 'Salesforce',
                        'auth_schemes' => ['oauth2'],
                        'meta' => [
                            'description' => 'Manage CRM leads, accounts and opportunities.',
                            'logo' => 'https://cdn.composio.dev/logos/salesforce.png',
                            'tools_count' => 84,
                            'categories' => [['id' => 'crm', 'name' => 'CRM']],
                        ],
                    ],
                    [
                        'slug' => 'airtable',
                        'name' => 'Airtable',
                        'description' => 'Sync webinar attendees into Airtable bases.',
                        'logo' => 'https://cdn.composio.dev/logos/airtable.png',
                        'toolCount' => 31,
                        'category' => 'Databases',
                    ],
                ],
                'next_cursor' => 'cur_page_2',
                'total_items' => 250,
            ], 200),
        ]);
        $this->fakeComposio($catalogHttp);

        $catResp = $this->request('GET', "$this->base/integrations/composio/catalog?search=crm&limit=10", $this->c->owner);
        self::assertSame(200, $catResp->getStatusCode(), (string) $catResp->getBody());
        $catData = $this->json($catResp)['data'];
        self::assertTrue($catData['configured']);
        self::assertSame('cur_page_2', $catData['next_cursor']);
        self::assertCount(2, $catData['items']);
        self::assertSame('salesforce', $catData['items'][0]['toolkit']);
        self::assertSame('CRM', $catData['items'][0]['category']);
        self::assertSame('https://cdn.composio.dev/logos/salesforce.png', $catData['items'][0]['logo']);
        self::assertSame(84, $catData['items'][0]['tools_count']);
        self::assertStringContainsString('search=crm', (string) $catalogHttp->requests[0]->getUri());

        // Malformed toolkit slugs are strictly rejected (422).
        self::assertSame(422, $this->request('POST', "$this->base/integrations/composio/connect", $this->c->owner, [
            'toolkit' => '../etc/passwd',
        ])->getStatusCode());

        // 2. Arbitrary toolkit (Airtable) connects via automatic Tool Router link fallback when /connected_accounts returns 400!
        $fallbackHttp = new FakeGuardedClient([
            new DiactorosJsonResponse(['message' => 'auth_config_id is required'], 400),
            new DiactorosJsonResponse(['session_id' => 'tr_sess_airtable'], 200),
            new DiactorosJsonResponse([
                'connected_account_id' => 'ca_airtable_99',
                'status' => 'INITIATED',
                'redirect_url' => 'https://connect.composio.dev/link/airtable99',
            ], 200),
        ]);
        $this->fakeComposio($fallbackHttp);

        $connectResp = $this->request('POST', "$this->base/integrations/composio/connect", $this->c->owner, [
            'toolkit' => 'airtable',
            'name' => 'Airtable',
            'category' => 'Databases',
            'description' => 'Sync webinar attendees into Airtable bases.',
            'logo' => 'https://cdn.composio.dev/logos/airtable.png',
        ]);
        self::assertSame(200, $connectResp->getStatusCode(), (string) $connectResp->getBody());
        $connectData = $this->json($connectResp)['data'];
        self::assertSame('airtable', $connectData['toolkit']);
        self::assertSame('https://connect.composio.dev/link/airtable99', $connectData['redirect_url']);
        self::assertCount(3, $fallbackHttp->requests);
        self::assertStringEndsWith('/tool_router/session/tr_sess_airtable/link', (string) $fallbackHttp->requests[2]->getUri());

        // 3. Sync activates Airtable and preserves its metadata in overview() AND exposes it in webinar detail.
        $this->fakeComposio(new FakeGuardedClient([
            new DiactorosJsonResponse([
                'items' => [[
                    'id' => 'ca_airtable_99',
                    'toolkit' => ['slug' => 'airtable', 'name' => 'Airtable'],
                    'status' => 'ACTIVE',
                    'data' => ['email' => 'ops@acme.test'],
                ]],
            ], 200),
        ]));
        $syncResp = $this->request('POST', "$this->base/integrations/composio/sync", $this->c->owner);
        self::assertSame(200, $syncResp->getStatusCode(), (string) $syncResp->getBody());
        $airtable = array_values(array_filter(
            $this->json($syncResp)['data']['connections'],
            static fn(array $c): bool => $c['toolkit'] === 'airtable',
        ))[0] ?? null;
        self::assertNotNull($airtable);
        self::assertSame('active', $airtable['status']);
        self::assertSame('Airtable', $airtable['name']);
        self::assertSame('https://cdn.composio.dev/logos/airtable.png', $airtable['logo']);
        self::assertSame('ops@acme.test', $airtable['account_label']);

        // Discover MCP tools works for any arbitrary toolkit slug (not limited to featured 8).
        $this->fakeComposio(new FakeGuardedClient([
            new DiactorosJsonResponse(['mcp' => ['url' => 'https://backend.composio.dev/mcp/air']], 200),
            new DiactorosJsonResponse([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => ['tools' => [['name' => 'AIRTABLE_CREATE_RECORD', 'description' => 'Create row']]],
            ], 200),
        ]));
        $toolsResp = $this->request('GET', "$this->base/integrations/composio/tools?toolkit=airtable", $this->c->owner);
        self::assertSame(200, $toolsResp->getStatusCode(), (string) $toolsResp->getBody());
        self::assertSame('AIRTABLE_CREATE_RECORD', $this->json($toolsResp)['data'][0]['name']);

        // Webinar detail exposes Airtable in `connected_toolkits` for the Webinar Studio MCP dropdown.
        $wb = $this->json($this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Webinaire Airtable',
        ]))['data'];
        $connectedSlugs = array_column($wb['connected_toolkits'], 'toolkit');
        self::assertContains('airtable', $connectedSlugs);
    }
}
