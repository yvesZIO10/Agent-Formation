<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * The reviews of a course (lot 6, palier 5, PR 2): given once a lesson is finished, one a person, rewritten or
 * removed; signed with the first name and the initial; the average in the catalogue; who builds the courses
 * answers and its author is told; the other company sees and reaches none.
 */
final class ReviewsTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testAReviewOnceALessonIsFinishedTheAverageAndTheReply(): void
    {
        [$course, $lesson] = $this->course('Insérer un tableau');
        $reviews = "$this->base/catalogue/$course/reviews";

        // Enrolled but nothing finished: refused.
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $read = $this->request('GET', $reviews, $this->c->learner);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getBody());
        $before = $this->json($read)['data'];
        self::assertSame([null, 0, false, null], [$before['average'], $before['count'], $before['can_review'], $before['mine']]);
        $refused = $this->request('PUT', $reviews, $this->c->learner, ['rating' => 5]);
        self::assertSame([403, 'review_not_allowed'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);

        // A lesson finished: the review, signed « Prénom I. ».
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
        foreach (['no star' => ['rating' => 0], 'six stars' => ['rating' => 6], 'stars as text' => ['rating' => '4'], 'too long' => ['rating' => 4, 'body' => str_repeat('a', 2001)]] as $case => $body) {
            $answer = $this->request('PUT', $reviews, $this->c->learner, $body);
            self::assertSame([422, 'invalid_review'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $given = $this->json($this->request('PUT', $reviews, $this->c->learner, ['rating' => 4, 'body' => '  Clair et court. ']))['data'];
        $first = $this->c->learner->getFirstName()->value;
        $initial = mb_strtoupper(mb_substr($this->c->learner->getLastName()->value, 0, 1));
        self::assertSame([4.0, 1, true], [(float) $given['average'], $given['count'], $given['can_review']]);
        self::assertSame([4, 'Clair et court.', "$first $initial.", true], [$given['mine']['rating'], $given['mine']['body'], $given['mine']['author'], $given['mine']['mine']]);

        // Rewritten: still one; the average in the catalogue and on the page.
        $this->request('PUT', $reviews, $this->c->learner, ['rating' => 2]);
        $catalogue = array_column($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'], null, 'id');
        self::assertSame(['average' => 2, 'count' => 1], array_map('intval', $catalogue[$course]['rating']));
        self::assertSame(1, $this->json($this->request('GET', "$this->base/catalogue/$course", $this->c->creator))['data']['rating']['count']);
        $stars = array_column($this->json($this->request('GET', $reviews, $this->c->creator))['data']['stars'], 'count', 'star');
        self::assertSame([5 => 0, 4 => 0, 3 => 0, 2 => 1, 1 => 0], $stars);

        // The creator answers once: the author is told by the bell; the answer is kept when the review is rewritten.
        $id = $given['mine']['id'];
        self::assertSame(403, $this->request('PUT', "$this->base/courses/$course/reviews/$id/reply", $this->c->learner, ['reply' => 'Moi'])->getStatusCode());
        $this->request('PUT', "$this->base/courses/$course/reviews/$id/reply", $this->c->creator, ['reply' => 'Merci, nous allons compléter.']);
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0];
        self::assertSame(['review_reply', 'Insérer un tableau', "/app/learn/$course"], [$bell['kind'], $bell['title'], $bell['href']]);
        $this->request('PUT', $reviews, $this->c->learner, ['rating' => 3]);
        $mine = $this->json($this->request('GET', $reviews, $this->c->learner))['data']['mine'];
        self::assertSame([3, 'Merci, nous allons compléter.'], [$mine['rating'], $mine['reply']['body']]);

        // Removed: gone from the average.
        $this->request('DELETE', $reviews, $this->c->learner);
        self::assertSame(0, $this->json($this->request('GET', $reviews, $this->c->learner))['data']['count']);
        self::assertNull(array_column($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'], null, 'id')[$course]['rating']);
    }

    public function testTheOtherCompany(): void
    {
        [$course, $lesson] = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
        $id = $this->json($this->request('PUT', "$this->base/catalogue/$course/reviews", $this->c->learner, ['rating' => 5]))['data']['mine']['id'];

        $other = $this->company('autre');
        $theirs = "/api/workspaces/{$other->id()}";
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$course/reviews", $other->learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$theirs/catalogue/$course/reviews", $other->learner)->getStatusCode());
        self::assertSame(404, $this->request('PUT', "$theirs/catalogue/$course/reviews", $other->learner, ['rating' => 1])->getStatusCode());
        self::assertSame(404, $this->request('PUT', "$theirs/courses/$course/reviews/$id/reply", $other->creator, ['reply' => 'Intrus'])->getStatusCode());
        self::assertSame([5], array_column($this->json($this->request('GET', "$this->base/courses/$course/reviews", $this->c->creator))['data']['reviews'], 'rating'));
    }

    /** @return array{0: string, 1: string} a published course of one text lesson, and that lesson */
    private function course(string $title): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $made = $this->json($this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data'];
        $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return [$course['id'], $made['sections'][0]['lessons'][0]['id']];
    }
}
