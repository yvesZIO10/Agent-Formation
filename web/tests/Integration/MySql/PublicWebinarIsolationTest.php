<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/**
 * Lot 11, PR 11.1 : Cross-tenant isolation tests for all public webinar funnel,
 * public live room, and internal webinar relay routes (resolves the open audit item
 * from SUIVI.md on public unauthenticated webinar routes).
 */
final class PublicWebinarIsolationTest extends AgentTestCase
{
    private Company $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beta = $this->company('webinar-beta');
    }

    public function testCrossWorkspaceTokensIdsAudioAndVisibilityAreStrictlyIsolated(): void
    {
        // Create & publish webinar A (company alpha) and webinar B (company beta), each with a poll slide.
        $webA = $this->createPublishedWebinar($this->c, 'Webinaire Alpha', 'public');
        $webB = $this->createPublishedWebinar($this->beta, 'Webinaire Beta', 'public');
        $draftB = $this->createWebinar($this->beta, 'Brouillon Secret Beta', 'public');
        $internalB = $this->createPublishedWebinar($this->beta, 'Interne Entreprise Beta', 'workspace');

        // 1. Draft and workspace-only webinars of Beta are invisible on all public funnel endpoints.
        foreach ([$draftB['slug'], $internalB['slug']] as $hiddenSlug) {
            self::assertSame(404, $this->request('GET', "/api/public/webinars/$hiddenSlug", null)->getStatusCode());
            self::assertSame(404, $this->request('GET', "/api/public/webinars/$hiddenSlug/ics", null)->getStatusCode());
            self::assertSame(404, $this->request('GET', "/api/public/webinars/$hiddenSlug/logo", null)->getStatusCode());
            self::assertSame(422, $this->request('POST', "/api/public/webinars/$hiddenSlug/register", null, [
                'first_name' => 'Intrus',
                'last_name' => 'Test',
                'email' => 'intrus@example.com',
            ])->getStatusCode());
        }

        // 2. Register one attendee on Alpha and one attendee on Beta.
        $regA = $this->registerAttendee($webA['slug'], 'alice@alpha.test');
        $regB = $this->registerAttendee($webB['slug'], 'bob@beta.test');

        // Create a live question on Beta so we have a real Beta question UUID to attack from Alpha.
        $qB = $this->request('POST', "/api/public/webinars/{$webB['slug']}/live/questions", null, [
            'token' => $regB['token'],
            'question' => 'Question confidentielle Beta',
        ]);
        self::assertSame(201, $qB->getStatusCode(), (string) $qB->getBody());
        $questionIdB = $this->json($qB)['data']['question']['id'];
        $initialBetaUpvotes = (int) $this->em()->getConnection()->fetchOne(
            'SELECT upvotes FROM webinar_question WHERE id = ?',
            [Uuid::fromString($questionIdB)->getBytes()],
            [ParameterType::BINARY],
        );

        // 3. Alpha's registrant token is rejected (401) on EVERY Beta live endpoint.
        $tokenA = $regA['token'];
        $slugB = $webB['slug'];
        $pollSlideB = $webB['poll_slide_id'];

        $crossRoutes = [
            ['GET', "/api/public/webinars/$slugB/live/state?token=" . rawurlencode($tokenA), []],
            ['GET', "/api/public/webinars/$slugB/live/deck.pdf?token=" . rawurlencode($tokenA), []],
            ['GET', "/api/public/webinars/$slugB/live/audio?token=" . rawurlencode($tokenA) . "&key=webinars/{$webB['id']}/audio/slide-1.mp3", []],
            ['POST', "/api/public/webinars/$slugB/live/sync", ['token' => $tokenA, 'current_slide' => 0]],
            ['POST', "/api/public/webinars/$slugB/live/questions", ['token' => $tokenA, 'question' => 'Intrusion']],
            ['POST', "/api/public/webinars/$slugB/live/questions/$questionIdB/upvote", ['token' => $tokenA]],
            ['POST', "/api/public/webinars/$slugB/live/questions/answer-next", ['token' => $tokenA]],
            ['POST', "/api/public/webinars/$slugB/live/session", ['token' => $tokenA, 'sdp' => 'v=0']],
            ['POST', "/api/public/webinars/$slugB/live/tools", ['token' => $tokenA, 'name' => 'go_to_slide', 'arguments' => ['position' => 1]]],
            ['POST', "/api/public/webinars/$slugB/live/turns", ['token' => $tokenA, 'kind' => 'participant_q', 'content' => 'Probe']],
            ['POST', "/api/public/webinars/$slugB/live/polls/$pollSlideB/vote", ['token' => $tokenA, 'option_index' => 0]],
            ['POST', "/api/public/webinars/$slugB/live/component-polls/vote", ['token' => $tokenA, 'poll_key' => 'p1', 'option_index' => 0]],
            ['POST', "/api/public/webinars/$slugB/live/browser/start", ['token' => $tokenA]],
            ['POST', "/api/public/webinars/$slugB/live/browser/close", ['token' => $tokenA]],
        ];

        foreach ($crossRoutes as [$method, $path, $body]) {
            $res = $this->request($method, $path, null, $body);
            self::assertSame(401, $res->getStatusCode(), "Expected 401 for cross-tenant token on $method $path");
        }

        // 4. Using Alpha's valid room with Beta's resource IDs (question ID, poll slide ID, audio path) is refused.
        $slugA = $webA['slug'];
        $crossUpvote = $this->request('POST', "/api/public/webinars/$slugA/live/questions/$questionIdB/upvote", null, [
            'token' => $tokenA,
        ]);
        self::assertSame(422, $crossUpvote->getStatusCode());

        $crossPollVote = $this->request('POST', "/api/public/webinars/$slugA/live/polls/$pollSlideB/vote", null, [
            'token' => $tokenA,
            'option_index' => 0,
        ]);
        self::assertSame(422, $crossPollVote->getStatusCode());

        $crossAudio = $this->request(
            'GET',
            "/api/public/webinars/$slugA/live/audio?token=" . rawurlencode($tokenA)
                . '&key=' . rawurlencode("webinars/{$webB['id']}/audio/slide-1.mp3"),
            null,
        );
        self::assertSame(404, $crossAudio->getStatusCode());

        // Path traversal on audio key is also rejected.
        $traversalAudio = $this->request(
            'GET',
            "/api/public/webinars/$slugA/live/audio?token=" . rawurlencode($tokenA)
                . '&key=' . rawurlencode("webinars/{$webA['id']}/audio/../../{$webB['id']}/audio/slide-1.mp3"),
            null,
        );
        self::assertSame(404, $traversalAudio->getStatusCode());

        // Verify Beta's question upvotes remained untouched.
        $betaUpvotes = (int) $this->em()->getConnection()->fetchOne(
            'SELECT upvotes FROM webinar_question WHERE id = ?',
            [Uuid::fromString($questionIdB)->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame($initialBetaUpvotes, $betaUpvotes);

        // 5. Internal relay endpoints strictly reject missing or invalid X-Webinar-Relay-Secret (403).
        foreach (['room-config', 'session', 'tools', 'turn', 'moderate'] as $endpoint) {
            $noSecret = $this->request('POST', "/api/internal/webinar-relay/$endpoint", null, [
                'webinar_id' => $webB['id'],
            ]);
            self::assertSame(403, $noSecret->getStatusCode(), "Missing secret must fail on $endpoint");

            $badSecret = $this->request('POST', "/api/internal/webinar-relay/$endpoint", null, [
                'webinar_id' => $webB['id'],
            ], ['X-Webinar-Relay-Secret' => 'wrong-secret']);
            self::assertSame(403, $badSecret->getStatusCode(), "Wrong secret must fail on $endpoint");
        }
    }

    /** @return array{id:string,slug:string,poll_slide_id:string} */
    private function createWebinar(Company $company, string $title, string $visibility): array
    {
        $res = $this->request('POST', "/api/workspaces/{$company->id()}/webinars", $company->creator, [
            'title' => $title,
            'schedule_mode' => 'evergreen',
            'visibility' => $visibility,
            'slides' => [
                ['kind' => 'slide', 'title' => 'Intro', 'speaker_notes' => 'Bonjour', 'content' => ['heading' => $title]],
                ['kind' => 'poll', 'title' => 'Sondage', 'content' => ['question' => 'Votre choix ?', 'options' => ['Option A', 'Option B']]],
            ],
        ]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $data = $this->json($res)['data'];

        return [
            'id' => (string) $data['id'],
            'slug' => (string) $data['slug'],
            'poll_slide_id' => (string) $data['slides'][1]['id'],
        ];
    }

    /** @return array{id:string,slug:string,poll_slide_id:string} */
    private function createPublishedWebinar(Company $company, string $title, string $visibility): array
    {
        $web = $this->createWebinar($company, $title, $visibility);
        $pub = $this->request('PATCH', "/api/workspaces/{$company->id()}/webinars/{$web['id']}", $company->creator, ['status' => 'scheduled']);
        self::assertSame(200, $pub->getStatusCode(), (string) $pub->getBody());

        return $web;
    }

    /** @return array{token:string} */
    private function registerAttendee(string $slug, string $email): array
    {
        $res = $this->request('POST', "/api/public/webinars/$slug/register", null, [
            'first_name' => 'Participant',
            'last_name' => 'Test',
            'email' => $email,
        ]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $data = $this->json($res)['data'];
        parse_str((string) parse_url((string) ($data['live_path'] ?? ''), PHP_URL_QUERY), $q);
        $token = (string) ($q['token'] ?? '');
        self::assertNotSame('', $token);

        return ['token' => $token];
    }
}
