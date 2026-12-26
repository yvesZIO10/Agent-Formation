<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\Credits;
use Conversation\Application\AgentAlerts;
use Conversation\Application\ConversationNotes;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Conversation\Application\Schedules;
use Conversation\Application\Tools\MakeFilmTool;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use User\Domain\Entities\UserEntity;

/**
 * What goes on while the creator is away: a job that ends wakes the agent, a reminder is told at its hour, a task is done
 * at its own, and what came of it reaches the creator by their bell, and by e-mail when they had left for long.
 */
final class AgentAwayTest extends ConversationTestCase
{
    use PlaysTheAgent;

    private const WEEKLY = ['action' => 'create', 'kind' => 'task', 'text' => 'Dis qui est en retard sur « Sécurité ».', 'time' => '09:00', 'every' => 'week', 'days' => [1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(ConversationToolbox::class)->register($this->tool('write_document'));
        $this->mails()->failing = false;
        $this->mails()->sent = [];
    }

    // ------------------------------------------------------------------ a job ends

    public function testAJobThatEndsWakesTheAgentWhoReports(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Le film se fait.'), $this->text('Il dure deux minutes, comme demandé.')]);
        $this->say($id, 'Fais un film de deux minutes');

        $this->jobEnds($id, 'La vidéo est prête.');
        self::assertTrue($this->worker());

        self::assertSame(['Fais un film de deux minutes', 'Le film se fait.', 'La vidéo est prête.', 'Il dure deux minutes, comme demandé.'], $this->words($id));
        $read = json_encode($this->streamed()[1]['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('La vidéo est prête.', $read);
        self::assertStringContainsString('te réveille', $read);
        self::assertSame(['done', 'job'], [$this->work($id)['status'], $this->work($id)['origin']]);
        self::assertFalse($this->worker(), 'once');
    }

    public function testWithNothingToAddTheAgentSaysNothing(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Le film se fait.'), $this->answer([], 'end_turn')]);
        $this->say($id, 'Fais un film');
        $this->jobEnds($id, 'La vidéo est prête.');
        self::assertTrue($this->worker());

        self::assertSame(['Fais un film', 'Le film se fait.', 'La vidéo est prête.'], $this->words($id));
        self::assertSame('done', $this->work($id)['status']);
    }

    /** @dataProvider holds */
    public function testAStopOrAPauseOfTheCreatorHolds(string $asked, string $status): void
    {
        $id = $this->thread();
        $this->answers([$this->answer([self::use('t1', 'write_document', ['n' => 1]), self::use('t2', 'write_document', ['n' => 2])], 'tool_use'), $this->text('Je reprends.')]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, $asked));
        $this->say($id, 'Écris deux documents');

        $this->jobEnds($id, 'La vidéo est prête.');

        self::assertFalse($this->worker());
        self::assertSame($status, $this->work($id)['status']);
        self::assertCount(1, $this->streamed());

        $this->press($id, 'resume');
        self::assertStringContainsString('La vidéo est prête.', json_encode($this->streamed()[1]['messages'], JSON_UNESCAPED_UNICODE), 'read when the creator goes on');
    }

    /** @return list<array{string,string}> */
    public static function holds(): array
    {
        return [['stop', 'stopped'], ['pause', 'paused']];
    }

    public function testWithoutCreditsTheNoteIsWrittenAndItsCreatorTold(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Le film se fait.')]);
        $this->say($id, 'Fais un film');
        $this->service(Credits::class)->consume($this->conversation($id)->getWorkspace(), null, 'chat', 1_000_000);

        $this->jobEnds($id, 'La vidéo est prête.');

        self::assertFalse($this->worker(), 'nothing starts that could not be paid');
        self::assertSame('La vidéo est prête.', array_last($this->words($id)));
        $this->minutesLater(2);
        self::assertSame(['agent_done', 'La vidéo est prête.'], [$this->bell()[0]['kind'], $this->bell()[0]['body']]);
    }

    public function testAfterAFewReportsInARowItWaitsForItsCreator(): void
    {
        $id = $this->thread();
        $this->answers(array_fill(0, 9, $this->text('Je relance.')));
        $this->say($id, 'Fais un film');
        for ($woken = 0, $i = 0; $i < 8; $i++) {
            $this->jobEnds($id, "Essai $i échoué.");
            $woken += $this->worker() ? 1 : 0;
        }
        self::assertSame(6, $woken);

        $this->say($id, 'Continue');
        $this->jobEnds($id, 'Encore échoué.');
        self::assertTrue($this->worker(), 'a word of the creator, and it goes on');
    }

    public function testWhichEndsOfAJobWakeIt(): void
    {
        $id = $this->thread();
        $this->answers([]);
        $thread = $this->conversation($id);
        $this->service(MakeFilmTool::class)->call($thread, $thread->getOwner(), ['title' => 'Badge', 'brief' => 'Présenter le badge.', 'style' => 'instruction-manual']);
        $request = $thread->getTrainingRequest() ?? self::fail('the film has its request');
        $notes = $this->service(ConversationNotes::class);
        $wakes = function (callable $end) use ($id): bool {
            $this->connection()->executeStatement('DELETE FROM conversation_work');
            $end();

            return ($this->work($id)['origin'] ?? null) === 'job';
        };

        self::assertTrue($wakes(fn() => $notes->filmPlanned($request)));
        self::assertTrue($wakes(fn() => $notes->filmFailed($request, 'panne')));
        self::assertTrue($wakes(fn() => $notes->videoReady($request)));
        self::assertFalse($wakes(fn() => $notes->videoReady($request, voiceComing: true)), 'the one with its voice will');
        self::assertTrue($wakes(fn() => $notes->montageReady($request)));
    }

    // ------------------------------------------------------------------ later

    public function testAReminderIsToldAtItsHourWithoutTheAgent(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'schedule', ['action' => 'create', 'kind' => 'reminder', 'text' => 'Appeler **Awa**.', 'in_minutes' => 10]), $this->text('C\'est noté.')]);
        $this->say($id, 'Rappelle-moi d\'appeler Awa dans dix minutes');
        self::assertSame([], $this->cards($id), 'it costs nothing and can be undone: no click');
        self::assertSame([['reminder', 'Appeler **Awa**.', false]], array_map(static fn(array $s): array => [$s['kind'], $s['text'], $s['repeats']], $this->planned()));
        $this->read($id);

