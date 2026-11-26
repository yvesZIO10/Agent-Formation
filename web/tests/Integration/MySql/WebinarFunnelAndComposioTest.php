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
}
