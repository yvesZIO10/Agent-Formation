<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\ComposioConnector;
use Learning\Application\WebinarLiveSessions;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;

/**
 * Lot 10, PR 3 : Live AI Webinar Room — dry-run creator rehearsal, registrant token guard,
 * GPT-Live WebRTC session opening, stage control tools (`go_to_slide`, `play_demo_video`,
 * `launch_poll`, `show_cta`, `conclude_webinar`), live poll voting, Q&A turns, and
 * anti-injection blocking of unapproved Composio tools in public live sessions.
 */
final class WebinarLiveSessionTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    private function fakeLiveOpenAi(FakeGuardedClient $http, string $key = 'sk-live-test'): void
    {
        $live = $this->service(WebinarLiveSessions::class);
        (new ReflectionProperty(WebinarLiveSessions::class, 'http'))->setValue($live, $http);
        (new ReflectionProperty(WebinarLiveSessions::class, 'apiKey'))->setValue($live, $key);
    }

    private function fakeComposio(FakeGuardedClient $http, string $key = 'comp-live-test'): void
    {
        $composio = $this->service(ComposioConnector::class);
        (new ReflectionProperty(ComposioConnector::class, 'http'))->setValue($composio, $http);
        (new ReflectionProperty(ComposioConnector::class, 'apiKey'))->setValue($composio, $key);
    }

    public function testRehearsalAndPublicLiveRoomStageToolsPollsAndAntiInjectionGuard(): void
    {
        $video = $this->readyVideo();
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Webinaire IA Interactif',
            'schedule_mode' => 'evergreen',
            'voice' => 'sillage',
            'cta' => ['label' => 'Réserver 15 min', 'url' => 'https://cal.example.com/15min'],
            'mcp_policy' => [
                'funnel_actions' => [],
                'live_tools' => [['toolkit' => 'googlecalendar', 'tool' => 'GOOGLECALENDAR_FIND_FREE_SLOTS']],
            ],
            'slides' => [
                ['kind' => 'slide', 'title' => 'Intro', 'speaker_notes' => 'Dire bonjour', 'content' => ['heading' => 'Bienvenue']],
                ['kind' => 'tutorial_video', 'title' => 'Démo produit', 'media_asset_id' => $video['asset'], 'content' => []],
                ['kind' => 'poll', 'title' => 'Votre besoin', 'content' => ['question' => 'Votre priorité ?', 'options' => ['Gagner du temps', 'Former les équipes']]],
                ['kind' => 'cta', 'title' => 'Conclusion', 'content' => ['button_label' => 'Réserver 15 min']],
            ],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $webinar = $this->json($created)['data'];
        $wid = $webinar['id'];
        $slug = $webinar['slug'];
        $pollSlideId = $webinar['slides'][2]['id'];

        // 1. Creator rehearsal works even while webinar is still `draft`; learner is refused (403).
        self::assertSame(403, $this->request('GET', "$this->base/webinars/$wid/rehearsal/state", $this->c->learner)->getStatusCode());
        $rehState = $this->request('GET', "$this->base/webinars/$wid/rehearsal/state", $this->c->creator);
        self::assertSame(200, $rehState->getStatusCode(), (string) $rehState->getBody());
        self::assertTrue($this->json($rehState)['data']['participant']['is_dry_run']);

        // Rehearsal opens GPT-Live WebRTC session with configured voice `sillage` and stage tools.
        $openAiDry = new FakeGuardedClient([
            new DiactorosJsonResponse(['session' => ['id' => 'live_dry_1'], 'transport' => ['sdp' => 'v=0 answer-dry']], 200),
        ]);
        $this->fakeLiveOpenAi($openAiDry);
        $drySession = $this->request('POST', "$this->base/webinars/$wid/rehearsal/session", $this->c->creator, ['sdp' => 'v=0 offer']);
        self::assertSame(200, $drySession->getStatusCode(), (string) $drySession->getBody());
        self::assertSame('v=0 answer-dry', $this->json($drySession)['sdp']);
        $sentToOpenAi = json_decode((string) $openAiDry->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('sillage', $sentToOpenAi['session']['audio']['output']['voice']);

        // Rehearsal turn is marked is_dry_run = 1 and never leaks to public attendees.
        self::assertSame(201, $this->request('POST', "$this->base/webinars/$wid/rehearsal/turns", $this->c->creator, [
            'kind' => 'participant_q',
            'content' => 'Question de répétition secrète',
        ])->getStatusCode());

        $root = "$this->base/webinars/$wid/rehearsal";
        $a = '?rehearsal=10921246-c121-48b0-9457-f61ead8fe354';
        $b = '?rehearsal=bd173512-8a46-4c56-b2e3-9a1424255564';
        self::assertSame(201, $this->request('POST', "$root/turns$a", $this->c->creator, [
            'kind' => 'participant_q',
            'content' => 'Nova A',
        ])->getStatusCode());
        self::assertSame(['Nova A'], array_column($this->json($this->request('GET', "$root/state$a", $this->c->creator))['data']['turns'], 'content'));
        self::assertSame([], $this->json($this->request('GET', "$root/state$b", $this->c->creator))['data']['turns']);

        // 2. Schedule webinar & register a public attendee.
        self::assertSame(200, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['status' => 'scheduled'])->getStatusCode());
        $reg = $this->json($this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'participant@client.test',
            'first_name' => 'Fatou',
        ]))['data'];
        parse_str((string) parse_url($reg['live_path'], PHP_URL_QUERY), $q);
        $token = (string) ($q['token'] ?? '');
        self::assertNotSame('', $token);

        // Invalid token is refused with 401.
        self::assertSame(401, $this->request('GET', "/api/public/webinars/$slug/live/state?token=badtoken", null)->getStatusCode());

        // Valid token enters room, records attendance, and does NOT see dry-run turns.
        $pubState = $this->request('GET', "/api/public/webinars/$slug/live/state?token=$token", null);
        self::assertSame(200, $pubState->getStatusCode(), (string) $pubState->getBody());
        self::assertStringNotContainsString('Question de répétition secrète', (string) $pubState->getBody());
        self::assertSame('Fatou', $this->json($pubState)['data']['participant']['name']);
        self::assertNotNull($this->connection()->fetchOne("SELECT attended_at FROM webinar_registration WHERE email = 'participant@client.test'"));

        $other = $this->json($this->request('POST', "/api/public/webinars/$slug/register", null, [
            'email' => 'orion-second@client.test',
            'first_name' => 'Idris',
        ]))['data'];
        parse_str((string) parse_url($other['live_path'], PHP_URL_QUERY), $otherQuery);
        $second = $otherQuery['token'];
        self::assertNotSame($token, $second);
        $room = $this->json($this->request('GET', "/api/public/webinars/$slug/live/state?token=$second", null))['data'];
        self::assertSame('Idris', $room['participant']['name']);
        self::assertSame([], $room['turns']);

        // 3. Stage tools execute cleanly and emit stage commands.
        $goSlide = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'go_to_slide',
            'arguments' => ['position' => 2],
        ]);
        self::assertSame(200, $goSlide->getStatusCode(), (string) $goSlide->getBody());
        self::assertSame('go_to_slide', $this->json($goSlide)['data']['stage_command']['action']);
        self::assertSame(2, $this->json($goSlide)['data']['stage_command']['position']);

        $playVid = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'play_demo_video',
            'arguments' => ['slide_position' => 2, 'start_sec' => 5],
        ]);
        self::assertSame(200, $playVid->getStatusCode());
        self::assertSame('play_video', $this->json($playVid)['data']['stage_command']['action']);

        // 4. Live poll voting + launch_poll returns updated tally.
        $vote = $this->request('POST', "/api/public/webinars/$slug/live/polls/$pollSlideId/vote", null, [
            'token' => $token,
            'option_index' => 1,
        ]);
        self::assertSame(200, $vote->getStatusCode(), (string) $vote->getBody());
        self::assertSame([0, 1], $this->json($vote)['data']['counts']);
        self::assertSame(1, $this->json($vote)['data']['my_vote']);

        $anotherVote = $this->request('POST', "/api/public/webinars/$slug/live/polls/$pollSlideId/vote", null, [
            'token' => $second,
            'option_index' => 0,
        ]);
        self::assertSame([1, 1], $this->json($anotherVote)['data']['counts']);
        self::assertSame(0, $this->json($anotherVote)['data']['my_vote']);
        $launchPoll = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'launch_poll',
            'arguments' => ['slide_position' => 3],
        ]);
        self::assertSame(200, $launchPoll->getStatusCode());
        self::assertSame(2, $this->json($launchPoll)['data']['output']['results']['total']);

        // 5. Prompt-injection defense: calling an UNAPPROVED Composio tool in public live room is refused (403) and logged as blocked!
        $this->fakeComposio(new FakeGuardedClient([]));
        $injected = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'call_composio_tool',
            'arguments' => ['toolkit' => 'hubspot', 'tool_name' => 'HUBSPOT_DELETE_EVERYTHING', 'arguments' => []],
        ]);
        self::assertSame(403, $injected->getStatusCode());

        // Missing OpenAI key on `/live/session` returns 503 Service Unavailable (not misleading 403).
        $this->fakeLiveOpenAi(new FakeGuardedClient([]), '');
        $noKey = $this->request('POST', "/api/public/webinars/$slug/live/session", null, [
            'token' => $token,
            'sdp' => 'v=0 offer',
        ]);
        self::assertSame(503, $noKey->getStatusCode(), (string) $noKey->getBody());

        // A tool this agent was not given is refused, even called straight by the public client (422).
        $notGiven = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'complete_onboarding_step',
            'arguments' => ['status' => 'completed'],
        ]);
        self::assertSame(422, $notGiven->getStatusCode(), (string) $notGiven->getBody());

        // `search_knowledge` reads only the sources chosen for this agent: none chosen, a company course stays out of reach.
        $courseResp = $this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Compta']);
        self::assertSame(201, $courseResp->getStatusCode(), (string) $courseResp->getBody());
        $courseId = $this->json($courseResp)['data']['id'];
        $this->connection()->executeStatement(
            "INSERT INTO knowledge_chunk (id, workspace_id, course_id, lesson_id, kind, position, label, body, start_ms, end_ms, language, hash, embedding, indexed, created_at)
             VALUES (UNHEX(REPLACE(UUID(), '-', '')), UNHEX(?), UNHEX(?), NULL, 'text', 0, 'Annulation facture', 'Pour annuler une facture validée, créez un avoir dans le menu Comptabilité.', NULL, NULL, 'fr-FR', SHA2('test_chunk', 256), NULL, 0, NOW())",
            [str_replace('-', '', $this->c->id()), str_replace('-', '', $courseId)],
        );
        $kbResp = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'search_knowledge',
            'arguments' => ['query' => 'Comment annuler une facture ?'],
        ]);
        self::assertSame(200, $kbResp->getStatusCode(), (string) $kbResp->getBody());
        self::assertSame([], $this->json($kbResp)['data']['output']['matches']);
        self::assertStringNotContainsString('avoir', (string) $kbResp->getBody());

        // 6. Conclude webinar marks left_at and returns conclusion stage command + CTA.
        $conclude = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'conclude_webinar',
            'arguments' => ['summary' => 'Merci Fatou pour vos questions !'],
        ]);
        self::assertSame(200, $conclude->getStatusCode(), (string) $conclude->getBody());
        self::assertSame('conclude', $this->json($conclude)['data']['stage_command']['action']);
        self::assertNotNull($this->connection()->fetchOne("SELECT left_at FROM webinar_registration WHERE email = 'participant@client.test'"));

        // Concluding again (the hang-up after the agent, a replay) redoes nothing and returns the result kept.
        $again = $this->request('POST', "/api/public/webinars/$slug/live/tools", null, [
            'token' => $token,
            'name' => 'conclude_webinar',
            'arguments' => ['summary' => 'Encore'],
        ]);
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame('conclude', $this->json($again)['data']['stage_command']['action']);
        self::assertSame(
            $this->json($conclude)['data']['stage_command']['qualification_score'],
            $this->json($again)['data']['stage_command']['qualification_score'],
        );
        self::assertSame(1, (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM webinar_live_turn t JOIN webinar_registration r ON r.id = t.registration_id
             WHERE r.email = 'participant@client.test' AND t.kind = 'concluded'",
        ));

        // The room writes what is said, never a stage turn such as the conclusion (422).
        $forged = $this->request('POST', "/api/public/webinars/$slug/live/turns", null, [
            'token' => $token,
            'kind' => 'concluded',
            'content' => 'Fin',
        ]);
        self::assertSame(422, $forged->getStatusCode(), (string) $forged->getBody());
    }
}
