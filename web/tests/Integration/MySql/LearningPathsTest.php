<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Learning paths (lot 6, palier 4, PR 1): built by who builds the courses,
 * of courses of the company only, published once each is; followed by every
 * member, the next course closed while the one before is not finished when
 * the order is imposed.
 */
final class LearningPathsTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testAPathIsBuiltOfPublishedCoursesOfTheCompany(): void
    {
        $first = $this->course('Insérer un tableau', publish: true);
        $second = $this->course('Mettre en forme', publish: false);
        $created = $this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Bien démarrer avec Word']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $path = "$this->base/paths/{$this->json($created)['data']['id']}";

        $arranged = $this->json($this->request('PUT', "$path/courses", $this->c->creator, ['courses' => [$first, $second]]))['data'];
        self::assertSame([$first, $second], array_column($arranged['courses'], 'id'), 'a draft path takes a draft course');
        $refused = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame([422, 'invalid_path'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);
        self::assertStringContainsString('not published', $this->json($refused)['message']);

        $this->request('PATCH', "$this->base/courses/$second", $this->c->creator, ['status' => 'published']);
        $published = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published', 'ordered' => true, 'description' => 'Les bases.']);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        self::assertSame(['published', true, 'Les bases.', 2], [$this->json($published)['data']['status'], $this->json($published)['data']['ordered'], $this->json($published)['data']['description'], $this->json($published)['data']['courses_count']]);

        $other = $this->company('autre');
        $theirs = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data']['id'];
        $refusals = [
            'a course of another company' => [$first, $theirs],
            'twice the same course' => [$first, $first],
            'a draft in a published path' => [$first, $this->course('Brouillon', publish: false)],
            'no course left in a published path' => [],
        ];
        foreach ($refusals as $case => $courses) {
            $answer = $this->request('PUT', "$path/courses", $this->c->creator, ['courses' => $courses]);
            self::assertSame(422, $answer->getStatusCode(), $case);
        }
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM learning_path_item'), 'a refused order changes nothing');

        self::assertSame(422, $this->request('DELETE', $path, $this->c->creator)->getStatusCode(), 'a published path is withdrawn first');
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'archived']);
        self::assertSame(204, $this->request('DELETE', $path, $this->c->creator)->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM learning_path_item'));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course WHERE status = ?', ['published']), 'its courses stay');
    }

    public function testOnlyWhoBuildsTheCoursesBuildsAPathAndInItsCompany(): void
    {
        $path = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Le nôtre']))['data']['id'];
        self::assertSame(403, $this->request('GET', "$this->base/paths", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', "$this->base/paths", $this->c->learner, ['title' => 'Pas moi'])->getStatusCode());
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/paths/$path", $other->creator)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/paths", $other->creator))['data']);
        self::assertSame(422, $this->request('POST', "$this->base/paths", $this->c->creator, ['title' => ''])->getStatusCode());
    }

    public function testALearnerFollowsAPathAndTheOrderOpensTheNextCourse(): void
    {
        $first = $this->course('Insérer un tableau', publish: true);
        $second = $this->course('Mettre en forme', publish: true);
        $created = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Bien démarrer']))['data']['id'];
        $path = "$this->base/paths/$created";
        $this->request('PUT', "$path/courses", $this->c->creator, ['courses' => [$first, $second]]);
        $follow = "$this->base/catalogue/paths/$created";

        self::assertSame(404, $this->request('GET', $follow, $this->c->learner)->getStatusCode(), 'a draft path is not followed');
        self::assertSame([], $this->json($this->request('GET', "$this->base/catalogue/paths", $this->c->learner))['data']);
        // The admin began the second course before the path was published: it stays open to them.
        $this->request('POST', "$this->base/catalogue/$second/enrollment", $this->c->admin);
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'published', 'ordered' => true]);
        self::assertNull($this->json($this->request('GET', "$this->base/catalogue/$second", $this->c->admin))['data']['waiting_for'], 'a course begun stays open');

        $listed = $this->json($this->request('GET', "$this->base/catalogue/paths", $this->c->learner))['data'];
        self::assertSame([[$created, 2, 0, false]], array_map(static fn(array $p): array => [$p['id'], $p['courses_count'], $p['courses_done'], $p['completed']], $listed));
        $view = $this->json($this->request('GET', $follow, $this->c->learner))['data'];
        self::assertSame([[$first, false], [$second, true]], array_map(static fn(array $c): array => [$c['id'], $c['locked']], $view['courses']), 'ordered: the second waits for the first');

        // The order holds everywhere: in the catalogue, on the page of the course, and at every way in.
        $catalogue = array_column($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'], null, 'id');
        self::assertSame([null, 'Insérer un tableau'], [$catalogue[$first]['waiting_for'], $catalogue[$second]['waiting_for']]);
        $page = $this->json($this->request('GET', "$this->base/catalogue/$second", $this->c->learner))['data'];
        self::assertSame(['Insérer un tableau', true], [$page['waiting_for'], $page['sections'][0]['lessons'][0]['locked'] ?? false]);
        $enrolled = $this->request('POST', "$this->base/catalogue/$second/enrollment", $this->c->learner);
        self::assertSame([403, 'course_locked'], [$enrolled->getStatusCode(), $this->json($enrolled)['code'] ?? null]);
        $lesson = $page['sections'][0]['lessons'][0]['id'];
        self::assertSame(403, $this->request('PUT', "$this->base/catalogue/$second/lessons/$lesson/progress", $this->c->learner, ['completed' => true])->getStatusCode());

        // The first finished: the second opens.
        $this->finish($first);
        self::assertNull($this->json($this->request('GET', "$this->base/catalogue/$second", $this->c->learner))['data']['waiting_for']);
        $view = $this->json($this->request('GET', $follow, $this->c->learner))['data'];
        self::assertSame([false, false], array_column($view['courses'], 'locked'));
        self::assertSame([1, false], [$view['courses_done'], $view['completed']]);
        $this->finish($second);
        self::assertTrue($this->json($this->request('GET', $follow, $this->c->learner))['data']['completed']);

        // Not ordered, every course is open; a course withdrawn leaves the path of the learner.
        $this->request('PATCH', $path, $this->c->creator, ['ordered' => false]);
        $this->request('PATCH', "$this->base/courses/$second", $this->c->creator, ['status' => 'draft']);
        $view = $this->json($this->request('GET', $follow, $this->c->admin))['data'];
        self::assertSame([[$first, false]], array_map(static fn(array $c): array => [$c['id'], $c['locked']], $view['courses']));

        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/catalogue/paths/$created", $other->learner)->getStatusCode());
        self::assertSame(401, $this->request('GET', $follow, null)->getStatusCode());
    }

    /** A course of one text lesson, published unless asked. */
    private function course(string $title, bool $publish): string
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        if ($publish) {
            $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return $course['id'];
    }

    /** The learner finishes the course: its one lesson, by its button. */
    private function finish(string $course): void
    {
        $view = $this->json($this->request('GET', "$this->base/catalogue/$course", $this->c->learner))['data'];
        $lesson = $view['sections'][0]['lessons'][0]['id'];
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
    }
}
