<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Infrastructure\AfterResponse;
use Shared\Domain\ValueObjects\Id;

/** The agent shares a work between helpers (SubAgents): each does its part in a thread of its own, it gets their reports. */
final class AgentHelpersTest extends ConversationTestCase
{
    use PlaysTheAgent;

    private const PARTS = ['tasks' => [
        ['title' => 'Produit A', 'instructions' => 'Cherche le prix de A.'],
        ['title' => 'Produit B', 'instructions' => 'Cherche le prix de B.'],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(ConversationToolbox::class)->register($this->tool('write_document'));
    }

    public function testEachHelperHasReadTheThreadAndTheAgentGetsAllTheReportsAtOnce(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([
                ['type' => 'thinking', 'thinking' => 'Partageons.', 'signature' => 'sig'],
                self::use('t1', 'get_job_status', []),
                self::use('d1', 'delegate', self::PARTS),
                self::use('t2', 'write_document', ['n' => 1]),
            ], 'tool_use'),
            $this->text('A vaut 10.'),
            $this->text('B vaut 20.'),
            $this->text('A est le moins cher.'),
        ]);

        $this->say($id, 'Compare A et B');

        [$agent, $first, $second, $last] = $this->streamed();
        // Word for word what the agent read, so the provider has it already.
        self::assertSame([$agent['system'], $agent['tools'], $agent['model']], [$first['system'], $first['tools'], $first['model']]);
        self::assertSame(array_column($agent['messages'][0]['content'], 'text'), array_column($first['messages'][0]['content'], 'text'));
        self::assertSame(['thinking', 'tool_use', 'tool_use', 'tool_use'], array_column($first['messages'][1]['content'], 'type'));
        self::assertSame(['user', 'assistant', 'user'], array_column($first['messages'], 'role'));
        $given = $first['messages'][2]['content'];
        self::assertSame(['tool_result', 'tool_result', 'tool_result', 'text'], array_column($given, 'type'));
        self::assertEqualsCanonicalizing(['t1', 'd1', 't2'], array_column($given, 'tool_use_id'));
        self::assertStringContainsString("L'agent s'en occupe", $given[array_search('t2', array_column($given, 'tool_use_id'), true)]['content'], 'not done yet, and not for it');
        self::assertStringStartsWith("<travail_confie>\nTu es maintenant l'aide n° 1 sur 2.", $given[3]['text']);
        self::assertStringContainsString('« Produit A »', $given[3]['text']);
        self::assertStringContainsString('« Produit B »', $second['messages'][2]['content'][3]['text']);

        $results = $last['messages'][2]['content'];
        self::assertSame(['t1', 'd1', 't2'], array_column($results, 'tool_use_id'));
        self::assertFalse($results[1]['is_error']);
        self::assertEquals([
            ['title' => 'Produit A', 'status' => 'done', 'report' => 'A vaut 10.'],
            ['title' => 'Produit B', 'status' => 'done', 'report' => 'B vaut 20.'],
        ], json_decode($results[1]['content'], true)['reports']);

