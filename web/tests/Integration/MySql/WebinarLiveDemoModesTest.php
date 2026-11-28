<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\DemoBrowserClient;
use Learning\Application\WebinarLiveSessions;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;

/**
 * Live Software Demo Agents integration tests:
 * - Pure live software demo mode (`live_demo` enforced, legacy slide/hybrid inputs normalized to `live_demo`)
 * - Encrypted sandbox demo credentials (`demo_password_enc` never leaked in responses, decrypted only for `demo-browser`)
 * - Live browser piloting lifecycle (`browser/start`, `browser_click`, `browser_highlight`, automatic close on `conclude_webinar`)
 * - Live quick poll overlay launch (`launch_poll` with `poll_id`) & voting (`component-polls/vote`)
 */
final class WebinarLiveDemoModesTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    private function fakeDemoBrowser(FakeGuardedClient $http): void
    {
        $browser = $this->service(DemoBrowserClient::class);
        (new ReflectionProperty(DemoBrowserClient::class, 'http'))->setValue($browser, $http);
        (new ReflectionProperty(DemoBrowserClient::class, 'baseUrl'))->setValue($browser, 'http://demo-browser.test:3100');
        (new ReflectionProperty(DemoBrowserClient::class, 'secret'))->setValue($browser, 'test-secret');
    }

    public function testLiveSoftwareDemoEncryptedCredentialsPilotingAndOverlayPolls(): void
    {
        // 1. Create a Live Software Demo agent with encrypted sandbox password and quick live polls.
        // Passing a legacy mode value (`hybrid` or `slides`) is always normalized to `live_demo`.
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Agent Démo Logiciel SaaS',
            'schedule_mode' => 'evergreen',
            'demo_mode' => 'hybrid',
            'product_url' => 'https://app.acme.test/dashboard',
            'live_demo_config' => [
                'target_url' => 'https://app.acme.test/dashboard',
                'allowed_domains' => ['app.acme.test', 'docs.acme.test'],
                'allow_improvisation' => true,
                'auto_login' => true,
                'login_url' => 'https://app.acme.test/login',
                'demo_username' => 'sandbox@acme.test',
                'demo_password' => 'SuperSecretDemo123!',
                'guide_steps' => [
                    ['title' => 'Vue globale', 'goal' => 'Montrer le tableau de bord', 'url_hint' => '/dashboard'],
                ],
                'forbidden_actions' => ['Ne pas supprimer de clients'],
            ],
            'live_polls' => [
                ['id' => 'live_q1', 'question' => 'Quel CRM utilisez-vous ?', 'options' => ['HubSpot', 'Salesforce', 'Autre']],
            ],
            'cta' => ['label' => 'Essayer gratuitement', 'url' => 'https://app.acme.test/signup'],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $bodyStr = (string) $created->getBody();
        self::assertStringNotContainsString('SuperSecretDemo123!', $bodyStr);
        self::assertStringNotContainsString('demo_password_enc', $bodyStr);

        $webinar = $this->json($created)['data'];
        $wid = $webinar['id'];
        $slug = $webinar['slug'];
        self::assertSame('live_demo', $webinar['demo_mode']);
        self::assertTrue($webinar['live_demo_config']['has_demo_password']);
        self::assertTrue($webinar['live_demo_config']['allow_improvisation']);
        self::assertSame(['app.acme.test', 'docs.acme.test'], $webinar['live_demo_config']['allowed_domains']);
        self::assertCount(1, $webinar['live_polls']);

        // 2. Activate agent & register a public prospect.
        self::assertSame(200, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, [
            'status' => 'live',
            'demo_mode' => 'slides',
        ])->getStatusCode());
        $reg = $this->json($this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'prospect@client.test',
            'first_name' => 'Amine',
        ]))['data'];
        parse_str((string) parse_url($reg['live_path'], PHP_URL_QUERY), $q);
        $token = (string) ($q['token'] ?? '');

        // Public room state enforces `live_demo`, exposes live polls, and NEVER leaks demo_username/password.
        $stateRes = $this->request('GET', "/api/public/webinars/$slug/live/state?token=$token", null);
        self::assertSame(200, $stateRes->getStatusCode(), (string) $stateRes->getBody());
        self::assertStringNotContainsString('sandbox@acme.test', (string) $stateRes->getBody());
        self::assertStringNotContainsString('SuperSecretDemo123!', (string) $stateRes->getBody());
        $room = $this->json($stateRes)['data'];
        self::assertSame('live_demo', $room['webinar']['demo_mode']);
        self::assertCount(1, $room['webinar']['live_polls']);

        // 3. Live browser start, real-time click & highlight tools, and cleanup on conclude.
        $fakeBrowserHttp = new FakeGuardedClient([
            new DiactorosJsonResponse([
                'session_id' => 'bsess-1111',
                'stream_token' => 'tok-secret-256bit',
                'viewport' => ['width' => 1280, 'height' => 720],
                'allowed_domains' => ['app.acme.test', 'docs.acme.test'],
                'observation' => [
                    'url' => 'https://app.acme.test/dashboard',
                    'title' => 'Acme Dashboard',
                    'elements' => [['id' => 1, 'role' => 'button', 'label' => 'Nouveau projet']],
                ],
            ], 201),
            new DiactorosJsonResponse([
                'ok' => true,
                'action' => 'click',
                'clicked' => 'Nouveau projet',
                'observation' => [
                    'url' => 'https://app.acme.test/projects/new',
                    'title' => 'Nouveau projet',
                    'elements' => [],
                ],
            ], 200),
            new DiactorosJsonResponse([
                'ok' => true,
                'action' => 'highlight',
                'highlighted' => 'Bouton Enregistrer',
                'observation' => ['url' => 'https://app.acme.test/projects/new', 'title' => 'Nouveau projet', 'elements' => []],
            ], 200),
            new DiactorosJsonResponse(['closed' => true], 200),
        ]);
        $this->fakeDemoBrowser($fakeBrowserHttp);

        $startedBrowser = $this->request('POST', "/api/public/webinars/$slug/live/browser/start", null, ['token' => $token]);
        self::assertSame(201, $startedBrowser->getStatusCode(), (string) $startedBrowser->getBody());
        $bData = $this->json($startedBrowser)['data'];
        self::assertSame('bsess-1111', $bData['browser_session_id']);
        self::assertSame('/live-browser/stream/bsess-1111?t=tok-secret-256bit', $bData['stream_url']);

        // Verify decrypted sandbox password was passed internally to `demo-browser` on session start.
        $startPayload = json_decode((string) $fakeBrowserHttp->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($startPayload['auto_login']);
        self::assertSame('sandbox@acme.test', $startPayload['demo_username']);
        self::assertSame('SuperSecretDemo123!', $startPayload['demo_password']);

        // Execute real-time `browser_click` and `browser_highlight` tools.
        $clickRes = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'browser_click',
            'arguments' => ['element_id' => 1, 'label' => 'Nouveau projet'],
        ]);
        self::assertSame(200, $clickRes->getStatusCode(), (string) $clickRes->getBody());
        self::assertSame('live_app', $this->json($clickRes)['data']['stage_command']['mode']);

        $hlRes = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'browser_highlight',
            'arguments' => ['target_text' => 'Enregistrer', 'label' => 'Bouton Enregistrer'],
        ]);
        self::assertSame(200, $hlRes->getStatusCode(), (string) $hlRes->getBody());

        // 4. Launch live overlay poll & vote on it.
        $launchLivePoll = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'launch_poll',
            'arguments' => ['poll_id' => 'live_q1'],
        ]);
        self::assertSame(200, $launchLivePoll->getStatusCode(), (string) $launchLivePoll->getBody());
        self::assertSame('launch_live_poll', $this->json($launchLivePoll)['data']['stage_command']['action']);

        $voteLive = $this->request('POST', "/api/public/webinars/$slug/live/component-polls/vote", null, [
            'token' => $token,
            'poll_key' => 'live:live_q1',
            'option_index' => 0,
        ]);
        self::assertSame(200, $voteLive->getStatusCode(), (string) $voteLive->getBody());
        self::assertSame(1, $this->json($voteLive)['data']['total']);
        self::assertSame(0, $this->json($voteLive)['data']['my_vote']);

        // 5. Concluding the demo automatically closes the live browser session.
        $conclude = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'conclude_webinar',
            'arguments' => ['summary' => 'Démo complète terminée'],
        ]);
        self::assertSame(200, $conclude->getStatusCode(), (string) $conclude->getBody());
        self::assertSame('closed', $this->connection()->fetchOne("SELECT status FROM webinar_browser_session WHERE browser_session_id = 'bsess-1111'"));
    }

    public function testPerAgentKnowledgeSourceWhitelistingIsolatesInternalDocs(): void
    {
        // Create two notes in the single central Workspace Knowledge Base: one public pricing note, one internal HR note.
        $publicNote = $this->request('POST', "$this->base/knowledge/text", $this->c->creator, [
            'title' => 'Tarifs Produit Acme',
            'content' => 'Notre forfait Pro coûte 99 euros par mois avec intégration HubSpot incluse.',
        ]);
        self::assertSame(201, $publicNote->getStatusCode(), (string) $publicNote->getBody());
        $publicId = $this->json($publicNote)['data']['id'];

        $secretNote = $this->request('POST', "$this->base/knowledge/text", $this->c->creator, [
            'title' => 'Grille interne confidentielle',
            'content' => 'Code interne secret SALAIRE-CONFIDENTIEL-9999 réservé aux ressources humaines.',
        ]);
        self::assertSame(201, $secretNote->getStatusCode(), (string) $secretNote->getBody());

        // Create a Demo Agent authorized ONLY on the public pricing note (`kb_item_ids`).
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Agent Démo Isolé KB',
            'schedule_mode' => 'evergreen',
            'product_url' => 'https://app.acme.test',
            'kb_item_ids' => [$publicId],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $webinar = $this->json($created)['data'];
        $wid = $webinar['id'];
        $slug = $webinar['slug'];
        self::assertSame([$publicId], $webinar['kb_item_ids']);

        // Reject unknown / cross-tenant kb_item_ids with 422.
        $badPatch = $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, [
            'kb_item_ids' => ['019a0000-0000-7000-8000-000000000099'],
        ]);
        self::assertSame(422, $badPatch->getStatusCode());

        // Scoped `/knowledge/search` with `item_ids` finds pricing and NEVER leaks the internal HR note.
        $searchOk = $this->request('POST', "$this->base/knowledge/search", $this->c->creator, [
            'q' => 'tarif forfait HubSpot',
            'kind' => 'knowledge',
            'item_ids' => [$publicId],
        ]);
        self::assertSame(200, $searchOk->getStatusCode(), (string) $searchOk->getBody());
        self::assertStringContainsString('99 euros', (string) $searchOk->getBody());

        $searchBlocked = $this->request('POST', "$this->base/knowledge/search", $this->c->creator, [
            'q' => 'SALAIRE-CONFIDENTIEL-9999 ressources humaines',
            'kind' => 'knowledge',
            'item_ids' => [$publicId],
        ]);
        self::assertSame(200, $searchBlocked->getStatusCode(), (string) $searchBlocked->getBody());
        self::assertSame([], $this->json($searchBlocked)['data']['chunks']);

        // Live agent `search_knowledge` tool respects `kb_item_ids` strictly (no leakage of internal docs or courses).
        self::assertSame(200, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['status' => 'live'])->getStatusCode());
        $reg = $this->json($this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'buyer@client.test',
            'first_name' => 'Léa',
        ]))['data'];
        parse_str((string) parse_url($reg['live_path'], PHP_URL_QUERY), $q);
        $token = (string) ($q['token'] ?? '');

        $livePricing = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'search_knowledge',
            'arguments' => ['query' => 'forfait Pro HubSpot'],
        ]);
        self::assertSame(200, $livePricing->getStatusCode(), (string) $livePricing->getBody());
        self::assertStringContainsString('99 euros', (string) $livePricing->getBody());

        $liveSecret = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'search_knowledge',
            'arguments' => ['query' => 'SALAIRE-CONFIDENTIEL-9999'],
        ]);
        self::assertSame(200, $liveSecret->getStatusCode(), (string) $liveSecret->getBody());
        self::assertSame([], $this->json($liveSecret)['data']['output']['matches']);
    }
}