        $this->sweepSchedules();
        self::assertCount(1, $this->planned(), 'not before');
        $this->itsHour();
        $this->sweepSchedules();
        $this->sweepSchedules();

        self::assertSame('Rappel : Appeler **Awa**.', array_last($this->words($id)));
        self::assertSame([], $this->planned());
        self::assertFalse($this->worker());
        self::assertCount(2, $this->streamed(), 'no answer is paid for it');
        $work = fn(string $of, $user = null): ?int => $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/work?thread=$of", $user ?? $this->a->creator))['last_event'];
        self::assertSame($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['last_event'], $work($id), 'a page at rest on the thread learns that it moved');
        self::assertNull($work($id, $this->a->owner), 'not for anyone else');
        self::assertNull($work('nothing'));
        self::assertSame([['agent_reminder', 'Rappel : Appeler Awa.', null, "/app/chat/$id"]], array_map(static fn(array $n): array => [$n['kind'], $n['title'], $n['body'], $n['href']], $this->bell()));
        self::assertCount(1, $this->mails()->sent);
        $mail = $this->mails()->sent[0]->getOriginalMessage();
        self::assertSame(['Rappel : Appeler Awa.', 'creator@alpha.test'], [$mail->getSubject(), $mail->getTo()[0]->getAddress()]);
        self::assertStringContainsString("/app/chat/$id", $mail->getHtmlBody());
    }

    public function testATaskThatComesBackWaitsForAClickThenIsDoneByTheAgent(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'schedule', self::WEEKLY)]);
        $this->say($id, 'Chaque lundi à 9 h, dis-moi qui est en retard');
        $card = $this->only($this->events($id), 'confirmation');
        self::assertSame(['chaque lundi à 09:00', true], [$card['input']['when'], $card['input']['repeats']], 'when, in the words of the server');
        self::assertSame([], $this->planned(), 'nothing before the click');

        $this->answers([$this->text('C\'est programmé.'), $this->text('Awa et Koffi sont en retard.')]);
        $this->click($id, $card['tool_call_id'], ['decision' => 'confirm']);
        self::assertSame('chaque lundi à 09:00', $this->planned()[0]['when']);

        // Three weeks went by with nothing running: it is done once.
        $this->itsHour(21 * 24 * 60);
        $this->sweepSchedules();
        $this->sweepSchedules();
        self::assertTrue($this->worker());

        self::assertSame(
            ['Tâche programmée (chaque lundi à 09:00) : Dis qui est en retard sur « Sécurité ».', 'Awa et Koffi sont en retard.'],
            array_slice($this->words($id), -2),
        );
        self::assertSame(['done', 'schedule'], [$this->work($id)['status'], $this->work($id)['origin']]);
        self::assertMatchesRegularExpression('/fais-la maintenant.+La tâche :\\\\nDis qui est en retard sur « Sécurité »/u', json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_UNICODE));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_schedule WHERE next_at > NOW()'), 'the next one is ahead');
        self::assertFalse($this->worker());

        // Nobody was there: the bell, and an e-mail.
        $this->minutesLater(2);
        self::assertSame(['agent_done', 'Awa et Koffi sont en retard.'], [$this->bell()[0]['kind'], $this->bell()[0]['body']]);
        self::assertCount(1, $this->mails()->sent);
    }

    public function testATaskRefusedIsNotKeptAndOneThatComesOnceNeedsNoClick(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', 'schedule', self::WEEKLY)]);
        $this->say($id, 'Chaque lundi à 9 h, dis-moi qui est en retard');
        $this->answers([$this->text('Entendu.'), $this->toolUse('t2', 'schedule', ['action' => 'create', 'kind' => 'task', 'text' => 'Fais le point.', 'in_minutes' => 5]), $this->text('Ce sera fait.')]);
        $this->click($id, $this->cards($id)[0], ['decision' => 'cancel', 'reason' => 'Une seule fois']);
        self::assertSame([], $this->planned());

        $this->say($id, 'Une seule fois, dans cinq minutes');
        self::assertCount(1, $this->cards($id));
        self::assertSame([['task', false]], array_map(static fn(array $s): array => [$s['kind'], $s['repeats']], $this->planned()));
    }

    /** Woken by the hour, the agent that gives itself another task gives itself another budget too: its creator says so. */
    public function testATaskItGivesItselfWithNobodyThereWaitsForAClick(): void
    {
        $id = $this->thread();
        $this->plan($id, ['kind' => 'task', 'text' => 'Fais le point.', 'in_minutes' => 5]);
        $this->answers([$this->toolUse('t1', 'schedule', ['action' => 'create', 'kind' => 'task', 'text' => 'Refais le point.', 'in_minutes' => 5]), $this->text('Entendu.')]);
        $this->itsHour();
        $this->sweepSchedules();
        self::assertTrue($this->worker());

        self::assertCount(1, $this->cards($id));
        self::assertSame([], $this->planned());
        $this->click($id, $this->cards($id)[0], ['decision' => 'confirm']);
        self::assertSame(['Refais le point.'], array_column($this->planned(), 'text'));
    }

    public function testATaskOfAThreadOnPauseIsDoneWhenItGoesOn(): void
    {
        $id = $this->thread();
        $this->answers([$this->answer([self::use('t1', 'write_document', ['n' => 1]), self::use('t2', 'write_document', ['n' => 2])], 'tool_use'), $this->text('Les documents et le point sont faits.')]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, 'pause'));
        $this->say($id, 'Écris deux documents');
        $this->plan($id, ['kind' => 'task', 'text' => 'Fais le point.', 'in_minutes' => 5]);

        $this->itsHour();
        $this->sweepSchedules();
        self::assertStringEndsWith('Le travail de ce fil est en pause : elle sera faite quand vous le reprendrez.', array_last($this->words($id)));
        self::assertFalse($this->worker());

        $this->press($id, 'resume');
        self::assertStringContainsString('Fais le point.', json_encode($this->streamed()[1]['messages'], JSON_UNESCAPED_UNICODE));
    }

    /** A job must not start again what the creator stopped; the hour they chose for a task is another request of theirs. */
    public function testATaskIsDoneInAThreadThatWasStopped(): void
    {
        $id = $this->thread();
        $this->answers([$this->answer([self::use('t1', 'write_document', ['n' => 1])], 'tool_use'), $this->text('Voici le point.')]);
        $this->when('tool-call', fn(ConversationEntity $thread) => $this->service(ConversationWorks::class)->ask($thread, 'stop'));
        $this->say($id, 'Écris un document');
        self::assertSame('stopped', $this->work($id)['status']);
        $this->plan($id, ['kind' => 'task', 'text' => 'Fais le point.', 'in_minutes' => 5]);

        $this->itsHour();
        $this->sweepSchedules();
        self::assertTrue($this->worker());
        self::assertSame('Voici le point.', array_last($this->words($id)));
    }

    public function testWhatIsPlannedIsKnownOfTheAgentAndOfItsCreatorAlone(): void
    {
        $id = $this->thread();
        $plan = $this->plan($id, self::WEEKLY);
        $this->answers([$this->toolUse('t1', 'schedule', ['action' => 'update', 'id' => $plan, 'time' => '10:30', 'days' => [1, 3]])]);
        $this->say($id, 'Plutôt lundi et mercredi à 10 h 30');
        self::assertStringContainsString("chaque lundi à 09:00", json_encode($this->streamed()[0]['messages'], JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString($plan, json_encode($this->streamed()[0]['messages'], JSON_UNESCAPED_UNICODE));

        $this->answers([$this->text('C\'est changé.')]);
        $this->click($id, $this->cards($id)[0], ['decision' => 'confirm']);
        self::assertSame([[$plan, 'chaque lundi et mercredi à 10:30', 'Dis qui est en retard sur « Sécurité ».']], array_map(static fn(array $s): array => [$s['id'], $s['when'], $s['text']], $this->planned()));

        $workspace = "/api/workspaces/{$this->a->id()}";
        self::assertSame([], $this->json($this->request('GET', "$workspace/work", $this->a->admin))['schedules']);
        self::assertSame(404, $this->request('DELETE', "$workspace/schedules/$plan", $this->a->admin)->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "$workspace/schedules/$plan", $this->a->creator)->getStatusCode());
        self::assertSame([], $this->planned());
        self::assertSame(404, $this->request('DELETE', "$workspace/schedules/$plan", $this->a->creator)->getStatusCode());
    }

    public function testSomeoneWhoLeftIsNoLongerReminded(): void
    {
        $id = $this->thread();
        $this->plan($id, ['kind' => 'reminder', 'text' => 'Relancer.', 'time' => '09:00', 'every' => 'day']);
        $this->connection()->executeStatement("DELETE FROM workspace_membership WHERE role = 'creator'");
        $this->itsHour();
        $this->sweepSchedules();

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_schedule'));
        self::assertSame([], $this->mails()->sent);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM conversation_message'));
    }

    public function testThereIsACeiling(): void
    {
        $id = $this->thread();
        for ($i = 0; $i < Schedules::MOST; $i++) {
            $this->plan($id, ['kind' => 'reminder', 'text' => "Numéro $i", 'in_minutes' => 30]);
        }
        $this->expectExceptionMessageMatches('/déjà 20 rappels/');
        $this->plan($id, ['kind' => 'reminder', 'text' => 'Un de trop', 'in_minutes' => 30]);
    }

    // ------------------------------------------------------------------ the creator is told

    public function testTheCreatorIsToldOfWhatTheyDidNotSee(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Voici **trois** pistes.'), $this->text('Et une quatrième.')]);
        $this->say($id, 'Donne-moi des pistes');
        self::assertTrue($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['work']['unseen']);

        $this->service(AgentAlerts::class)->sweep();
        self::assertSame([], $this->bell(), 'the page has a minute to say they saw it');
        $this->minutesLater(2);
        $this->minutesLater(2);

        self::assertSame([['agent_done', 'Voici trois pistes.', "/app/chat/$id"]], array_map(static fn(array $n): array => [$n['kind'], $n['body'], $n['href']], $this->bell()));
        self::assertSame([], $this->mails()->sent, 'an answer of a few seconds is not worth an e-mail');

        $this->say($id, 'Une autre ?');
        $this->read($id);
        $this->minutesLater(2);
        self::assertCount(1, $this->bell(), 'they had it under their eyes');
    }

    public function testALongWorkIsAlsoToldByEmailUnlessTheyRefusedIt(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Le dossier est prêt.'), $this->text('Le second aussi.')]);
        $this->say($id, 'Prépare le dossier');
        $this->minutesLater(10);
        self::assertCount(1, $this->mails()->sent);
        self::assertStringContainsString('Le dossier est prêt.', $this->mails()->sent[0]->getOriginalMessage()->getHtmlBody());

        self::assertSame(200, $this->request('PUT', '/api/account', $this->a->creator, ['preferences' => ['agent_emails' => false]])->getStatusCode());
        $this->say($id, 'Et le second');
        $this->minutesLater(10);
        self::assertCount(1, $this->mails()->sent);
        self::assertCount(2, $this->bell(), 'the bell stays');
    }

    public function testACardThatWaitsIsToldAsSuchAndAStopIsNot(): void
    {
        [$id] = $this->twoCards([]);
        $this->minutesLater(2);
        self::assertSame('agent_waiting', $this->bell()[0]['kind']);
        self::assertStringEndsWith(': l\'agent attend votre accord', $this->bell()[0]['title']);

        $this->press($id, 'stop');
        $this->minutesLater(2);
        self::assertCount(1, $this->bell(), 'they stopped it themselves');
    }

    public function testAFailureIsToldWithItsReason(): void
    {
        $id = $this->thread();
        $this->answers([['broken' => ['status' => 400, 'error' => ['type' => 'invalid_request_error', 'message' => 'no']]] + $this->text('')]);
        $this->say($id, 'Bonjour');
        self::assertSame('failed', $this->work($id)['status']);
        $this->minutesLater(2);
        self::assertSame('agent_stopped', $this->bell()[0]['kind']);
        self::assertSame($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['work']['problem'], $this->bell()[0]['body']);
    }

    // ------------------------------------------------------------------ helpers

    private function turns(): ConversationTurns
    {
        return $this->service(ConversationTurns::class);
    }

    private function mails(): RecordingTransport
    {
        return $this->service(TransportInterface::class);
    }

    private function conversation(string $id): ConversationEntity
    {
        return $this->em()->find(ConversationEntity::class, new Id($id));
    }

    private function jobEnds(string $id, string $text): void
    {
        $this->turns()->report($this->conversation($id), $text);
        $this->em()->clear();
    }

    /** @param array<string,mixed> $asked */
    private function plan(string $id, array $asked): string
    {
        [$schedules, $thread] = [$this->service(Schedules::class), $this->conversation($id)];
        $kept = $schedules->keep($thread, $this->em()->find(UserEntity::class, $this->a->creator->getId()), $schedules->read($asked, null, 'UTC'), 'UTC', null);
        $this->em()->clear();

        return (string) $kept->getId();
    }

    /** @return list<array<string,mixed>> What « En cours » shows of what is planned. */
    private function planned(): array
    {
        return $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/work", $this->a->creator))['schedules'];
    }

    /** What is planned was due that many minutes ago. */
    private function itsHour(int $minutes = 0): void
    {
        $this->connection()->executeStatement('UPDATE conversation_schedule SET next_at = NOW() - INTERVAL ? MINUTE', [$minutes]);
        $this->em()->clear();
    }

    /** The clock of the works is put forward, and the worker tells what is to be told. */
    private function minutesLater(int $minutes): void
    {
        $this->connection()->executeStatement(
            'UPDATE conversation_work SET notify_at = NOW(), created_at = created_at - INTERVAL ? MINUTE WHERE notify_at IS NOT NULL',
            [$minutes],
        );
        $this->service(AgentAlerts::class)->sweep();
    }

    private function sweepSchedules(): void
    {
        $this->turns()->sweepSchedules($this->service(AgentAlerts::class)->remind(...));
    }

    private function read(string $id): void
    {
        self::assertSame(204, $this->request('POST', "$this->base/$id/seen", $this->a->creator)->getStatusCode());
    }

    /** @return list<array<string,mixed>> The latest first. */
    private function bell(): array
    {
        return array_values(array_filter(
            $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/notifications", $this->a->creator))['data'],
            static fn(array $n): bool => str_starts_with($n['kind'], 'agent_'),
        ));
    }

    /** @return list<string> */
    private function cards(string $id): array
    {
        return array_values(array_map(static fn(array $e): string => $e['data']['tool_call_id'], array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'confirmation')));
    }
}