        // The page: one thread, where the helpers are a line each.
        self::assertSame(['Compare A et B', '', 'A est le moins cher.'], $this->words($id));
        self::assertSame('complete', $this->ending($id));
        $started = array_values(array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'tool-call' && ($e['data']['name'] ?? '') === 'delegate'))[0]['data'];
        self::assertSame([['Produit A', 'queued'], ['Produit B', 'queued']], array_map(static fn(array $a): array => [$a['title'], $a['status']], $started['agents']));
        $told = array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'agent-progress' && $e['data']['agent'] === $started['agents'][1]['id']);
        self::assertSame(['running', 'done'], array_values(array_unique(array_column(array_column($told, 'data'), 'status'))));
        self::assertSame('B vaut 20.', $this->only(array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'tool-result' && $e['data']['name'] === 'delegate'), 'tool-result')['result']['reports'][1]['report']);

        // And nowhere else: not even the bell, which tells the end of the work of the agent alone.
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_work WHERE notify_at IS NOT NULL'));
        $list = $this->json($this->request('GET', $this->base, $this->a->creator));
        self::assertSame([$id], array_column($list['conversations'] ?? $list['data'] ?? $list, 'id'));
        self::assertSame(404, $this->request('GET', "$this->base/{$started['agents'][0]['id']}", $this->a->creator)->getStatusCode());
        self::assertSame(404, $this->request('POST', "$this->base/{$started['agents'][0]['id']}/messages", $this->a->creator, ['text' => 'Bonjour'])->getStatusCode());
    }

    public function testWhatAHelperMayDoIsJudgedHere(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('d1', 'delegate', ['tasks' => [['title' => 'Une part', 'instructions' => 'Fais tout.']]]),
            $this->answer([
                self::use('h1', 'write_document', ['n' => 1]),
                self::use('h2', 'start_recording', []),
                self::use('h3', 'ask_questions', ['questions' => []]),
                self::use('h4', 'delegate', self::PARTS),
                self::use('h5', 'call_app_api', ['method' => 'DELETE', 'path' => "$this->base/$id"]),
                self::use('h6', 'memory', ['command' => 'create', 'path' => '/memories/x.md', 'file_text' => 'x']),
            ], 'tool_use'),
            $this->text('Seul le document est écrit.'),
            $this->text('Voilà.'),
        ]);

        $this->say($id, 'Fais tout');

        self::assertSame([['name' => 'write_document', 'input' => ['n' => 1]]], $this->calls);
        $results = array_last($this->streamed()[2]['messages'])['content'];
        self::assertSame([false, true, true, true, true, true], array_column($results, 'is_error'));
        self::assertStringContainsString('demande son clic', $results[4]['content']);
        self::assertSame([], $this->connection()->fetchFirstColumn("SELECT name FROM conversation_tool_call WHERE status = 'pending'"), 'no card nobody would see');
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation'));
        self::assertSame('complete', $this->ending($id));
    }

    public function testAReviewerReadsTheWordsOfTheCreatorAndTheResultAndChangesNothing(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Pour quelle année ?')]);
        $this->say($id, 'Fais le bilan des ventes', [$this->drop($id, 'ventes.csv', 'mois;total')]);
        $review = fn(string $use): array => $this->answer([
            ['type' => 'thinking', 'thinking' => 'Je doute du total.', 'signature' => 'sig'],
            self::use($use, 'review', ['what' => 'Document « Bilan » (id 7)']),
        ], 'tool_use');
        $this->answers([
            $review('r1'),
            $this->answer([self::use('h1', 'write_document', ['n' => 1]), self::use('h2', 'search_conversations', ['query' => 'bilan'])], 'tool_use'),
            $this->text('Le total est 42, pas 40.'),
            $review('r2'),
            $this->text('Rien à corriger.'),
            $review('r3'),
            $this->text('Voilà le bilan.'),
        ]);
        $this->say($id, '2026, en une page');

        [, $agent, $reviewer, $told, $corrected, , , $last] = $this->streamed();
        // What the agent has in cache, then a thread of its own.
        self::assertSame([$agent['system'], $agent['tools']], [$reviewer['system'], $reviewer['tools']]);
        self::assertSame(['user'], array_column($reviewer['messages'], 'role'));
        $read = implode("\n", array_column($reviewer['messages'][0]['content'], 'text'));
        foreach (["Fais le bilan des ventes\n\n---\n\n2026, en une page", 'Document « Bilan » (id 7)', '`$INPUT_DIR/ventes.csv`', '<contexte_demobox>'] as $needed) {
            self::assertStringContainsString($needed, $read);
        }
        self::assertContains('container_upload', array_column($reviewer['messages'][0]['content'], 'type'), 'the file of the creator, to compare with');
        self::assertStringNotContainsString('Pour quelle année', $read, 'the agent does not plead');
        self::assertStringNotContainsString('Je doute', (string) json_encode($reviewer['messages'], JSON_UNESCAPED_UNICODE));

        self::assertSame([], $this->calls, 'it only looks');
        $results = array_last($told['messages'])['content'];
        self::assertSame([true, false], array_column($results, 'is_error'));
        self::assertStringContainsString('Le total est 42, pas 40.', array_last($corrected['messages'])['content'][0]['content']);
        self::assertStringContainsString('déjà été relu 2 fois', array_last($last['messages'])['content'][0]['content']);
        self::assertSame('Voilà le bilan.', array_last($this->words($id)));
    }

    public function testAReviewerWithoutASandboxIsGivenWhatTheFilesSay(): void
    {
        $id = $this->thread();
        $file = $this->drop($id, 'ventes.csv', 'janvier;42');
        $this->openRouterModel();
        $this->creatorChat('openai/gpt-test');
        $this->answers([$this->toolUse('r1', 'review', ['what' => 'Le bilan']), $this->text('Rien à corriger.'), $this->text('Voilà.')]);
        $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Fais le bilan', 'files' => [$file]]);
        $this->service(AfterResponse::class)->run();

        $read = $this->streamed()[1];
        self::assertSame('openai/gpt-test', $read['model'], 'the model of the thread');
        self::assertSame(['text'], array_values(array_unique(array_column($read['messages'][0]['content'], 'type'))));
        $said = implode("\n", array_column($read['messages'][0]['content'], 'text'));
        self::assertStringContainsString('(« ventes.csv », joint par le créateur)', $said);
        self::assertStringContainsString('janvier;42', $said);
        self::assertStringNotContainsString('INPUT_DIR', $said);
        self::assertStringNotContainsString('bac à sable', $said);
        self::assertSame('Voilà.', array_last($this->words($id)));
    }

    /** Seen with a small model: the list of the parts came as text, its JSON in quotes. */
    public function testAListWrittenAsTextIsRead(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('d1', 'delegate', ['tasks' => json_encode(self::PARTS['tasks'])]), $this->text('A vaut 10.'), $this->text('B vaut 20.'), $this->text('Voilà.')]);
        $this->say($id, 'Compare A et B');

        self::assertSame(['Compare A et B', 'Je prépare cela.', 'Voilà.'], $this->words($id));
        self::assertSame(['content' => '[1] {'], $this->service(ConversationToolbox::class)->read('write_document', ['content' => '[1] {']), 'a text stays a text');
    }

    public function testTheReportSaysWhatFailedAndTheOthersCount(): void
    {
        $id = $this->thread();
        $refused = ['broken' => ['status' => 400, 'error' => ['type' => 'invalid_request_error', 'message' => 'Bad']]] + $this->text('');
        $this->answers([$this->toolUse('d1', 'delegate', self::PARTS), $refused, $this->text('B vaut 20.'), $this->text('Je n\'ai que B.')]);

        $this->say($id, 'Compare A et B');

        $result = array_last($this->streamed()[3]['messages'])['content'][0];
        [$a, $b] = json_decode($result['content'], true)['reports'];
        self::assertFalse($result['is_error']);
        self::assertSame(['failed', '', 'done'], [$a['status'], $a['report'], $b['status']]);
        self::assertNotSame('', $a['problem']);
        self::assertSame('complete', $this->ending($id), 'the failure of one helper is not the one of the agent');

        $this->answers([$this->toolUse('d2', 'delegate', self::PARTS), $refused, $refused, $this->text('Je fais autrement.')]);
        $this->say($id, 'Recommence');
        self::assertTrue(array_last(array_last($this->streamed())['messages'])['content'][0]['is_error']);
    }

    public function testWhatTheHelpersSpendIsWhatTheAnswerCosts(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('d1', 'delegate', self::PARTS), $this->text('A vaut 10.'), $this->text('B vaut 20.'), $this->text('Voilà.')]);
        $this->priced(fn() => $this->say($id, 'Compare A et B'));

        $credits = array_column(array_filter($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'], static fn(array $m): bool => $m['role'] === 'assistant'), 'credits');
        self::assertCount(2, $credits);
        self::assertEqualsWithDelta(3 * $credits[1], $credits[0], 0.001, 'its own, and those of the two helpers');
        self::assertGreaterThan(0, $credits[1]);
        self::assertEqualsWithDelta(array_sum($credits), (float) $this->work($id)['credits_spent'], 0.001);
    }

    // ------------------------------------------------------------------ a process dies

    public function testCutBeforeTheHelpersExistItCallsThemOnceAndTheWorkersDoTheRest(): void
    {
        $id = $this->asked('Compare A et B');
        $this->left($id, [self::use('d1', 'delegate', self::PARTS)], calls: ['d1' => ToolCallStatus::RUNNING]);
        $this->answers([$this->text('A vaut 10.'), $this->text('B vaut 20.'), $this->text('A est le moins cher.')]);

        self::assertTrue($this->worker());

        self::assertSame(['Compare A et B', '', 'A est le moins cher.'], $this->words($id));
        self::assertSame(3, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation'));
        self::assertFalse($this->worker(), 'nothing left');
    }

    public function testCutBetweenTheLastReportAndTheAgentTheReportsStillReachIt(): void
    {
        $id = $this->waiting($this->text('A vaut 10.'), $this->text('B vaut 20.'));
        // The process of each helper dies right after it.
        $this->connection()->executeStatement("UPDATE conversation_work SET status = 'done', is_open = NULL WHERE origin = 'delegate'");
        self::assertFalse($this->worker(), 'the agent waits for its helpers, no process has it');
        $this->answers([$this->text('Aucun rapport.')]);

        $this->service(ConversationTurns::class)->sweepHelpers();
        $this->service(ConversationTurns::class)->sweepHelpers();

        self::assertTrue($this->worker());
        self::assertCount(2, json_decode(array_last($this->streamed()[1]['messages'])['content'][0]['content'], true)['reports']);
        self::assertSame('complete', $this->ending($id));
    }

    // ------------------------------------------------------------------ the creator acts meanwhile

    public function testTheAgentAnswersWhileItsHelpersWorkAndTheyHearItToo(): void
    {
        $id = $this->waiting($this->text('Entendu, en francs.'), $this->text('A vaut 6 000 F.'), $this->text('B vaut 12 000 F.'), $this->text('A est le moins cher.'));
        self::assertSame(409, $this->request('POST', "$this->base/$id/regenerate", $this->a->creator)->getStatusCode());
        self::assertSame(409, $this->request('DELETE', "$this->base/$id", $this->a->creator)->getStatusCode());

        $this->say($id, 'En francs, stp');

        [$waits, $words] = array_last($this->streamed()[1]['messages'])['content'];
        self::assertStringContainsString('encore au travail', $waits['content']);
        self::assertSame('En francs, stp', $words['text']);
        self::assertSame('delegated', $this->ending($id));
        self::assertTrue($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['running'], 'the page keeps following');

        self::assertTrue($this->worker());

        foreach ([2, 3] as $helper) {
            self::assertStringContainsString("Le créateur vient d'écrire à l'agent : « En francs, stp »", json_encode(array_last($this->streamed()[$helper]['messages']), JSON_UNESCAPED_UNICODE));
        }
        $told = array_last($this->streamed()[4]['messages'])['content'][0]['text'];
        self::assertStringStartsWith('<notification_demobox>', $told);
        self::assertStringContainsString('B vaut 12 000 F.', $told);
        self::assertSame(['Compare A et B', 'Je prépare cela.', 'En francs, stp', 'Entendu, en francs.', 'A est le moins cher.'], $this->words($id));
        self::assertSame('complete', $this->ending($id));
    }

    public function testStopStopsTheHelpersToo(): void
    {
        $id = $this->waiting($this->text('Je m\'étais arrêté là.'));

        $this->press($id, 'stop');

        self::assertSame(['stopped'], $this->connection()->fetchFirstColumn('SELECT DISTINCT status FROM conversation_work'));
        self::assertCount(1, $this->streamed());
        self::assertFalse($this->worker());
        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame([false, 'stopped'], [$thread['running'], $thread['work']['status']]);

        // The agent is not told twice, nor its helpers called again.
        $this->press($id, 'resume');
        $results = $this->streamed()[1]['messages'][2]['content'];
        self::assertSame(['stopped', 'stopped'], array_column(json_decode($results[0]['content'], true)['reports'], 'status'));
        self::assertSame('complete', $this->ending($id));
    }

    public function testAStopSeenByTheAgentAfterTheReportsStillHolds(): void
    {
        $id = $this->waiting($this->text('Rien de plus.'));
        // The click comes while no process has the agent, and its helpers end at that moment.
        $this->service(ConversationTurns::class)->halt($this->em()->find(ConversationEntity::class, new Id($id)), 'stop');
        $this->connection()->executeStatement("UPDATE conversation_work SET status = 'done', is_open = NULL WHERE origin = 'delegate'");
        $this->service(ConversationTurns::class)->sweepHelpers();

        self::assertTrue($this->worker());

        self::assertSame('stopped', $this->work($id)['status']);
        self::assertCount(1, $this->streamed());
    }

    public function testPauseHoldsTheHelpersThenEachGoesOn(): void
    {
        $id = $this->waiting($this->text('A vaut 10.'), $this->text('B vaut 20.'), $this->text('Voilà.'));

        $this->press($id, 'pause');

        self::assertSame(['paused'], $this->connection()->fetchFirstColumn('SELECT DISTINCT status FROM conversation_work'));
        self::assertFalse($this->worker(), 'a pause lasts');
        self::assertCount(1, $this->streamed());
        $running = fn(): bool => $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['running'];
        self::assertFalse($running());

        // They still end what they have in hand: the thread is not at rest yet, and going on takes the pause back.
        $this->connection()->executeStatement("UPDATE conversation_work SET status = 'running', asked = 'pause' WHERE origin = 'delegate'");
        self::assertTrue($running());
        $this->press($id, 'resume');
        self::assertCount(4, $this->streamed());
        self::assertSame(['Compare A et B', 'Je prépare cela.', 'Voilà.'], $this->words($id));
        self::assertSame('complete', $this->ending($id));
        self::assertSame(3, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_work'), 'the same works');
    }

    public function testTheHelpersGoWithTheThread(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('d1', 'delegate', self::PARTS), $this->text('A vaut 10.'), $this->text('B vaut 20.'), $this->text('Voilà.'), $this->text('Autrement dit.')]);
        $this->say($id, 'Compare A et B');

        self::assertSame(202, $this->request('POST', "$this->base/$id/regenerate", $this->a->creator)->getStatusCode());
        $this->service(AfterResponse::class)->run();
        self::assertStringContainsString('A vaut 10.', json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_UNICODE), 'what they found is not lost with the answer');
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation'));

        $this->answers([$this->toolUse('d2', 'delegate', self::PARTS), $this->text('A vaut 10.'), $this->text('B vaut 20.'), $this->text('Voilà.')]);
        $this->say($id, 'Encore');
        self::assertSame(3, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation'));
        self::assertSame(204, $this->request('DELETE', "$this->base/$id", $this->a->creator)->getStatusCode());
        self::assertSame(['0', '0'], array_map(fn(string $table): string => (string) $this->connection()->fetchOne("SELECT COUNT(*) FROM $table"), ['conversation', 'conversation_work']));
    }

    /**
     * A thread whose agent has called two helpers that no process has begun yet.
     *
     * @param array<string,mixed> ...$then The answers after the call.
     */
    private function waiting(array ...$then): string
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('d1', 'delegate', self::PARTS), ...$then]);
        $this->when('tool-call', fn() => $this->connection()->executeStatement("UPDATE conversation_work SET available_at = NOW() + INTERVAL 1 HOUR WHERE origin = 'delegate'"));
        $this->say($id, 'Compare A et B');
        self::assertSame(['delegated', 'delegated'], [$this->ending($id), $this->work($id)['status']]);
        self::assertCount(1, $this->streamed());
        self::assertSame(null, $this->service(ConversationWorks::class)->due());

        return $id;
    }
}
