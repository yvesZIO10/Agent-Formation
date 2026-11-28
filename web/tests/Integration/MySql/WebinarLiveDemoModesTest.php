<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\DemoBrowserClient;
use Learning\Application\WebinarLiveSessions;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;

/**
 * Dual-mode & Hybrid Demo Agents integration tests:
 * - 3 explicit modes (`live_demo`, `slides`, `hybrid`)
 * - Encrypted sandbox demo credentials (`demo_password_enc` never leaked in responses)
 * - Rich Canva-like slides with embedded `library_video`, `metrics`, `poll`, `cta` blocks + tenant media isolation
 * - Live browser piloting lifecycle (`browser/start`, `browser_click`, `browser_highlight`, `switch_stage_mode`, close on conclude)
 * - Component poll voting for both slide-embedded polls and live-demo overlay polls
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

    public function testHybridModeRichSlidesEncryptedCredentialsLiveBrowserPilotingAndComponentPolls(): void
    {
        $video = $this->readyVideo();

        // 1. Create a Hybrid agent with live software piloting config, encrypted sandbox password and quick live polls.
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Agent Démo Hybride SaaS',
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
        self::assertSame('hybrid', $webinar['demo_mode']);
        self::assertTrue($webinar['live_demo_config']['has_demo_password']);
        self::assertTrue($webinar['live_demo_config']['allow_improvisation']);
        self::assertSame(['app.acme.test', 'docs.acme.test'], $webinar['live_demo_config']['allowed_domains']);
        self::assertCount(1, $webinar['live_polls']);

        // 2. Save rich Canva-like slides with embedded library_video, metrics, poll & CTA blocks.
        $richSlidesRes = $this->request('PUT', "$this->base/webinars/$wid/slides", $this->c->creator, [
            'slides' => [
                [
                    'kind' => 'slide',
                    'title' => 'Introduction & Vidéo',
                    'duration_sec' => 120,
                    'speaker_notes' => 'Présenter la plateforme et lancer la vidéo.',
                    'content' => [
                        'theme' => 'brand_gradient',
                        'layout' => 'split_media',
                        'eyebrow' => 'DÉMO LIVE',
                        'heading' => 'Pilotez vos opérations en temps réel',
                        'subheading' => 'Une vue unifiée pour toute votre équipe.',
                        'blocks' => [
                            ['id' => 'm1', 'type' => 'metrics', 'slot' => 'main', 'items' => [['value' => '3×', 'label' => 'Plus rapide']]],
                            ['id' => 'v1', 'type' => 'library_video', 'slot' => 'media', 'media_asset_id' => $video['asset'], 'title' => 'Parcours clé'],
                            ['id' => 'p1', 'type' => 'poll', 'slot' => 'main', 'question' => 'Votre priorité ?', 'options' => ['Temps', 'Qualité']],
                            ['id' => 'c1', 'type' => 'cta', 'slot' => 'main', 'label' => 'Réserver 15 min', 'url' => 'https://cal.acme.test/15'],
                        ],
                    ],
                ],
            ],
        ]);
        self::assertSame(200, $richSlidesRes->getStatusCode(), (string) $richSlidesRes->getBody());
        $savedSlide = $this->json($richSlidesRes)['data']['slides'][0];
        self::assertSame('brand_gradient', $savedSlide['content']['theme']);
        self::assertSame('split_media', $savedSlide['content']['layout']);
        self::assertCount(4, $savedSlide['content']['blocks']);
        self::assertSame($video['asset'], $savedSlide['media_asset_id']);

        // Cross-tenant library_video asset inside a slide block must be refused.
        $badSlideRes = $this->request('PUT', "$this->base/webinars/$wid/slides", $this->c->creator, [
            'slides' => [
                [
                    'kind' => 'slide',
                    'title' => 'Pirate',
                    'content' => [
                        'theme' => 'editorial_light',
                        'layout' => 'split_media',
                        'blocks' => [
                            ['id' => 'vx', 'type' => 'library_video', 'media_asset_id' => '019a0000-0000-7000-8000-000000000099'],
                        ],
                    ],
                ],
            ],
        ]);
        self::assertSame(422, $badSlideRes->getStatusCode());

        // 3. Activate agent & register a public prospect.
        self::assertSame(200, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['status' => 'live'])->getStatusCode());
        $reg = $this->json($this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'prospect@client.test',
            'first_name' => 'Amine',
        ]))['data'];
        parse_str((string) parse_url($reg['live_path'], PHP_URL_QUERY), $q);
        $token = (string) ($q['token'] ?? '');

        // Public room state exposes mode, rich slide blocks & live polls, but NEVER demo_username/password.
        $stateRes = $this->request('GET', "/api/public/webinars/$slug/live/state?token=$token", null);
        self::assertSame(200, $stateRes->getStatusCode(), (string) $stateRes->getBody());
        self::assertStringNotContainsString('sandbox@acme.test', (string) $stateRes->getBody());
        self::assertStringNotContainsString('SuperSecretDemo123!', (string) $stateRes->getBody());
        $room = $this->json($stateRes)['data'];
        self::assertSame('hybrid', $room['webinar']['demo_mode']);
        self::assertCount(1, $room['webinar']['live_polls']);

        // 4. Live browser start, real-time click & highlight tools, switch stage, and cleanup on conclude.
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

        // 5. Launch live overlay poll & vote on both the live overlay poll and the slide-embedded poll.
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

        $slidePollKey = 'slide:' . $savedSlide['id'] . ':p1';
        $voteSlidePoll = $this->request('POST', "/api/public/webinars/$slug/live/component-polls/vote", null, [
            'token' => $token,
            'poll_key' => $slidePollKey,
            'option_index' => 1,
        ]);
        self::assertSame(200, $voteSlidePoll->getStatusCode(), (string) $voteSlidePoll->getBody());
        self::assertSame(1, $this->json($voteSlidePoll)['data']['total']);
        self::assertSame(1, $this->json($voteSlidePoll)['data']['my_vote']);

        // 6. Concluding the demo automatically closes the live browser session.
        $conclude = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'conclude_webinar',
            'arguments' => ['summary' => 'Démo complète terminée'],
        ]);
        self::assertSame(200, $conclude->getStatusCode(), (string) $conclude->getBody());
        self::assertSame('closed', $this->connection()->fetchOne("SELECT status FROM webinar_browser_session WHERE browser_session_id = 'bsess-1111'"));
    }
}
