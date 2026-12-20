<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Who follows what (lot 6, palier 4, PR 3): the report by person and by course with the
 * quizzes, late once a mandatory due date is passed, its export, one attempt more on a
 * blocked quiz, and who_is_late in the thread. For who assigns, in their company only.
 */
final class TrackingTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testTheReportShowsProgressQuizzesAndWhoIsLate(): void
    {
        [$course, $quiz] = $this->course();
        $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $course, 'target' => 'team', 'team' => (string) $this->c->team->getId(), 'mandatory' => true, 'due_on' => date('Y-m-d', strtotime('+3 days'))]);
        $this->failQuiz($course, $quiz);

        $report = $this->json($this->request('GET', "$this->base/tracking", $this->c->admin))['data'];
        $learner = (string) $this->c->learner->getId();
        $person = array_column($report['people'], null, 'id')[$learner];
        self::assertSame([(string) $this->c->learner->getEmail()?->value, [(string) $this->c->team->getId()]], [$person['email'], $person['teams']]);
        $rows = array_values(array_filter($report['rows'], static fn(array $r): bool => $r['user'] === $learner));
        self::assertCount(1, $rows);
        self::assertSame(['course', true, true, false, true, false], [$rows[0]['kind'], $rows[0]['assigned'], $rows[0]['mandatory'], $rows[0]['overdue'], $rows[0]['started'], $rows[0]['completed']]);
        self::assertSame([[0, 1, 1, false, true]], array_map(static fn(array $q): array => [$q['best_percent'], $q['used'], $q['allowed'], $q['passed'], $q['blocked']], $rows[0]['quizzes']));

        // The creator follows too, without the e-mails: those are for who manages the members.
        $seen = $this->json($this->request('GET', "$this->base/tracking", $this->c->creator))['data'];
        self::assertNull(array_column($seen['people'], null, 'id')[$learner]['email']);

        // Passed its due date: late, in the report, in the export and in the thread.
        $this->connection()->executeStatement('UPDATE assignment SET due_on = ?', [date('Y-m-d', strtotime('-1 day'))]);
        $late = array_values(array_filter($this->json($this->request('GET', "$this->base/tracking", $this->c->admin))['data']['rows'], static fn(array $r): bool => $r['user'] === $learner));
        self::assertTrue($late[0]['overdue']);
        $export = $this->request('GET', "$this->base/tracking/export", $this->c->admin);
        self::assertSame(200, $export->getStatusCode());
        $csv = (string) $export->getBody();
        self::assertStringStartsWith("\u{FEFF}Personne;E-mail;", $csv);
        self::assertStringContainsString('Enregistrer;oui;oui;' . date('Y-m-d', strtotime('-1 day')) . ';0/2;;oui;"Le raccourci";"0 %";1/1', $csv);

        $thread = $this->json($this->request('POST', "$this->base/conversations", $this->c->creator, []))['id'];
        self::assertFalse($this->service(ConversationToolbox::class)->needsConfirmation('who_is_late', $this->conversation($thread), []), 'read only');
        [$answer, $failed] = $this->call($thread, 'who_is_late', ['team' => $this->c->team->getName()->value]);
        self::assertFalse($failed, json_encode($answer) ?: '');
        self::assertSame([1, 'Enregistrer'], [$answer['count'], $answer['late'][0]['title']]);
        self::assertSame(0, $this->call($thread, 'who_is_late', ['team' => 'Une autre'])[0]['count']);
    }

    public function testOneAttemptMoreOnABlockedQuiz(): void
    {
        [$course, $quiz] = $this->course();
        $grant = ['user' => (string) $this->c->learner->getId(), 'lesson' => $quiz];
        $nothing = $this->request('POST', "$this->base/tracking/quiz-grants", $this->c->creator, $grant);
        self::assertSame([422, 'nothing_to_grant'], [$nothing->getStatusCode(), $this->json($nothing)['code'] ?? null], 'not blocked yet');
        $this->failQuiz($course, $quiz);
        $quizPath = "$this->base/catalogue/$course/lessons/$quiz/quiz";
        self::assertSame(409, $this->request('POST', "$quizPath/attempts", $this->c->learner)->getStatusCode(), 'blocked');

        self::assertSame(403, $this->request('POST', "$this->base/tracking/quiz-grants", $this->c->learner, $grant)->getStatusCode());
        // Marked lead of their team, the learner still grants no attempt to themself.
        $leadMark = "$this->base/teams/{$this->c->team->getId()}/members/{$this->c->learner->getId()}/lead";
        $this->request('PUT', $leadMark, $this->c->admin, ['lead' => true]);
        $self = $this->request('POST', "$this->base/tracking/quiz-grants", $this->c->learner, $grant);
        self::assertSame([403, 'self_grant'], [$self->getStatusCode(), $this->json($self)['code'] ?? null]);
        $this->request('PUT', $leadMark, $this->c->admin, ['lead' => false]);
        $granted = $this->request('POST', "$this->base/tracking/quiz-grants", $this->c->creator, $grant);
        self::assertSame([201, 1], [$granted->getStatusCode(), $this->json($granted)['data']], (string) $granted->getBody());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_attempt_grant WHERE granted_by_id = ?', [$this->c->creator->getId()->getValue()->getBytes()]));
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'];
        self::assertSame(['quiz_grant', 'Le raccourci', "/app/learn/$course?lesson=$quiz"], [$bell[0]['kind'], $bell[0]['title'], $bell[0]['href']]);
        self::assertSame(200, $this->request('POST', "$quizPath/attempts", $this->c->learner)->getStatusCode(), 'the attempt granted opens');
        self::assertSame(422, $this->request('POST', "$this->base/tracking/quiz-grants", $this->c->creator, $grant)->getStatusCode(), 'not while the attempt granted is being taken');

        $other = $this->company('autre');
        self::assertSame(404, $this->request('POST', "/api/workspaces/{$other->id()}/tracking/quiz-grants", $other->creator, $grant)->getStatusCode());
        self::assertSame([], array_values(array_filter(
            $this->json($this->request('GET', "/api/workspaces/{$other->id()}/tracking", $other->admin))['data']['rows'],
            static fn(array $r): bool => $r['id'] === $course,
        )));
        self::assertSame(403, $this->request('GET', "$this->base/tracking", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('GET', "$this->base/tracking/export", $this->c->learner)->getStatusCode());
    }

    /**
     * A published course: a text, then a quiz of one question true or false, one attempt only.
     *
     * @return array{0: string, 1: string} its id and the quiz lesson
     */
    private function course(): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Enregistrer']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Ctrl + S enregistre.']);
        $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, [
            'type' => 'quiz', 'title' => 'Le raccourci',
            'quiz' => ['attempts_max' => 1, 'questions' => [['type' => 'true_false', 'prompt' => 'Ctrl + S enregistre.', 'answers' => [true]]]],
        ]))['data'];
        $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return [$course['id'], $view['sections'][0]['lessons'][1]['id']];
    }

    /** The learner takes the one attempt, and fails it. */
    private function failQuiz(string $course, string $quiz): void
    {
        $path = "$this->base/catalogue/$course/lessons/$quiz/quiz";
        $open = $this->json($this->request('POST', "$path/attempts", $this->c->learner))['data']['open'];
        $this->request('POST', "$path/attempts/{$open['id']}", $this->c->learner, ['answers' => [$open['questions'][0]['id'] => false]]);
    }

    private function conversation(string $thread): ConversationEntity
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($thread));
        self::assertNotNull($conversation);

        return $conversation;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function call(string $thread, string $tool, array $input, ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->conversation($thread);
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        self::assertNotNull($user);
        $this->scope()->reset();
        $this->scope()->enter($conversation->getWorkspace(), $user);
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }
}
