<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * The moderation (lot 6, palier 5, PR 4): anyone who reads a message reports it, once, with a reason; the training
 * team is told and finds it to moderate; hidden with a reason, it disappears for all but its author; restored,
 * it comes back; kept, the reports close; every gesture leaves its trace; a learner moderates nothing; the other
 * company reaches nothing.
 */
final class ModerationTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testReportedHiddenForAllButItsAuthorRestored(): void
    {
        [$course, $lesson] = $this->course();
        $questions = "$this->base/catalogue/$course/questions";
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $question = $this->json($this->request('POST', $questions, $this->c->learner, ['title' => 'Achetez mes chaussures', 'lesson' => $lesson]))['data'];
        $reports = "$this->base/catalogue/$course/reports";

        // Reported, with a reason; once a person.
        foreach (['no reason' => ['kind' => 'question', 'item' => $question['id']], 'a bad kind' => ['kind' => 'note', 'item' => $question['id'], 'reason' => 'spam'], 'another item' => ['kind' => 'question', 'item' => $lesson, 'reason' => 'spam']] as $case => $body) {
            $answer = $this->request('POST', $reports, $this->c->owner, $body);
            self::assertSame([422, 'invalid_report'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $done = $this->request('POST', $reports, $this->c->owner, ['kind' => 'question', 'item' => $question['id'], 'reason' => 'spam', 'note' => 'De la publicité.']);
        self::assertSame(204, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame(204, $this->request('POST', $reports, $this->c->owner, ['kind' => 'question', 'item' => $question['id'], 'reason' => 'other'])->getStatusCode(), 'twice: once is kept');
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->creator))['data'][0];
        self::assertSame(['report', '/app/moderation'], [$bell['kind'], $bell['href']]);

        // A learner moderates nothing.
        self::assertSame(403, $this->request('GET', "$this->base/moderation", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', "$this->base/moderation/question/{$question['id']}/hide", $this->c->learner, ['reason' => 'Moi'])->getStatusCode());

        // The queue: the message and its report.
        $queue = $this->json($this->request('GET', "$this->base/moderation", $this->c->creator))['data'];
        self::assertSame([[$question['id'], 'Achetez mes chaussures', [['spam', 'De la publicité.']]]], array_map(static fn(array $i): array => [$i['id'], $i['title'], array_map(static fn(array $r): array => [$r['reason'], $r['note']], $i['reports'])], $queue['reported']));

        // Hidden, with a reason: gone for all but its author, who sees it hidden.
        self::assertSame(422, $this->request('POST', "$this->base/moderation/question/{$question['id']}/hide", $this->c->creator, [])->getStatusCode(), 'a reason is asked');
        $queue = $this->json($this->request('POST', "$this->base/moderation/question/{$question['id']}/hide", $this->c->creator, ['reason' => 'Publicité']))['data'];
        self::assertSame([], $queue['reported']);
        $creator = trim($this->c->creator->getFirstName()->value . ' ' . $this->c->creator->getLastName()->value);
        self::assertSame([['hide', $creator, 'Publicité']], array_map(static fn(array $h): array => [$h['action'], $h['by'], $h['reason']], $queue['hidden'][0]['history']));
        self::assertSame([], $this->json($this->request('GET', $questions, $this->c->owner))['data']);
        self::assertSame(404, $this->request('GET', "$questions/{$question['id']}", $this->c->owner)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "$this->base/questions", $this->c->creator))['data'], 'no longer to answer');
        self::assertSame([[$question['id'], true]], array_map(static fn(array $q): array => [$q['id'], $q['hidden']], $this->json($this->request('GET', $questions, $this->c->learner))['data']));
        self::assertSame(422, $this->request('POST', "$questions/{$question['id']}/answers", $this->c->learner, ['body' => 'Encore'])->getStatusCode(), 'no answer under a hidden question');

        // Restored: back for all; the trace keeps both.
        $queue = $this->json($this->request('POST', "$this->base/moderation/question/{$question['id']}/restore", $this->c->admin, []))['data'];
        self::assertSame([], $queue['hidden']);
        self::assertSame([$question['id']], array_column($this->json($this->request('GET', $questions, $this->c->owner))['data'], 'id'));
        $trace = $this->connection()->fetchFirstColumn('SELECT action FROM moderation_log ORDER BY created_at, id');
        self::assertSame(['hide', 'restore'], $trace);
    }

    public function testAnAnswerKeptHiddenAReviewHiddenAndKept(): void
    {
        [$course, $lesson] = $this->course();
        $questions = "$this->base/catalogue/$course/questions";
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $question = $this->json($this->request('POST', $questions, $this->c->learner, ['title' => 'Où ?', 'lesson' => $lesson]))['data'];
        $answer = $this->json($this->request('POST', "$questions/{$question['id']}/answers", $this->c->admin, ['body' => 'Ici.']))['data']['answers'][0]['id'];
        $this->request('PUT', "$questions/{$question['id']}/accepted", $this->c->learner, ['answer' => $answer]);

        // An answer kept, hidden: the question waits again; its author sees it hidden.
        $this->request('POST', "$this->base/moderation/answer/$answer/hide", $this->c->creator, ['reason' => 'Faux']);
        $thread = $this->json($this->request('GET', "$questions/{$question['id']}", $this->c->learner))['data'];
        self::assertSame([false, []], [$thread['solved'], $thread['answers']]);
        self::assertTrue($this->json($this->request('GET', "$questions/{$question['id']}", $this->c->admin))['data']['answers'][0]['hidden']);

        // A review hidden counts no more; its author still sees it, hidden.
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
        $review = $this->json($this->request('PUT', "$this->base/catalogue/$course/reviews", $this->c->learner, ['rating' => 1, 'body' => 'Nul']))['data']['mine']['id'];
        $this->request('POST', "$this->base/catalogue/$course/reports", $this->c->admin, ['kind' => 'review', 'item' => $review, 'reason' => 'offensive']);
        $this->request('POST', "$this->base/moderation/review/$review/hide", $this->c->creator, ['reason' => 'Insultant']);
        $theirs = $this->json($this->request('GET', "$this->base/catalogue/$course/reviews", $this->c->owner))['data'];
        self::assertSame([0, []], [$theirs['count'], $theirs['reviews']]);
        $mine = $this->json($this->request('GET', "$this->base/catalogue/$course/reviews", $this->c->learner))['data'];
        self::assertSame([0, true], [$mine['count'], $mine['mine']['hidden']]);

        // Restored, then reported again and kept: the report closes, the review stays.
        $this->request('POST', "$this->base/moderation/review/$review/restore", $this->c->creator, []);
        $this->request('POST', "$this->base/catalogue/$course/reports", $this->c->owner, ['kind' => 'review', 'item' => $review, 'reason' => 'wrong']);
        self::assertCount(1, $this->json($this->request('GET', "$this->base/moderation", $this->c->creator))['data']['reported']);
        $queue = $this->json($this->request('POST', "$this->base/moderation/review/$review/keep", $this->c->creator, []))['data'];
        self::assertSame([[], ['answer']], [$queue['reported'], array_column($queue['hidden'], 'kind')], 'the review is kept; the answer stays hidden');
        self::assertSame(1, $this->json($this->request('GET', "$this->base/catalogue/$course/reviews", $this->c->owner))['data']['count']);
    }

    public function testTheOtherCompany(): void
    {
        [$course, $lesson] = $this->course();
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $question = $this->json($this->request('POST', "$this->base/catalogue/$course/questions", $this->c->learner, ['title' => 'La nôtre', 'lesson' => $lesson]))['data'];

        $other = $this->company('autre');
        $theirs = "/api/workspaces/{$other->id()}";
        self::assertSame(404, $this->request('POST', "$theirs/catalogue/$course/reports", $other->learner, ['kind' => 'question', 'item' => $question['id'], 'reason' => 'spam'])->getStatusCode());
        self::assertSame(404, $this->request('POST', "$this->base/catalogue/$course/reports", $other->learner, ['kind' => 'question', 'item' => $question['id'], 'reason' => 'spam'])->getStatusCode());
        self::assertSame(422, $this->request('POST', "$theirs/moderation/question/{$question['id']}/hide", $other->creator, ['reason' => 'Intrus'])->getStatusCode());
        self::assertSame(['reported' => [], 'hidden' => []], $this->json($this->request('GET', "$theirs/moderation", $other->creator))['data']);
        self::assertFalse($this->json($this->request('GET', "$this->base/catalogue/$course/questions", $this->c->owner))['data'][0]['hidden']);
    }

    /** @return array{0: string, 1: string} a published course of one text lesson, and that lesson */
    private function course(): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Insérer un tableau']))['data'];
        $made = $this->json($this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data'];
        $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return [$course['id'], $made['sections'][0]['lessons'][0]['id']];
    }
}
