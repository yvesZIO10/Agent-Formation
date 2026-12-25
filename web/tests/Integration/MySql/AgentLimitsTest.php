<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\AgentLimits;
use Billing\Application\Services\Credits;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Application\Schedules;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Infrastructure\AfterResponse;
use Learning\Domain\Entities\CourseEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What holds the agent: the budget of a work, the emergency stop; and what it leaves in its journal. An answer of the
 * fake provider costs 1.8 credits (HttpTestCase::meter).
 */
final class AgentLimitsTest extends ConversationTestCase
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

    // ------------------------------------------------------------------ the budget of a work

    public function testAtItsBudgetTheAgentConcludesThenItsCreatorLetsItGoOn(): void
    {
        $this->budget(3);
        $id = $this->thread();
        $this->answers([
            $this->toolUse('t1', 'write_document', ['n' => 1]),
            // Crosses the line: what it asked for before it knew is done.
            $this->toolUse('t2', 'write_document', ['n' => 2]),
            // Told that it can do no more, it tries all the same.
            $this->toolUse('t3', 'write_document', ['n' => 3]),
        ]);
        $this->priced(fn() => $this->say($id, 'Écris trois documents'));

        self::assertSame([1, 2], array_column(array_column($this->calls, 'input'), 'n'));
        self::assertCount(3, $this->streamed(), 'one last answer, and no other');
        self::assertStringContainsString('Ce travail a atteint sa limite de crédits. Tu écris maintenant ta dernière réponse', $this->lastRead());
        self::assertSame(['budget', 'budget'], [$this->ending($id), $this->waits($id)]);
        $work = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['work'];
        self::assertSame(['budget', 3.0], [$work['status'], (float) $work['limit']]);
        self::assertGreaterThan(3.0, $work['credits']);

        // « Continuer »: as much again, from there.
        $this->answers([$this->toolUse('t4', 'write_document', ['n' => 3]), $this->text('Voilà les trois.')]);
        $this->priced(fn() => $this->press($id, 'resume'));

        self::assertSame([1, 2, 3], array_column(array_column($this->calls, 'input'), 'n'));
        self::assertSame(['done', 'Voilà les trois.'], [$this->work($id)['status'], array_last($this->words($id))]);
        self::assertEqualsWithDelta($work['credits'] + 3, (float) $this->work($id)['credits_limit'], 0.001);
        $read = json_encode($this->streamed()[3]['messages'], JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('cette action n\'a pas été exécutée', $read);
        self::assertStringContainsString('Le créateur relance ce travail', $read);
    }

    public function testWhatTheCreatorWritesIsASignToo(): void
    {
        $this->budget(1);
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Le premier est prêt, il reste le second.'), $this->text('Entendu, on s\'arrête là.')]);
        $this->priced(fn() => $this->say($id, 'Écris deux documents'));
        self::assertSame('budget', $this->work($id)['status']);

        $this->priced(fn() => $this->say($id, 'Laisse le second'));

        self::assertSame(['Écris deux documents', 'Je prépare cela.', 'Le premier est prêt, il reste le second.', 'Laisse le second', 'Entendu, on s\'arrête là.'], $this->words($id));
        self::assertSame('done', $this->work($id)['status'], 'it answered, and had nothing more to do');
    }

    /** It could not be told in the middle of an answer the provider had paused: it ends it first, then reads. */
    public function testAnAnswerOnPauseIsEndedBeforeTheAgentConcludes(): void
    {
        $this->budget(1);
        $id = $this->thread();
        $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'prix']];
        $this->answers([$this->answer([$search], 'pause_turn'), $this->text('Voici le prix.'), $this->text('Je m\'arrête ici.')]);
        $this->priced(fn() => $this->say($id, 'Quel est le prix ?'));

        self::assertSame(['user', 'assistant'], array_column($this->streamed()[1]['messages'], 'role'), 'nothing after a paused answer');
        self::assertStringContainsString('ta dernière réponse', $this->lastRead());
        self::assertSame(['budget', 'Je m\'arrête ici.'], [$this->work($id)['status'], array_last($this->words($id))]);
    }

    public function testTheHelpersShareTheBudgetOfTheWorkTheyArePartOf(): void
    {
        $this->budget(3);
        $id = $this->thread();
        $this->answers([
            $this->toolUse('d1', 'delegate', self::PARTS),
            // The first helper crosses the line, and gives its report; the second has nothing left to begin with.
            $this->toolUse('h1', 'write_document', []),
            $this->text('A vaut 10, sans le détail.'),
            $this->text('Rien pour B.'),
            // The agent reads them, and is told in its turn.
            $this->text('A vaut 10. Il manque B.'),
        ]);
        $this->priced(fn() => $this->say($id, 'Compare A et B'));

        self::assertCount(5, $this->streamed());
        self::assertStringContainsString('Écris maintenant ton rapport', $this->lastRead(2));
        self::assertStringContainsString('Écris maintenant ton rapport', $this->lastRead(3));
        self::assertStringContainsString('Tu écris maintenant ta dernière réponse', $this->lastRead(4));
        self::assertSame(
            ['done', 'done'],
            $this->connection()->fetchFirstColumn('SELECT w.status FROM conversation_work w JOIN conversation c ON c.id = w.conversation_id WHERE c.delegated_by_id IS NOT NULL'),
        );
        self::assertSame(['budget', 'A vaut 10. Il manque B.'], [$this->work($id)['status'], array_last($this->words($id))]);

        // Past the line, none is called to say that it has nothing left.
        $this->budget(1);
        $this->answers([$this->toolUse('d2', 'delegate', self::PARTS), $this->text('Je m\'arrête là.')]);
        $this->priced(fn() => $this->say($id, 'Et B ?'));
        self::assertCount(7, $this->streamed());
        self::assertSame('budget', $this->work($id)['status']);
    }

    public function testCreditsThatRunOutInTheMiddleLeaveWhatIsReady(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Le document est prêt, le reste attendra.')]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(Credits::class)->consume($thread->getWorkspace(), null, 'chat', 1_000_000));
        $this->say($id, 'Écris un document puis un quiz');

        self::assertStringContainsString('plus de crédits', $this->lastRead());
        self::assertSame(['budget', 'Le document est prêt, le reste attendra.'], [$this->work($id)['status'], array_last($this->words($id))]);
        foreach (['resume' => [], 'voice/tools' => ['call_id' => 'v1', 'name' => 'ask_agent', 'arguments' => '{"request":"Et le quiz"}']] as $door => $body) {
            $refused = $this->request('POST', "$this->base/$id/$door", $this->a->creator, $body);
            self::assertSame([402, 'credits_exhausted'], [$refused->getStatusCode(), $this->json($refused)['code']]);
        }
        self::assertSame(['budget', 'Le document est prêt, le reste attendra.'], [$this->work($id)['status'], array_last($this->words($id))], 'it waits, and nothing is promised');
    }

    public function testAnAgentThatGoesRoundInCirclesIsStoppedThenGoesOn(): void
    {
        $id = $this->asked('Range tout');
        $thread = $this->em()->find(ConversationEntity::class, new Id($id));
        foreach (range(2, 201) as $position) {
            $answer = new ConversationMessageEntity($thread, $position, MessageRole::ASSISTANT, []);
            $answer->finish([['type' => 'text', 'text' => 'Encore un.']], $answer->getStatus(), 'claude-sonnet-5-5', 10, 10, 'end_turn');
            $this->em()->persist($answer);
        }
        $this->em()->persist(new ConversationMessageEntity($thread, 202, MessageRole::SYSTEM, [['type' => 'text', 'text' => 'Continue.']]));
        $this->em()->flush();
        $this->em()->clear();
        $this->answers([$this->text('Je tourne en rond.')]);
        self::assertTrue($this->worker());

        self::assertStringContainsString('200 étapes', $this->lastRead());
        self::assertSame('budget', $this->work($id)['status']);

        $this->answers([$this->toolUse('t1', 'write_document', []), $this->text('Fini.')]);
        $this->press($id, 'resume');
        self::assertSame(['done', 'Fini.'], [$this->work($id)['status'], array_last($this->words($id))]);
    }

    /** The end of a job wakes the agent with what was left to it, and not at all when nothing is. */
    public function testWokenByItselfTheAgentHasNoMoreThanWhatWasLeft(): void
    {
        $this->budget(10);
        $id = $this->thread();
        $this->answers([$this->text('Le film se fait.'), $this->text('Il est prêt.')]);
        $this->priced(fn() => $this->say($id, 'Fais un film'));
        $spent = (float) $this->work($id)['credits_spent'];

        $this->report($id, 'La vidéo est prête.');
        self::assertEqualsWithDelta(10 - $spent, (float) $this->work($id)['credits_limit'], 0.001);
        self::assertTrue($this->worker());

        $this->connection()->executeStatement('UPDATE conversation_work SET credits_spent = 50');
        $this->report($id, 'La seconde vidéo est prête.');
        self::assertFalse($this->worker());
        self::assertSame('La seconde vidéo est prête.', array_last($this->words($id)));

        // A task at the hour its creator chose is a sign of theirs.
        $thread = $this->em()->find(ConversationEntity::class, new Id($id));
        self::assertNotNull($this->service(ConversationWorks::class)->rouse($thread, $thread->getOwner(), 'schedule'));
        self::assertSame(10.0, (float) $this->work($id)['credits_limit']);
    }

    // ------------------------------------------------------------------ the emergency stop

    /** @return iterable<string,array{string}> */
    public static function stops(): iterable
    {
        yield 'by the company' => [AgentLimits::COMPANY];
        yield 'by the platform' => [AgentLimits::PLATFORM];
    }

    /** @dataProvider stops */
    public function testTheEmergencyStopEndsWhatIsAtWorkThenNothingStarts(string $by): void
    {
        $id = $this->thread();
        $this->answers([$this->answer([self::use('t1', 'write_document', ['n' => 1]), self::use('t2', 'write_document', ['n' => 2])], 'tool_use'), $this->text('Fini.')]);
        $this->when('tool-call', fn() => $this->stop($by));
        $this->say($id, 'Écris deux documents');

        self::assertSame([1], array_column(array_column($this->calls, 'input'), 'n'));
        self::assertSame('stopped', $this->ending($id));
        // Who did it, now and once the page is opened again; and the bell, for a creator who is away.
        self::assertSame($by, $this->only($this->events($id), 'finish')['by']);
        self::assertSame($by, $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['work']['by']);
        self::assertNotNull($this->connection()->fetchOne('SELECT notify_at FROM conversation_work'));
        $said = $this->words($id);
        foreach ([['messages', ['text' => 'Alors ?']], ['resume', []], ['voice/session', ['sdp' => 'v=0 offer']], ['voice/tools', ['call_id' => 'v1', 'name' => 'memory']], ['voice/tools', ['call_id' => 'v2', 'name' => 'ask_agent', 'arguments' => '{"request":"Un quiz"}']]] as [$path, $body]) {
            $refused = $this->request('POST', "$this->base/$id/$path", $this->a->creator, $body);
            self::assertSame([423, 'agent_stopped', $by], [$refused->getStatusCode(), $this->json($refused)['code'], $this->json($refused)['by']]);
        }
        self::assertSame($said, $this->words($id), 'what they wrote stays in their composer');
        self::assertCount(1, $this->calls);
        self::assertSame($by, $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/work", $this->a->creator))['agent_stopped']);

        // A job that ends is told, and the agent sleeps.
        $this->report($id, 'La vidéo est prête.');
        self::assertFalse($this->worker());
        self::assertSame('La vidéo est prête.', array_last($this->words($id)));

        $this->stop($by, false);
        $this->press($id, 'resume');
        self::assertSame(['done', 'Fini.'], [$this->work($id)['status'], array_last($this->words($id))]);
    }

    public function testTheHelpersStopWithTheWorkTheyArePartOf(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([self::use('t1', 'delegate', ['tasks' => [['title' => 'Un', 'instructions' => 'Écris le premier document.'], ['title' => 'Deux', 'instructions' => 'Écris le second document.']]])], 'tool_use'),
            $this->answer([self::use('t2', 'write_document', ['n' => 1])], 'tool_use'),
            $this->text('Jamais dit.'),
        ]);
        $this->when('agent-progress', fn() => $this->stop(AgentLimits::COMPANY));
        $this->say($id, 'Écris deux documents en parallèle');
        while ($this->worker()) {
        }

        self::assertSame([], $this->calls);
        self::assertSame('stopped', $this->ending($id));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_work WHERE is_open = 1'));
        self::assertNotContains('Jamais dit.', $this->words($id));
    }

    public function testAWorkThatWaitedForItsTurnDoesNotStart(): void
    {
        $id = $this->asked('Bonjour');
        $this->stop(AgentLimits::COMPANY);
        self::assertTrue($this->worker());

        self::assertSame('stopped', $this->work($id)['status']);
        self::assertSame([], $this->streamed());
    }

    public function testACardIsNeitherAcceptedNorRefusedWhileTheAgentIsStopped(): void
    {
        [$id, $cards] = $this->twoCards([$this->text('C\'est lancé.')]);
        $this->stop(AgentLimits::COMPANY);
        foreach (['confirm', 'cancel'] as $decision) {
            self::assertSame(423, $this->request('POST', "$this->base/$id/tool-calls/{$cards[0]}", $this->a->creator, ['decision' => $decision])->getStatusCode());
        }
        self::assertSame([], $this->calls);

        $this->stop(AgentLimits::COMPANY, false);
        $this->click($id, $cards[0], ['decision' => 'confirm']);
        $this->click($id, $cards[1], ['decision' => 'cancel']);
        self::assertSame([1], array_column(array_column($this->calls, 'input'), 'n'));
        self::assertSame('C\'est lancé.', array_last($this->words($id)));
    }

    public function testATaskWaitsForTheEndOfTheStopAReminderDoesNot(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Entendu.')]);
        $this->say($id, 'Bonjour');
        [$schedules, $thread] = [$this->service(Schedules::class), $this->em()->find(ConversationEntity::class, new Id($id))];
        foreach (['task' => 'Fais le point.', 'reminder' => 'Appelle Koffi.'] as $kind => $text) {
            $schedules->keep($thread, $thread->getOwner(), $schedules->read(['kind' => $kind, 'text' => $text, 'in_minutes' => 5], null, 'UTC'), 'UTC', null);
        }
        $this->connection()->executeStatement('UPDATE conversation_schedule SET next_at = NOW()');
        $this->stop(AgentLimits::PLATFORM);

        $reached = [];
        $sweep = function () use (&$reached): void {
            $this->service(ConversationTurns::class)->sweepSchedules(static function (ConversationEntity $thread, string $text) use (&$reached): void {
                $reached[] = $text;
            });
        };
        $sweep();
        self::assertSame(['Appelle Koffi.'], $reached);
        self::assertSame('Rappel : Appelle Koffi.', array_last($this->words($id)));
        self::assertFalse($this->worker());

        $this->stop(AgentLimits::PLATFORM, false);
        $this->answers([$this->text('Voici le point.')]);
        $sweep();
        self::assertTrue($this->worker());
        self::assertSame('Voici le point.', array_last($this->words($id)));
    }

    public function testWhoManagesTheCompanySetsItsLimits(): void
    {
        $path = "/api/workspaces/{$this->a->id()}/agent-settings";
        self::assertSame(403, $this->request('PUT', $path, $this->a->creator, ['stopped' => true])->getStatusCode());
        foreach ([[], ['budget' => 3], ['budget' => 'beaucoup'], ['stopped' => 'oui']] as $wrong) {
            self::assertSame(422, $this->request('PUT', $path, $this->a->admin, $wrong)->getStatusCode());
        }
        self::assertSame([null, 500, null], array_values(array_intersect_key($this->json($this->request('GET', $path, $this->a->admin))['data'], ['budget' => 1, 'default_budget' => 1, 'stopped_by' => 1])));

        self::assertSame(200, $this->request('PUT', $path, $this->a->admin, ['budget' => 50])->getStatusCode());
        $set = $this->json($this->request('PUT', $path, $this->a->owner, ['stopped' => true]))['data'];
        self::assertSame([50, 'company'], [$set['budget'], $set['stopped_by']], 'one does not change the other');
        self::assertNotNull($set['stopped_at']);
        $lifted = $this->json($this->request('PUT', $path, $this->a->owner, ['stopped' => false, 'budget' => null]))['data'];
        self::assertSame([null, null, null], [$lifted['budget'], $lifted['stopped_by'], $lifted['stopped_at']]);
    }

    public function testThePlatformStopsEveryCompany(): void
    {
        self::assertSame(401, $this->request('POST', '/admin/api/agents/stop', $this->a->owner)->getStatusCode());
        $admin = $this->user('admin@plateforme.test');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();

        $response = $this->request('POST', '/admin/api/agents/stop', $admin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $stopped = $this->json($response)['data'];
        self::assertNotNull($stopped['stopped_at']);
        self::assertSame('platform', $this->service(AgentLimits::class)->stoppedBy(new Id($this->a->id())));

        self::assertSame(204, $this->request('POST', '/admin/api/options', $admin, ['ai' => ['work_budget' => '40']])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/admin/api/options', $admin, ['ai' => ['work_budget' => '3']])->getStatusCode());
        self::assertSame(40.0, $this->service(AgentLimits::class)->budget(new Id($this->a->id())));
        self::assertSame('platform', $this->service(AgentLimits::class)->stoppedBy(null), 'saved beside it, not over it');

        $response = $this->request('POST', '/admin/api/agents/start', $admin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['stopped_at' => null, 'companies' => 0, 'late' => 0], $this->json($response)['data']);
    }

    // ------------------------------------------------------------------ the journal

    public function testTheJournalSaysWhatWasDoneForWhomAndNothingOfWhatWasSaid(): void
    {
        $this->service(ConversationToolbox::class)->register($this->tool('draft_webinar'));
        [$id, $cards] = $this->twoCards([
            $this->answer([
                self::use('t3', 'write_document', ['title' => 'Lettre à ma sœur']),
                self::use('t4', 'get_job_status', []),
                self::use('t5', 'draft_webinar', ['title' => 'Visite du dépôt']),
            ], 'tool_use'),
            $this->text('Voilà.'),
        ]);
        $this->click($id, $cards[0], ['decision' => 'confirm']);
        $this->click($id, $cards[1], ['decision' => 'cancel']);

        $path = "/api/workspaces/{$this->a->id()}/agent-actions";
        $seen = static fn(array $line): array => [$line['tool'], $line['subject'], $line['status'], $line['confirmed']];
        $done = [
            ['draft_webinar', 'Visite du dépôt', 'done', false],
            // A document is its creator's: who manages the company knows that one was written, not which.
            ['write_document', null, 'done', false],
            ['start_recording', null, 'cancelled', true],
            ['start_recording', null, 'done', true],
        ];
        $mine = $this->json($this->request('GET', $path, $this->a->creator));
        self::assertSame($done, array_map($seen, $mine['data']));
        self::assertSame([[true, null, $id]], array_values(array_unique(array_map(static fn(array $l): array => [$l['mine'], $l['by'], $l['conversation_id']], $mine['data']), SORT_REGULAR)));
        $all = $this->json($this->request('GET', $path, $this->a->admin));
        self::assertSame($done, array_map($seen, $all['data']));
        self::assertNotNull($mine['data'][0]['conversation']);
        self::assertSame([null, null], [$all['data'][0]['conversation_id'], $all['data'][0]['conversation']], 'a thread is its creator\'s alone');
        self::assertNotSame('', (string) $all['data'][0]['by']);
        self::assertCount(4, $this->json($this->request('GET', $path, $this->a->owner))['data']);
        self::assertSame(403, $this->request('GET', $path, $this->a->learner)->getStatusCode());
        self::assertSame(['start_recording'], array_column($this->json($this->request('GET', "$path?before={$mine['data'][2]['id']}", $this->a->creator))['data'], 'tool'));

        // What was done stays, whatever becomes of the thread.
        self::assertSame(204, $this->request('DELETE', "$this->base/$id", $this->a->creator)->getStatusCode());
        $this->service(AfterResponse::class)->run();
        self::assertSame($done, array_map($seen, $this->json($this->request('GET', $path, $this->a->creator))['data']));
    }

    /** A course by its title, whatever became of its publication; an action in the application by what it does, not by what the agent says of it. */
    public function testTheJournalNamesWhatWasTouched(): void
    {
        $course = new CourseEntity($this->em()->find(WorkspaceEntity::class, $this->a->workspace->getId()), $this->em()->find(UserEntity::class, $this->a->creator->getId()), 'Sécurité au dépôt', 'fr');
        $this->em()->persist($course);
        $this->em()->flush();
        $toolbox = $this->service(ConversationToolbox::class);
        $toolbox->register($this->tool('publish_course'));
        $toolbox->register($this->tool('call_app_api'));
        $id = $this->thread();
        $this->answers([
            $this->answer([
                self::use('t1', 'call_app_api', ['method' => 'PATCH', 'path' => '/api/workspaces/{workspace}/courses/' . $course->getId(), 'summary' => 'Je range']),
                self::use('t2', 'publish_course', ['course' => (string) $course->getId()]),
            ], 'tool_use'),
            $this->text('Entendu.'),
        ]);
        $this->say($id, 'Renomme puis publie');
        $this->click($id, $this->only($this->events($id), 'confirmation')['tool_call_id'], ['decision' => 'cancel']);

        $lines = $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/agent-actions", $this->a->creator))['data'];
        self::assertSame(
            [['publish_course', 'Sécurité au dépôt', 'cancelled'], ['call_app_api', 'Modification · Formation · Sécurité au dépôt', 'done']],
            array_map(static fn(array $line): array => [$line['tool'], $line['subject'], $line['status']], $lines),
        );
    }

    // ------------------------------------------------------------------ helpers

    private function stop(string $by, bool $on = true): void
    {
        if ($by === AgentLimits::COMPANY) {
            $this->connection()->executeStatement('UPDATE workspace SET agent_stopped_at = ? WHERE id = UUID_TO_BIN(?)', [$on ? '2026-12-24 10:00:00' : null, $this->a->id()]);
        } else {
            $this->connection()->executeStatement('DELETE FROM `option` WHERE `key` = ?', ['ai']);
            $this->connection()->executeStatement('INSERT INTO `option` (id, `key`, value, created_at) VALUES (UUID_TO_BIN(UUID()), ?, ?, NOW())', ['ai', $on ? '{"stopped_at":"2026-12-24T10:00:00+00:00"}' : '{"stopped_at":null}']);
        }
    }

    /** « En cours » of the creator: what waits for a sign of theirs. */
    private function waits(string $id): ?string
    {
        $lines = $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/work", $this->a->creator))['data'];

        return array_column($lines, 'held', 'id')[$id] ?? null;
    }

    /** What one work may take in this company, whatever its screens allow. */
    private function budget(int $credits): void
    {
        $this->connection()->executeStatement('UPDATE workspace SET agent_budget = ? WHERE id = UUID_TO_BIN(?)', [$credits, $this->a->id()]);
    }

    private function report(string $id, string $text): void
    {
        $this->service(ConversationTurns::class)->report($this->em()->find(ConversationEntity::class, new Id($id)), $text);
        $this->em()->clear();
    }

    /** The end of what the model read for an answer, the last one unless said. */
    private function lastRead(?int $answer = null): string
    {
        $asked = $answer === null ? array_last($this->streamed()) : $this->streamed()[$answer];

        return implode("\n", array_map(static fn(array $m): string => json_encode($m['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), array_slice($asked['messages'], -2)));
    }
}
