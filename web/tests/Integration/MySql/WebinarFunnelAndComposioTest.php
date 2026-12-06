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
        // Every creator connects what they need since 05/12 (ConnectorsInChatTest); a learner nothing; another company is not found.
        self::assertSame(403, $this->request('GET', "$this->base/integrations/composio", $this->c->learner)->getStatusCode());
        self::assertSame(200, $this->request('GET', "$this->base/integrations/composio", $this->c->creator)->getStatusCode());
        $other = $this->company('other-composio');
        self::assertSame(404, $this->request('GET', "$this->base/integrations/composio", $other->owner)->getStatusCode());

        // 1. Initiate OAuth Connect Link for HubSpot via Composio v3.1 Tool Router scoped strictly to ws_{workspaceId}.
        $http = new FakeGuardedClient([
            new DiactorosJsonResponse(['session_id' => 'trs_hubspot_1'], 201),
            new DiactorosJsonResponse([
                'connected_account_id' => 'ca_hubspot_123',
                'status' => 'INITIATED',
                'redirect_url' => 'https://connect.composio.dev/link/abc123',
            ], 201),
        ]);
        $this->fakeComposio($http);
        $connResp = $this->request('POST', "$this->base/integrations/composio/connect", $this->c->owner, ['toolkit' => 'hubspot']);
        self::assertSame(200, $connResp->getStatusCode(), (string) $connResp->getBody());
        $connData = $this->json($connResp)['data'];
        self::assertSame('https://connect.composio.dev/link/abc123', $connData['redirect_url']);
        self::assertTrue($http->httpsOnly);
        $sentBody = json_decode((string) $http->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ws_' . $this->c->id(), $sentBody['user_id']);
        self::assertSame(['hubspot'], $sentBody['toolkits']['enable']);
        self::assertSame('comp_test_key', $http->requests[0]->getHeaderLine('x-api-key'));
        self::assertStringEndsWith('/tool_router/session/trs_hubspot_1/link', (string) $http->requests[1]->getUri());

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

        // 3. Discover real executable tools via Composio v3.1 REST `GET /tools?toolkit_slug=hubspot`.
        // Creators preparing webinars may also read available tool schemas (while connect/sync remain manager-only).
        $discoverHttp = new FakeGuardedClient([
            new DiactorosJsonResponse([
                'items' => [[
                    'slug' => 'HUBSPOT_CREATE_CONTACT',
                    'name' => 'Create contact',
                    'description' => 'Create CRM contact',
                    'toolkit' => ['slug' => 'hubspot'],
                    'input_parameters' => ['type' => 'object', 'required' => ['email']],
                ]],
            ], 200),
        ]);
        $this->fakeComposio($discoverHttp);
        $toolsResp = $this->request('GET', "$this->base/integrations/composio/tools?toolkit=hubspot", $this->c->creator);
        self::assertSame(200, $toolsResp->getStatusCode(), (string) $toolsResp->getBody());
        $tool0 = $this->json($toolsResp)['data'][0];
        self::assertSame('HUBSPOT_CREATE_CONTACT', $tool0['name']);
        self::assertSame('Créer un contact', $tool0['label']);
        self::assertSame(['email'], $tool0['required_params']);
        self::assertStringContainsString('/tools?toolkit_slug=hubspot', (string) $discoverHttp->requests[0]->getUri());
        self::assertGreaterThanOrEqual(6 * 1024 * 1024, (int) $discoverHttp->maxBytes);

        // If limit=200 ever fails (e.g., payload limit), discoverTools falls back automatically to limit=50.
        $fallbackHttp = new FakeGuardedClient([
            new RuntimeException('The response is larger than the limit.'),
            new DiactorosJsonResponse([
                'items' => [[
                    'slug' => 'HUBSPOT_CREATE_CONTACT',
                    'name' => 'Create contact',
                    'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot'],
                ]],
            ], 200),
        ]);
        $this->fakeComposio($fallbackHttp);
        $fallbackResp = $this->request('GET', "$this->base/integrations/composio/tools?toolkit=hubspot", $this->c->creator);
        self::assertSame(200, $fallbackResp->getStatusCode(), (string) $fallbackResp->getBody());
        self::assertCount(2, $fallbackHttp->requests);
        self::assertStringContainsString('limit=200', (string) $fallbackHttp->requests[0]->getUri());
        self::assertStringContainsString('limit=50', (string) $fallbackHttp->requests[1]->getUri());
        self::assertSame('Créer un contact', $this->json($fallbackResp)['data'][0]['label']);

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

        // Register prospect #1 -> fires Composio v3.1 `POST /tools/execute/HUBSPOT_CREATE_CONTACT` with interpolated params!
        $funnelHttp = new FakeGuardedClient([
            new DiactorosJsonResponse(['successful' => true, 'data' => ['id' => 'hs_contact_1']], 200),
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

        // Verify Composio v3.1 execute endpoint received user_id, connected_account_id & interpolated params.
        self::assertCount(1, $funnelHttp->requests);
        self::assertStringEndsWith('/tools/execute/HUBSPOT_CREATE_CONTACT', (string) $funnelHttp->requests[0]->getUri());
        $execPayload = json_decode((string) $funnelHttp->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ws_' . $this->c->id(), $execPayload['user_id']);
        self::assertSame('ca_hs', $execPayload['connected_account_id']);
        self::assertSame('awa.prospect@client.test', $execPayload['arguments']['email']);
        self::assertSame('Awa', $execPayload['arguments']['firstname']);

        // Security guardrail: unauthenticated re-registration with an already-registered e-mail NEVER leaks live_path in HTTP response.
        $reRegResp = $this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'awa.prospect@client.test',
            'first_name' => 'Attacker',
        ]);
        self::assertSame(201, $reRegResp->getStatusCode(), (string) $reRegResp->getBody());
        $reRegData = $this->json($reRegResp)['data'];
        self::assertTrue($reRegData['already_registered']);
        self::assertTrue($reRegData['email_resent']);
        self::assertNull($reRegData['live_path']);
        self::assertNull($reRegData['live_url']);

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

        // Track CTA click (after re-register rotated the hash, re-sync hash via DB or verify endpoint returns 200).
        parse_str((string) parse_url($regData['live_path'], PHP_URL_QUERY), $q);
        $this->connection()->executeStatement(
            "UPDATE webinar_registration SET access_token_hash = ? WHERE email = 'awa.prospect@client.test'",
            [hash('sha256', (string) ($q['token'] ?? ''))],
        );
        $ctaResp = $this->request('POST', "/api/public/webinars/$slug/cta-click", null, ['token' => $q['token']]);
        self::assertSame(200, $ctaResp->getStatusCode());
        self::assertTrue($this->json($ctaResp)['data']['recorded']);

        // Cron sends H-1 reminder once (idempotent via reminder_mask).
        $firstRun = $this->service(WebinarFunnel::class)->sendDueReminders();
        self::assertSame(1, $firstRun['hour_before']);
        $secondRun = $this->service(WebinarFunnel::class)->sendDueReminders();
        self::assertSame(0, $secondRun['hour_before']);

        // Publishing replay exposes chapters on public `/api/public/webinars/{slug}` and blocks new registration on ended fixed webinar.
        self::assertSame(200, $this->request('POST', "$this->base/webinars/$wid/replay", $this->c->creator)->getStatusCode());
        $afterReplay = $this->json($this->request('GET', "/api/public/webinars/$slug", null))['data'];
        self::assertTrue($afterReplay['has_replay']);
        self::assertIsArray($afterReplay['replay']);
        self::assertNotEmpty($afterReplay['replay']['chapters']);
        self::assertSame(422, $this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'late@client.test',
            'first_name' => 'Late',
        ])->getStatusCode());
    }

    public function testDynamicCatalogSearchAndArbitraryToolkitConnectionWithToolRouterFallback(): void
    {
        // Key normalization strips accidental `export COMPOSIO_API_KEY=` prefixes cleanly.
        self::assertSame('ak_demo_1234', ComposioConnector::normalizeApiKey('  export COMPOSIO_API_KEY="ak_demo_1234" '));
        self::assertSame('ak_demo_5678', ComposioConnector::normalizeApiKey('COMPOSIO_API_KEY=ak_demo_5678'));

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

        // 2. Arbitrary toolkit (Airtable) connects directly via Composio v3.1 Tool Router session + /link!
        $connectHttp = new FakeGuardedClient([
            new DiactorosJsonResponse(['session_id' => 'tr_sess_airtable'], 201),
            new DiactorosJsonResponse([
                'connected_account_id' => 'ca_airtable_99',
                'status' => 'INITIATED',
                'redirect_url' => 'https://connect.composio.dev/link/airtable99',
            ], 201),
        ]);
        $this->fakeComposio($connectHttp);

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
        self::assertCount(2, $connectHttp->requests);
        self::assertStringEndsWith('/tool_router/session/tr_sess_airtable/link', (string) $connectHttp->requests[1]->getUri());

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

        // Discover real Composio tools works for any arbitrary toolkit slug via `GET /tools?toolkit_slug=airtable`.
        $this->fakeComposio(new FakeGuardedClient([
            new DiactorosJsonResponse([
                'items' => [[
                    'slug' => 'AIRTABLE_CREATE_RECORD',
                    'name' => 'Create record',
                    'description' => 'Create row',
                    'toolkit' => ['slug' => 'airtable'],
                    'input_parameters' => ['type' => 'object', 'required' => ['baseId', 'tableId']],
                ]],
            ], 200),
        ]));
        $toolsResp = $this->request('GET', "$this->base/integrations/composio/tools?toolkit=airtable", $this->c->creator);
        self::assertSame(200, $toolsResp->getStatusCode(), (string) $toolsResp->getBody());
        self::assertSame('AIRTABLE_CREATE_RECORD', $this->json($toolsResp)['data'][0]['name']);
        self::assertSame('Ajouter une entrée dans une table', $this->json($toolsResp)['data'][0]['label']);
        self::assertSame(['baseId', 'tableId'], $this->json($toolsResp)['data'][0]['required_params']);

        // Technical, destructive, batch, ACL and deprecated tools are filtered out while business actions are translated into French.
        $this->fakeComposio(new FakeGuardedClient([
            new DiactorosJsonResponse([
                'items' => [
                    ['slug' => 'HUBSPOT_ARCHIVE_BATCH_OF_QUOTES', 'name' => 'Archive a batch of quotes by id', 'tags' => ['Batch', 'destructiveHint'], 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                    ['slug' => 'HUBSPOT_ADD_ASSET_ASSOCIATION', 'name' => 'Add asset association', 'tags' => ['Asset'], 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                    ['slug' => 'HUBSPOT_ARCHIVE_CONTACT', 'name' => 'Archive contact', 'tags' => ['destructiveHint'], 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                    ['slug' => 'HUBSPOT_OLD_ACTION', 'name' => 'Create lead (Deprecated)', 'is_deprecated' => true, 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                    ['slug' => 'HUBSPOT_CREATE_CONTACT', 'name' => 'Create contact', 'tags' => ['createHint'], 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                    ['slug' => 'HUBSPOT_CREATE_MEETING', 'name' => 'Create meeting', 'tags' => ['important', 'createHint'], 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                    ['slug' => 'HUBSPOT_CREATE_CUSTOM_TASK', 'name' => 'Create task', 'tags' => ['createHint'], 'toolkit' => ['slug' => 'hubspot', 'name' => 'HubSpot']],
                ],
            ], 200),
        ]));
        $curatedResp = $this->request('GET', "$this->base/integrations/composio/tools?toolkit=hubspot", $this->c->creator);
        self::assertSame(200, $curatedResp->getStatusCode(), (string) $curatedResp->getBody());
        $curatedTools = $this->json($curatedResp)['data'];
        $curatedSlugs = array_column($curatedTools, 'name');
        $curatedLabels = array_column($curatedTools, 'label');
        self::assertNotContains('HUBSPOT_ARCHIVE_BATCH_OF_QUOTES', $curatedSlugs);
        self::assertNotContains('HUBSPOT_ADD_ASSET_ASSOCIATION', $curatedSlugs);
        self::assertNotContains('HUBSPOT_ARCHIVE_CONTACT', $curatedSlugs);
        self::assertNotContains('HUBSPOT_OLD_ACTION', $curatedSlugs);
        self::assertContains('HUBSPOT_CREATE_CONTACT', $curatedSlugs);
        self::assertContains('HUBSPOT_CREATE_MEETING', $curatedSlugs);
        self::assertContains('Créer un contact', $curatedLabels);
        self::assertContains('Planifier un rendez-vous', $curatedLabels);
        self::assertContains('Créer une tâche', $curatedLabels);

        // Webinar detail exposes Airtable in `connected_toolkits` for the Webinar Studio MCP dropdown.
        $wb = $this->json($this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Webinaire Airtable',
        ]))['data'];
        $connectedSlugs = array_column($wb['connected_toolkits'], 'toolkit');
        self::assertContains('airtable', $connectedSlugs);
    }
}
