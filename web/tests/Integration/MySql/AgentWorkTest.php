<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\AiModels;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Application\Services\CreditEstimator;
use Billing\Application\Services\CreditRates;
use Billing\Application\Services\Credits;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\ValueObjects\MessageStatus;
use Conversation\Domain\ValueObjects\ToolCallStatus;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Presentation\RequestHandlers\Api\Workspaces\ConversationEventsRequestHandler;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;

/**
 * A work of the agent outlives the process that carries it: cut at any point, it goes on from there, and what was done
 * is never done again. The dead process is played by the rows it would have left; the worker by worker().
 */
class AgentWorkTest extends ConversationTestCase
{
    use PlaysTheAgent;

    protected function setUp(): void
    {
        parent::setUp();
        // A tool that acts, next to the two of the base: one waits for a click, one only looks.
        $this->service(ConversationToolbox::class)->register($this->tool('write_document'));
    }

    // ------------------------------------------------------------------ several threads at once

    /** What is done in a thread without a work holds no other one: two that started together used to wait for each other. */
    public function testAThreadThatStartsHoldsNoOther(): void
    {
        $works = $this->service(ConversationWorks::class);
        $thread = fn(): ConversationEntity => $this->em()->find(ConversationEntity::class, new Id($this->thread()));
        $works->seen($asked = $thread());
        $works->wake($asked, $this->a->creator, 'message');
        $works->ask($thread(), 'stop');
        $works->spent($thread(), 1.0);
        $works->helped($thread());
        $works->rouse($thread(), $this->a->creator, 'schedule');

        // Another request, for a thread newer than all of those.
        $other = DriverManager::getConnection($this->connection()->getParams());
        $other->executeStatement('SET SESSION foreign_key_checks = 0, innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        $id = (new Id())->getValue()->getBytes();
        self::assertSame(1, $other->executeStatement(
            "INSERT INTO conversation_work (id, workspace_id, conversation_id, user_id, origin, start_position, status, is_open, available_at, created_at) VALUES (?, ?, ?, ?, 'message', 0, 'queued', 1, NOW(), NOW())",
            [$id, $id, $id, $id],
            array_fill(0, 4, ParameterType::BINARY),
        ));
        $other->rollBack();
        $other->close();
    }

    // ------------------------------------------------------------------ the process dies

    public function testARequestThatDiesBeforeItStartsIsTakenByTheWorker(): void
    {
        $id = $this->asked('Bonjour');
        $this->answers([$this->text('Me voici.')]);

        self::assertNull($this->service(ConversationWorks::class)->due(), 'the request has a few seconds to start it itself');
        self::assertTrue($this->worker());
        self::assertFalse($this->worker(), 'once');

        self::assertSame(['Bonjour', 'Me voici.'], $this->words($id));
        self::assertSame('done', $this->work($id)['status']);
    }

    public function testCutWhileTheAnswerIsWrittenItIsAskedAgainAndTheHalfGoes(): void
    {
        $id = $this->asked('Bonjour');
        $half = $this->left($id, [['type' => 'text', 'text' => 'Je comm']], MessageStatus::STREAMING);
        $this->answers([$this->text('Je commence.')]);

        self::assertTrue($this->worker());

        self::assertSame(['Bonjour', 'Je commence.'], $this->words($id));
        self::assertSame($half, $this->only($this->events($id), 'message-gone')['message_id'], 'the page takes the half away');
        self::assertCount(1, $this->streamed()[0]['messages'], 'the model never sees the half');
    }

    public function testWhatRanBeforeTheCutNeverRunsAgain(): void
    {
        $id = $this->asked('Écris trois documents');
        $this->left($id, [
            self::use('t1', 'write_document', ['n' => 1]),
            self::use('t2', 'write_document', ['n' => 2]),
            self::use('t3', 'write_document', ['n' => 3]),
        ], calls: ['t1' => ToolCallStatus::DONE, 't2' => ToolCallStatus::RUNNING]);
        $this->answers([$this->text('Vérifions le deuxième.')]);

        self::assertTrue($this->worker());

        self::assertSame([['name' => 'write_document', 'input' => ['n' => 3]]], $this->calls, 'neither the one done, nor the one that may have been');
        [$one, $two, $three] = $this->streamed()[0]['messages'][2]['content'];
        self::assertSame(['t1', false, ['n' => 1]], [$one['tool_use_id'], $one['is_error'], json_decode($one['content'], true)]);
        self::assertTrue($two['is_error']);
        self::assertStringContainsString('résultat est inconnu', $two['content']);
        self::assertFalse($three['is_error']);
        self::assertSame('complete', $this->ending($id));
    }

    public function testALookThatWasCutIsTakenAgain(): void
    {
        $id = $this->asked('Où en est-on ?');
        $this->left($id, [self::use('t1', 'get_job_status', ['request' => 'r1'])], calls: ['t1' => ToolCallStatus::RUNNING]);
        $this->answers([$this->text('Presque fini.')]);

        self::assertTrue($this->worker());

        self::assertCount(1, $this->calls);
        self::assertFalse($this->streamed()[0]['messages'][2]['content'][0]['is_error']);
    }

    public function testCutBetweenTheActionsAndTheirResults(): void
    {
        $id = $this->asked('Écris un document');
        $this->left($id, [self::use('t1', 'write_document', ['n' => 1])], calls: ['t1' => ToolCallStatus::DONE]);
        $this->answers([$this->text('Il est écrit.')]);

        self::assertTrue($this->worker());

        self::assertSame([], $this->calls);
        self::assertSame('tool_result', $this->streamed()[0]['messages'][2]['content'][0]['type']);
        self::assertSame('complete', $this->ending($id));
    }

    public function testACardStillWaitsAfterARestart(): void
    {
        $id = $this->asked('Lance le film');
        $this->left($id, [self::use('t1', 'start_recording', [])], calls: ['t1' => ToolCallStatus::PENDING]);

        self::assertTrue($this->worker());

        self::assertSame([], $this->calls);
        self::assertSame([], $this->streamed());
        self::assertSame(['waiting', 'waiting'], [$this->ending($id), $this->work($id)['status']]);
    }

    public function testAWorkThatKillsEachOfItsProcessesIsGivenUpAndItsActionsLeftThere(): void
    {
        $id = $this->asked('Écris un document');
        $this->left($id, [self::use('t1', 'write_document', ['n' => 1])]);
        $this->connection()->executeStatement('UPDATE conversation_work SET attempts = 3');

        self::assertTrue($this->worker());

        self::assertSame('failed', $this->ending($id));
        self::assertStringContainsString('interrompu plusieurs fois', $this->only($this->events($id), 'error')['message']);
        self::assertFalse($this->worker(), 'nobody takes it again');

        // Another request does not start the old action by surprise: the agent is told, and decides.
        $this->answers([$this->text("D'accord.")]);
        $this->say($id, 'Laisse tomber, bonjour');
        self::assertSame([], $this->calls);
        [$result, $words] = $this->streamed()[0]['messages'][2]['content'];
        self::assertStringContainsString("arrêté avant d'enregistrer cette action", $result['content']);
        self::assertSame('Laisse tomber, bonjour', $words['text']);
    }

    public function testResumingTakesUpWhatWasLeftUndone(): void
    {
        $id = $this->asked('Écris un document');
        $this->left($id, [self::use('t1', 'write_document', ['n' => 1])]);
        $this->connection()->executeStatement('UPDATE conversation_work SET attempts = 3');
        $this->worker();
        $this->answers([$this->text('Il est écrit.')]);

        $this->press($id, 'resume');

        self::assertCount(1, $this->calls);
        self::assertSame(['Écris un document', '', 'Il est écrit.'], $this->words($id));
        self::assertSame(409, $this->request('POST', "$this->base/$id/resume", $this->a->creator)->getStatusCode(), 'nothing left to take up');
    }

    public function testTheClickWhoseProcessDiedIsToldAndNotRunAgain(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'start_recording', []), $this->text('Je vérifie.')]);
        $this->say($id, 'Lance le film');
        $this->connection()->executeStatement("UPDATE conversation_tool_call SET status = 'running', decided_at = NOW() - INTERVAL 1 MINUTE, decided_by_id = (SELECT user_id FROM conversation_work LIMIT 1)");

        $this->service(ConversationTurns::class)->sweepClicks();
        self::assertTrue($this->worker());

        self::assertSame([], $this->calls);
        self::assertStringContainsString('résultat est inconnu', $this->streamed()[1]['messages'][2]['content'][0]['content']);
        self::assertSame('complete', $this->ending($id));
    }

    /** What a long action sets aside is written with it: whatever becomes of its process, the credits come back, once. */
    public function testWhatAClickSetsAsideComesBack(): void
    {
        $turns = $this->service(ConversationTurns::class);
        $rates = new CreditRates($this->em(), $this->service(AiModels::class), $this->service(OpenRouterCatalog::class), 1000, 20, 600);
        $estimator = new ReflectionProperty($turns, 'creditEstimator');
        $was = $estimator->getValue($turns);
        $estimator->setValue($turns, new CreditEstimator($rates, $this->service(Credits::class)));
        $aside = fn(): array => array_map(floatval(...), $this->connection()->fetchNumeric('SELECT c.allocated, t.credits_reserved FROM workspace_credit c JOIN conversation_tool_call t ON t.workspace_id = c.workspace_id') ?: []);
        $during = [];
        $this->service(ConversationToolbox::class)->register($this->during('start_recording', static function () use (&$during, $aside): void {
            $during = $aside();
        }));
        try {
            $id = $this->thread();
            $this->answers([$this->toolUse('t1', 'start_recording', []), $this->text('Lancé.'), $this->text('Je vérifie.')]);
            $this->say($id, 'Lance le film');
            $this->click($id, $this->only($this->events($id), 'confirmation')['tool_call_id'], ['decision' => 'confirm']);
            self::assertGreaterThan(0.0, $during[0]);
            self::assertSame($during[0], $during[1]);
            self::assertSame([0.0, 0.0], $aside());

            // Dead in the middle: the credits of another action, set aside meanwhile, stay there.
            $this->connection()->executeStatement("UPDATE conversation_tool_call SET status = 'running', decided_at = NOW() - INTERVAL 1 MINUTE, credits_reserved = ?", [$during[0]]);
            $this->connection()->executeStatement('UPDATE workspace_credit SET allocated = ?', [$during[0] + 7.0]);
            $turns->sweepClicks();
            $turns->sweepClicks();
            self::assertSame([7.0, 0.0], $aside());
        } finally {
            $estimator->setValue($turns, $was);
        }
    }

    public function testSomeoneWhoLeftTheCompanyActsNoMore(): void
    {
        $id = $this->asked('Écris un document');
        $this->left($id, [self::use('t1', 'write_document', ['n' => 1])]);
        $this->connection()->executeStatement("DELETE FROM workspace_membership WHERE role = 'creator'");

        self::assertTrue($this->worker());

        self::assertSame([[], []], [$this->calls, $this->streamed()]);
        self::assertSame('failed', $this->work($id)['status']);
    }

    // ------------------------------------------------------------------ the provider fails

    public function testAnAnswerCutIsAskedAgainWithoutShowingTwice(): void
    {
        $id = $this->thread();
        $this->answers([
            ['broken' => ['cut' => true]] + $this->text('Une réponse coup'),
            ['broken' => ['event' => 'overloaded_error']] + $this->text('Une réponse'),
            ['broken' => ['status' => 529, 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]] + $this->text(''),
            $this->text('Une réponse entière.'),
        ]);

        $this->say($id, 'Bonjour');

        self::assertSame(['Bonjour', 'Une réponse entière.'], $this->words($id));
        self::assertCount(3, array_keys(array_column($this->events($id), 'type'), 'message-gone', true));
        self::assertSame('complete', $this->ending($id));
    }

    /** The network is cut as far as the names of the servers: the address is the platform's own, so it is asked again, not refused. */
    public function testAServiceWhoseNameIsNotFoundForAMomentIsAskedAgain(): void
    {
        $id = $this->thread();
        $this->relayTo('http://service.invalid', self::KEY);
        $this->when('message-gone', fn() => $this->relayTo(self::$url, self::KEY));
        $this->answers([$this->text('Me voici.')]);

        $this->say($id, 'Bonjour');

        self::assertSame(['Bonjour', 'Me voici.'], $this->words($id));
        self::assertSame('complete', $this->ending($id));
    }

    public function testAProviderThatDoesNotAnswerIsTriedLaterThenTheWorkCanBeResumed(): void
    {
        $id = $this->thread();
        $this->world(['cut' => true, 'answer' => $this->text('Une réponse coup')]);

        $this->say($id, 'Bonjour');

        self::assertSame('queued', $this->work($id)['status'], 'the worker tries again, page open or not');
        self::assertTrue($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['running']);
        self::assertNotContains('error', array_column($this->events($id), 'type'));
        self::assertTrue($this->worker());
        self::assertTrue($this->worker());
        self::assertFalse($this->worker(), 'three times, then it says so');
        self::assertSame('failed', $this->ending($id));
        $problem = $this->only($this->events($id), 'error')['message'];
        self::assertStringContainsString('ne répond pas', $problem);
        $work = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['work'];
        self::assertSame(['failed', $problem], [$work['status'], $work['problem']], 'said again to a page opened later');

        $this->world(['cut' => false, 'answers' => [$this->text('Me revoici.')]]);
        $this->creatorChat('demobox-fast');
        $this->press($id, 'resume');
        $models = array_column($this->streamed(), 'model');
        self::assertNotSame($models[0], end($models), 'by the model the back office has since chosen');
        self::assertSame(['Bonjour', 'Me revoici.'], $this->words($id), 'nothing left of the failure');
        self::assertSame('complete', $this->ending($id));
    }

    public function testARequestThatCanNeverSucceedIsNotRepeated(): void
    {
        foreach ([
            ['status' => 400, 'error' => ['type' => 'invalid_request_error', 'message' => 'Bad']],
            ['status' => 500, 'headers' => ['x-should-retry: false'], 'error' => ['type' => 'api_error', 'message' => 'No']],
            ['status' => 429, 'error' => ['type' => 'rate_limit_error', 'message' => 'Limit', 'details' => ['error_code' => 'enforced_spend_limit_reached']]],
        ] as $broken) {
            $this->world(['requests' => []]);
            $id = $this->thread();
            $this->answers([['broken' => $broken] + $this->text('')]);
            $this->say($id, 'Bonjour');
            self::assertCount(1, $this->streamed(), (string) $broken['status']);
            self::assertSame('failed', $this->ending($id));
        }
    }

    public function testARefusalOfTheModelRunsNothingItWrote(): void
    {
        $id = $this->thread();
        $this->answers([['stop_reason' => 'refusal', 'stop_details' => ['category' => 'cyber']] + $this->toolUse('t1', 'write_document', [])]);

        $this->say($id, 'Fais ceci');

        self::assertSame([], $this->calls);
        self::assertStringContainsString('refusé de répondre', $this->only($this->events($id), 'error')['message']);
    }

    public function testACallThatIsNotJsonIsNotRunAndTheModelIsTold(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([['type' => 'tool_use', 'id' => 't1', 'name' => 'write_document', 'json' => '{"title":"Fact']], 'tool_use'),
            $this->toolUse('t2', 'write_document', ['title' => 'Factures']),
            $this->text('Écrit.'),
        ]);

        $this->say($id, 'Écris un document');

        self::assertSame([['name' => 'write_document', 'input' => ['title' => 'Factures']]], $this->calls);
        self::assertStringContainsString('illisibles', $this->streamed()[1]['messages'][2]['content'][0]['content']);
        self::assertSame('complete', $this->ending($id));
    }

    public function testAnAnswerTooLongGoesOnInSmallerPieces(): void
    {
        $id = $this->thread();
        $long = ['stop_reason' => 'max_tokens'] + $this->toolUse('t1', 'write_document', ['n' => 1]);
        $this->answers([$long, $this->text('La suite.')]);

        $this->say($id, 'Écris un document');

        self::assertSame([], $this->calls, 'a call cut is not run');
        $sent = $this->streamed()[1]['messages'];
        self::assertSame(['text'], array_column($sent[1]['content'], 'type'), 'what was whole is kept');
        self::assertStringContainsString('<notification_demobox>', $sent[2]['content'][0]['text']);
        self::assertSame(['Écris un document', 'Je prépare cela.', 'La suite.'], $this->words($id), 'the creator does not see what only the agent reads');

        $other = $this->thread();
        $this->answers([$long, $long, $long, $long]);
        $this->say($other, 'Encore');
        self::assertSame('failed', $this->ending($other), 'not for ever');
    }

    public function testAnEmptyAnswerIsAskedAgain(): void
    {
        $id = $this->thread();
        $this->answers([$this->answer([], 'end_turn'), $this->text('Pardon, me voici.')]);

        $this->say($id, 'Bonjour');

        self::assertSame(['Bonjour', 'Pardon, me voici.'], $this->words($id));
    }

    public function testAnAnswerTheProviderPausesGoesOnAsItCame(): void
    {
        $id = $this->thread();
        $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'prix']];
        $this->answers([
            $this->answer([['type' => 'thinking', 'thinking' => 'Cherchons.', 'signature' => 'sig'], $search], 'pause_turn'),
            $this->text('Voici le prix.'),
        ]);
        // Written while it searches: only what the provider ran can follow, the words come after.
        $this->when('message', fn(ConversationEntity $thread) => $this->write($thread, 'En francs, stp'));
        $this->world(['answers' => [...$this->state()['answers'], $this->text('En francs : 600.')]]);

        $this->say($id, 'Quel est le prix ?');

        $second = $this->streamed()[1]['messages'];
        self::assertSame(['user', 'assistant'], array_column($second, 'role'), 'nothing after a paused answer');
        self::assertEquals(['thinking', 'server_tool_use'], array_column($second[1]['content'], 'type'), 'sent back as it came');
        $third = $this->streamed()[2]['messages'];
        self::assertSame('En francs, stp', end($third)['content'][0]['text']);
        self::assertSame(['Quel est le prix ?', '', 'En francs, stp', 'Voici le prix.', 'En francs : 600.'], $this->words($id));
    }

    public function testARequestRefusedByMistakeGoesToAnotherModelWhenItCan(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Bonjour')]);
        $this->say($id, 'Bonjour');

        $sent = $this->streamed()[0];
        self::assertSame('default', $sent['fallbacks']);
        self::assertStringContainsString('server-side-fallback-2026-07-01', $this->betas()[0]);
    }

    // ------------------------------------------------------------------ the creator acts meanwhile

    public function testWordsWrittenWhileAnActionRunsAreReadWithItsResult(): void
    {
        $id = $this->thread();
        $this->world(['title' => 'Un document bleu']);
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('En bleu, entendu.')]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->write($thread, 'En bleu, finalement'));

        $this->say($id, 'Écris un document');

        self::assertCount(2, $this->streamed(), 'one answer to both');
        $last = $this->streamed()[1]['messages'];
        self::assertSame(['tool_result', 'text'], array_column(end($last)['content'], 'type'));
        self::assertSame('En bleu, finalement', end($last)['content'][1]['text']);
        self::assertSame('complete', $this->ending($id));
        self::assertSame('Un document bleu', $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['title'], 'named all the same');
    }

    public function testWordsWrittenDuringTheLastAnswerGetTheirs(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Voilà.'), $this->text('Et voici le reste.')]);
        $this->when('text-delta', fn(ConversationEntity $thread) => $this->write($thread, 'Et le reste ?'));

        $this->say($id, 'Fais ceci');

        self::assertCount(2, $this->streamed());
        self::assertSame(['Fais ceci', 'Voilà.', 'Et le reste ?', 'Et voici le reste.'], $this->words($id));
        self::assertCount(1, array_keys(array_column($this->events($id), 'type'), 'finish', true), 'one work, one end');
    }

    public function testAMessageSentWhileAnotherProcessWorksIsKeptForIt(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Aux deux.')]);
        self::assertSame(202, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un'])->getStatusCode());
        self::assertSame(202, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Deux'])->getStatusCode());
        foreach (['regenerate' => 'POST', '' => 'DELETE'] as $path => $method) {
            self::assertSame(409, $this->request($method, rtrim("$this->base/$id/$path", '/'), $this->a->creator)->getStatusCode(), 'the past does not change under its feet');
        }

        $this->service(AfterResponse::class)->run();

        self::assertCount(1, $this->streamed());
        // Then what the platform tells of the moment.
        self::assertSame(['Un', 'Deux'], array_slice(array_column($this->streamed()[0]['messages'][0]['content'], 'text'), 0, -1));
    }

    public function testStopKeepsWhatWasWrittenAndTheWorkCanBeResumed(): void
    {
        $id = $this->thread();
        $long = str_repeat('Une très longue réponse. ', 30);
        $this->answers([$this->text($long), $this->text('Et la fin.')]);
        $this->world(['slow' => 1.6]);
        $this->when('text-delta', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, 'stop'));

        $this->say($id, 'Parle longtemps');

        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame(['stopped', false, 'stopped'], [$this->ending($id), $thread['running'], $thread['work']['status']]);
        self::assertSame('stopped', $thread['messages'][1]['status']);
        self::assertStringStartsWith('Une t', $thread['messages'][1]['text']);
        self::assertLessThan(strlen($long), strlen($thread['messages'][1]['text']));

        $this->world(['slow' => 0]);
        $this->press($id, 'resume');
        $sent = $this->streamed()[1]['messages'];
        self::assertSame($thread['messages'][1]['text'], $sent[1]['content'][0]['text'], 'the agent knows where it stopped');
        self::assertStringContainsString('reprends où tu en étais', $sent[2]['content'][0]['text']);
        self::assertSame('complete', $this->ending($id));
    }

    public function testStopBetweenTwoActionsLeavesTheSecondUndone(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([self::use('t1', 'write_document', ['n' => 1]), self::use('t2', 'write_document', ['n' => 2])], 'tool_use'),
            $this->text('Je n\'ai fait que le premier.'),
        ]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, 'stop'));

        $this->say($id, 'Écris deux documents');

        self::assertCount(1, $this->calls);
        self::assertSame('stopped', $this->ending($id));

        $this->say($id, 'Où en es-tu ?');
        $results = $this->streamed()[1]['messages'][2]['content'];
        self::assertSame([false, true], [$results[0]['is_error'], $results[1]['is_error']]);
        self::assertStringContainsString("n'a pas été exécutée", $results[1]['content']);
        self::assertCount(1, $this->calls);
    }

    public function testStopThenAnotherMessageStopsAndReadsIt(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([self::use('t1', 'write_document', ['n' => 1]), self::use('t2', 'write_document', ['n' => 2])], 'tool_use'),
            $this->text('Bien, en rouge.'),
        ]);
        $this->when('tool-call', function (ConversationEntity $thread): void {
            $this->service(ConversationWorks::class)->ask($thread, 'stop');
            $this->write($thread, 'Non, en rouge');
        });

        $this->say($id, 'Écris deux documents');

        self::assertCount(1, $this->calls, 'the second one is not made for nothing');
        self::assertSame('Bien, en rouge.', array_last($this->words($id)));
        self::assertSame('complete', $this->ending($id));
    }

    public function testThePageIsToldWhenNothingIsLeftToDo(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Un.'), $this->text('Deux.')]);
        $this->say($id, 'Premier');
        $stream = fn(): string => implode('', [...$this->service(ConversationEventsRequestHandler::class)->frames($this->em()->find(ConversationEntity::class, new Id($id)), 0, 1)]);

        $last = array_last($this->events($id))['seq'];
        self::assertStringEndsWith("event: finish\ndata: {\"status\":\"complete\"}\n\nevent: idle\ndata: {\"after\":{$last}}\n\n", $stream());

        // Written after the end: that `finish` is not the last word.
        self::assertSame(202, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Second'])->getStatusCode());
        self::assertStringNotContainsString('event: idle', $stream());
        $this->service(AfterResponse::class)->run();
        self::assertStringEndsWith('data: {"after":' . array_last($this->events($id))['seq'] . "}\n\n", $stream());
    }

    public function testPauseWaitsBetweenTwoActionsThenResumeGoesOn(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([self::use('t1', 'write_document', ['n' => 1]), self::use('t2', 'write_document', ['n' => 2])], 'tool_use'),
            $this->text('Les deux sont écrits.'),
        ]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, 'pause'));

        $this->say($id, 'Écris deux documents');

        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame(['paused', false, 'paused'], [$this->ending($id), $thread['running'], $thread['work']['status']]);
        self::assertCount(1, $this->calls);
        self::assertCount(1, $this->streamed());
        self::assertFalse($this->worker(), 'a pause lasts');

        $this->press($id, 'resume');
        self::assertCount(2, $this->calls, 'the second one, not the first again');
        self::assertSame('complete', $this->ending($id));
        self::assertCount(1, $this->connection()->fetchAllAssociative('SELECT id FROM conversation_work'), 'the same work');
    }

    public function testAWorkOnPauseIsSeenFromElsewhereByItsCreatorAndByTheAgent(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Il vous attend.')]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, 'pause'));
        $this->say($id, 'Écris un document');

        $lines = $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/work", $this->a->creator))['data'];
        self::assertSame(['paused'], array_column($lines, 'held'));
        $this->say($this->thread(), 'Où en es-tu ?');
        self::assertMatchesRegularExpression("/\(fil {$id}\)[^\n]*ton travail est en pause, à sa demande/", json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------ the clicks

    public function testCardsAreClickedInAnyOrderAndReadTogether(): void
    {
        [$id, $cards] = $this->twoCards([$this->text('Les deux sont lancés.')]);

        self::assertFalse($this->click($id, $cards[1], ['decision' => 'confirm'])['answering'], 'the first still waits');
        self::assertCount(1, $this->streamed());
        self::assertTrue($this->click($id, $cards[0], ['decision' => 'confirm'])['answering']);

        self::assertCount(2, $this->calls);
        self::assertSame(['t1', 't2'], array_column($this->streamed()[1]['messages'][2]['content'], 'tool_use_id'));
        self::assertSame('complete', $this->ending($id));
    }

    public function testARefusalWithItsReasonIsAnsweredAtOnceAndTheOtherCardStays(): void
    {
        [$id, $cards] = $this->twoCards([$this->text('En trois étapes, alors.'), $this->text('Le second est lancé.')]);

        self::assertTrue($this->click($id, $cards[0], ['decision' => 'cancel', 'reason' => 'Trop long, trois étapes'])['answering']);

        [$refused, $waiting, $words] = $this->streamed()[1]['messages'][2]['content'];
        self::assertTrue($refused['is_error']);
        self::assertStringContainsString('attend encore le clic', $waiting['content']);
        self::assertSame('Trop long, trois étapes', $words['text']);
        self::assertSame([], $this->calls);

        // Clicked once the thread has gone on: it runs, and the agent is told.
        self::assertTrue($this->click($id, $cards[1], ['decision' => 'confirm'])['answering']);
        self::assertCount(1, $this->calls);
        $told = $this->streamed()[2]['messages'];
        self::assertStringContainsString('<notification_demobox>', end($told)['content'][0]['text']);
        self::assertStringContainsString('Le créateur a cliqué', end($told)['content'][0]['text']);
        self::assertSame('Le second est lancé.', array_last($this->words($id)));
    }

    /** The thread starts again from the words changed, shorter than it was: what the agent does then is new, not left behind. */
    public function testAMessageChangedWhileCardsWaitIsAnsweredWhole(): void
    {
        [$id] = $this->twoCards([$this->toolUse('t3', 'write_document', ['n' => 3]), $this->text('Écrit.')]);
        $first = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'][0]['id'];

        $changed = $this->request('PATCH', "$this->base/$id/messages/$first", $this->a->creator, ['text' => 'Écris un document']);
        self::assertSame(202, $changed->getStatusCode(), (string) $changed->getBody());
        $this->service(AfterResponse::class)->run();

        self::assertSame([['name' => 'write_document', 'input' => ['n' => 3]]], $this->calls);
        self::assertSame(['Écris un document', 'Je prépare cela.', 'Écrit.'], $this->words($id));
        self::assertSame('complete', $this->ending($id));
    }

    public function testAPlanIsLaunchedByItsButtonOrAnsweredInWriting(): void
    {
        $plan = ['title' => 'Accueil des vendeurs', 'steps' => [['title' => 'Écrire les fiches'], ['title' => 'Monter la formation']]];
        $id = $this->thread();
        $this->answers([$this->toolUse('p1', 'propose_plan', $plan), $this->text('Je commence par les fiches.')]);
        $this->say($id, 'Prépare l\'arrivée des vendeurs');
        self::assertSame('waiting', $this->ending($id));

        self::assertTrue($this->click($id, $this->only($this->events($id), 'confirmation')['tool_call_id'], ['decision' => 'confirm'])['answering']);
        $told = $this->streamed()[1]['messages'][2]['content'][0]['content'];
        self::assertStringContainsString('a accepté ce plan', $told);
        self::assertStringNotContainsString('c\'est fait', $told, 'nothing is done yet');

        $id = $this->thread();
        $this->answers([$this->toolUse('p2', 'propose_plan', $plan), $this->text('Sans la formation, alors.')]);
        $this->say($id, 'Prépare l\'arrivée des vendeurs');
        $this->say($id, 'Seulement les fiches');
        [$closed, $words] = $this->streamed()[3]['messages'][2]['content'];
        self::assertStringContainsString('au lieu d\'utiliser cette carte', $closed['content']);
        self::assertSame('Seulement les fiches', $words['text']);
        self::assertSame('cancelled', $this->only($this->events($id), 'tool-result')['status'], 'the card no longer waits');
    }

    public function testTheAgentTakesBackACardNobodyClicked(): void
    {
        [$id, $cards] = $this->twoCards([$this->toolUse('w1', 'withdraw_card', ['card' => 't1']), $this->text('Il reste le second.')]);
        $this->say($id, 'Seulement le second');

        self::assertSame('t1', json_decode($this->streamed()[1]['messages'][2]['content'][0]['content'], true)['card'], 'it was given its number');
        $late = $this->request('POST', "$this->base/$id/tool-calls/{$cards[0]}", $this->a->creator, ['decision' => 'confirm']);
        self::assertSame(409, $late->getStatusCode());
        self::assertSame([], $this->calls);

        $this->answers([$this->toolUse('w2', 'withdraw_card', ['card' => 't2']), $this->text('Trop tard.')]);
        $this->click($id, $cards[1], ['decision' => 'confirm']);
        self::assertCount(1, $this->calls);
        $refused = array_last(array_last($this->streamed())['messages'])['content'][0];
        self::assertTrue($refused['is_error'], 'what was clicked is no longer its to take back');
    }

    public function testTwoTabsCannotClickTheSameCard(): void
    {
        [$id, $cards] = $this->twoCards([]);
        $lock = 'tool_call:' . str_replace('-', '', $cards[0]);
        $other = DriverManager::getConnection($this->connection()->getParams());
        self::assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]));

        $second = $this->request('POST', "$this->base/$id/tool-calls/{$cards[0]}", $this->a->creator, ['decision' => 'confirm']);

        self::assertSame(409, $second->getStatusCode());
        self::assertSame([], $this->calls);
        $other->close();
    }

    // ------------------------------------------------------------------ the voice

    /** Said or written, it is one thread: what the voice did is known in writing, and its card stays. */
    public function testTheVoiceAndTheWritingAreOneThread(): void
    {
        $id = $this->thread();
        self::assertSame(201, $this->voice($id, 'items', ['role' => 'user', 'text' => 'Retiens la durée de nos réunions.'])->getStatusCode());
        $note = ['command' => 'create', 'path' => '/memories/reunions.md', 'file_text' => 'Trente minutes au plus.'];
        $kept = $this->json($this->voice($id, 'tools', ['call_id' => 'v1', 'name' => 'memory', 'arguments' => json_encode($note)]))['tool_call'];
        $card = $this->json($this->voice($id, 'tools', ['call_id' => 'v2', 'name' => 'start_recording', 'arguments' => '{}']))['tool_call'];
        self::assertSame(['done', 'pending'], [$kept['status'], $card['status']]);

        $this->answers([$this->text('Trente minutes. Votre carte attend toujours.')]);
        $this->say($id, 'Combien de temps, déjà ?');

        $read = json_encode($this->streamed()[0]['messages'], JSON_UNESCAPED_UNICODE);
        foreach (['Retiens la durée de nos réunions.', 'Trente minutes au plus.', 'Combien de temps, déjà ?'] as $known) {
            self::assertStringContainsString($known, $read);
        }
        self::assertSame([], $this->calls, 'neither the voice nor the writing clicks');
        self::assertFalse($this->click($id, $card['tool_call_id'], ['decision' => 'confirm'])['answering'], 'the voice says what came of it');
        self::assertSame(['start_recording'], array_column($this->calls, 'name'));
        self::assertCount(1, $this->streamed());
    }

    /** One alone writes in the thread: refused with a code the page knows, what is said is sent again once the agent is done. */
    public function testWhatIsSaidWaitsWhileTheAgentWorks(): void
    {
        $id = $this->thread();
        $said = fn(): ResponseInterface => $this->voice($id, 'items', ['role' => 'user', 'text' => 'Et la salle ?']);
        $agent = DriverManager::getConnection($this->connection()->getParams());
        self::assertSame(1, (int) $agent->fetchOne('SELECT GET_LOCK(?, 0)', ['conversation:' . str_replace('-', '', $id)]));
        $refused = $said();
        $agent->close();

        self::assertSame([409, 'turn_running'], [$refused->getStatusCode(), $this->json($refused)['code']]);
        self::assertSame(201, $said()->getStatusCode());
        self::assertSame(['Et la salle ?'], $this->words($id), 'once');
    }

    /** A long work asked aloud is a work like another: the agent has the words of the creator, its budget, its restarts. */
    /** What is written while the voice looks something up does not come between what it called and what it got. */
    public function testWhatTheVoiceCallsIsWrittenWithWhatItGot(): void
    {
        $id = $this->thread();
        $this->service(ConversationToolbox::class)->register($this->during('get_job_status', fn(ConversationEntity $thread) => $this->write($thread, 'Écris un document')));
        $this->answers([$this->text('Je m’en occupe.')]);
        self::assertSame(200, $this->voice($id, 'tools', ['call_id' => 'v1', 'name' => 'get_job_status', 'arguments' => '{}'])->getStatusCode());
        self::assertTrue($this->worker());

        self::assertSame(['Écris un document', '', 'Je m’en occupe.'], $this->words($id));
        $sent = $this->streamed()[0]['messages'];
        $called = array_find_key($sent, static fn(array $m): bool => in_array('tool_use', array_column($m['content'], 'type'), true));
        self::assertNotNull($called);
        self::assertSame('v1', $sent[$called + 1]['content'][0]['tool_use_id'] ?? null, 'its result comes right after');
    }

    public function testAWorkAskedAloudIsDoneByTheAgentOfTheThread(): void
    {
        $id = $this->thread();
        self::assertSame(201, $this->voice($id, 'items', ['role' => 'user', 'text' => 'Il me faut un quiz sur les extincteurs.'])->getStatusCode());
        $this->voice($id, 'items', ['role' => 'assistant', 'text' => 'Je confie cela à l\'agent.']);
        $before = array_last($this->events($id))['seq'];
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Le quiz est prêt.')]);

        $handed = $this->handed($id, 'Un quiz de cinq questions sur les extincteurs, pour les nouveaux');

        self::assertSame($before, $handed['after'], 'the page follows the work from there');
        self::assertStringContainsString('pas que c\'est fait', $handed['output']);
        self::assertSame([], $this->calls, 'the voice is answered first');
        $this->service(AfterResponse::class)->run();

        self::assertSame(['write_document'], array_column($this->calls, 'name'));
        self::assertSame('complete', $this->ending($id));
        $shown = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'];
        self::assertSame([$handed['message_id'], 'Je m\'en occupe : « Un quiz de cinq questions sur les extincteurs, pour les nouveaux »', true], [$shown[2]['id'], $shown[2]['text'], $shown[2]['note']]);
        self::assertSame('Le quiz est prêt.', array_last($shown)['text']);
        $read = json_encode($this->streamed()[0]['messages'], JSON_UNESCAPED_UNICODE);
        foreach (['Il me faut un quiz sur les extincteurs.', 'pour les nouveaux »', 'en appel avec l\'assistant vocal'] as $known) {
            self::assertStringContainsString($known, $read);
        }
        // What the voice says is not what the agent said.
        self::assertSame(['user'], array_column($this->streamed()[0]['messages'], 'role'));
        self::assertStringContainsString('L\'assistant vocal a dit au créateur :\n\nJe confie cela à l\'agent.', $read);
        $work = $this->work($id);
        self::assertSame(['message', 'done'], [$work['origin'], $work['status']]);
        self::assertGreaterThan(0, (float) $work['credits_limit'], 'what is asked aloud has a budget too');
    }

    /** « Finalement, dix » : said while the agent works, it is read at its next step. */
    public function testWhatIsAddedAloudReachesTheAgentAtWork(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Dix questions, comme demandé.')]);
        $this->when('tool-call', function (ConversationEntity $thread): void {
            $this->service(ConversationTurns::class)->askAloud($thread, $thread->getOwner(), 'Finalement, dix questions');
        });
        $this->say($id, 'Un quiz de cinq questions');

        self::assertCount(2, $this->streamed(), 'one work, which goes on');
        self::assertStringContainsString('Finalement, dix questions', json_encode($this->streamed()[1]['messages'], JSON_UNESCAPED_UNICODE));
        self::assertCount(1, $this->calls);
        self::assertSame('complete', $this->ending($id));
    }

    /** Asked aloud while its process is dead: the voice may look, and what it cannot do is done by the agent. */
    public function testWhileTheAgentWorksTheVoiceLooksAndLeavesItTheRest(): void
    {
        $id = $this->asked('Un quiz de cinq questions');
        self::assertSame([409, 'turn_running'], [($said = $this->voice($id, 'items', ['role' => 'user', 'text' => 'Et la salle ?']))->getStatusCode(), $this->json($said)['code']]);

        $looked = $this->json($this->voice($id, 'tools', ['call_id' => 'v1', 'name' => 'get_job_status', 'arguments' => '{}']));
        self::assertSame(['output' => '{"ok":true}'], $looked, 'the page has nothing to show for it');
        $note = json_encode(['command' => 'create', 'path' => '/memories/salle.md', 'file_text' => 'Salle B.']);
        foreach (['memory' => $note, 'start_recording' => '{}'] as $name => $arguments) {
            $refused = $this->json($this->voice($id, 'tools', ['call_id' => 'v2', 'name' => $name, 'arguments' => $arguments]));
            self::assertSame(['output'], array_keys($refused));
            self::assertStringContainsString('ask_agent', $refused['output']);
        }
        self::assertSame(['get_job_status'], array_column($this->calls, 'name'));
        self::assertSame(['Un quiz de cinq questions'], $this->words($id), 'nothing lands inside its work');

        $this->answers([$this->text('Voici les cinq questions, et la salle est notée.')]);
        $this->handed($id, 'Note que ce sera en salle B');
        $this->dies();
        self::assertTrue($this->worker(), 'the worker takes both up');
        self::assertCount(1, $this->streamed());
        self::assertStringContainsString('Note que ce sera en salle B', json_encode($this->streamed()[0]['messages'], JSON_UNESCAPED_UNICODE));
    }

    /** « Arrête » said aloud is the button: at once, not at the next step of the agent. */
    public function testTheVoiceStopsTheAgentAtOnce(): void
    {
        $id = $this->asked('Un quiz de cinq questions');
        $stop = fn(): array => json_decode($this->json($this->voice($id, 'tools', ['call_id' => 'v1', 'name' => 'stop_agent', 'arguments' => '{}']))['output'], true);

        self::assertSame(['arrete' => true], $stop());
        $this->service(AfterResponse::class)->run();
        self::assertSame('stopped', $this->ending($id));
        self::assertSame([], $this->streamed(), 'not one more answer');
        self::assertSame(['Un quiz de cinq questions'], $this->words($id));
        self::assertFalse($stop()['arrete'], 'and nothing to stop any more');
    }

    /** What costs or lasts does not start in a request that nothing budgets nor takes up again. */
    public function testTheVoiceDoesNotStartALongWorkItself(): void
    {
        $id = $this->thread();
        foreach (['make_film', 'write_quiz', 'write_document', 'propose_plan', 'delegate'] as $name) {
            $refused = $this->json($this->voice($id, 'tools', ['call_id' => "v_$name", 'name' => $name, 'arguments' => '{}']));
            self::assertStringContainsString('ask_agent', $refused['output']);
        }
        self::assertStringContainsString('request', $this->json($this->voice($id, 'tools', ['call_id' => 'v5', 'name' => 'ask_agent', 'arguments' => '{"request":" "}']))['output']);
        self::assertSame([], $this->words($id));
        self::assertSame([], $this->work($id));
    }

    /** Each request gives the agent a budget: a voice that asks by itself is stopped long before thirty. */
    public function testTheVoiceAsksTheAgentTenTimesInARowAtMost(): void
    {
        $id = $this->thread();
        foreach (range(1, 10) as $n) {
            self::assertArrayHasKey('after', $this->handed($id, "Un quiz numéro $n"));
        }

        $refused = $this->handed($id, 'Un quiz de plus');
        self::assertSame(['output'], array_keys($refused));
        self::assertStringContainsString('arrête-toi', $refused['output']);
        self::assertCount(10, $this->words($id));
    }

    public function testQuestionsAreAnsweredAloudToo(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('q1', 'ask_questions', ['questions' => [['question' => 'Combien de questions ?', 'options' => ['Cinq', 'Dix']]]]), $this->text('Dix, alors.')]);
        $this->say($id, 'Un quiz');
        self::assertSame('waiting', $this->ending($id));

        $this->handed($id, 'Dix questions');
        $this->service(AfterResponse::class)->run();

        self::assertSame('cancelled', $this->only($this->events($id), 'tool-result')['status'], 'the card no longer waits');
        self::assertSame('Dix, alors.', array_last($this->words($id)));
    }

    /** @param array<string,mixed> $body */
    private function voice(string $id, string $door, array $body): ResponseInterface
    {
        return $this->request('POST', "$this->base/$id/voice/$door", $this->a->creator, $body);
    }

    /** @return array{message_id:string,after:int,output:string} */
    private function handed(string $id, string $request): array
    {
        $response = $this->voice($id, 'tools', ['call_id' => 'v_' . bin2hex(random_bytes(4)), 'name' => 'ask_agent', 'arguments' => json_encode(['request' => $request])]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response);
    }

    // ------------------------------------------------------------------ the cost

    public function testWhatIsSpentIsCountedOnTheAnswerAndOnTheWork(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Écrit.')]);
        $this->priced(fn() => $this->say($id, 'Écris un document'));

        $credits = array_column(array_filter($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'], static fn(array $m): bool => $m['role'] === 'assistant'), 'credits');
        self::assertCount(2, $credits);
        self::assertGreaterThan(0, min($credits));
        $work = $this->work($id);
        self::assertEqualsWithDelta(array_sum($credits), (float) $work['credits_spent'], 0.001);
        self::assertSame(2, (int) $work['rounds']);
    }
}
