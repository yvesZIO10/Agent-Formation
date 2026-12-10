<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * The catalogue of the people who learn (lot 6, palier 2): every member sees
 * the published courses of the company, starts one, and reads what its
 * lessons show. A draft is a 404, an archived course stays open to whoever
 * began it, and another company finds nothing.
 */
final class CatalogueTest extends AgentTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testAMemberSeesThePublishedCoursesAndStartsOne(): void
    {
        [$published] = $this->course('Publiée', publish: true);
        $this->course('Brouillon');

        foreach ([$this->c->learner, $this->c->creator, $this->c->admin, $this->c->owner] as $who) {
            $list = $this->json($this->request('GET', "$this->base/catalogue", $who))['data'];
            self::assertSame(['Publiée'], array_column($list, 'title'), 'everyone learns, and a draft is not there');
        }
        $course = "$this->base/catalogue/{$published['id']}";
        self::assertFalse($this->json($this->request('GET', $course, $this->c->learner))['data']['enrolled']);

        $started = $this->request('POST', "$course/enrollment", $this->c->learner);
        self::assertSame(200, $started->getStatusCode(), (string) $started->getBody());
        self::assertTrue($this->json($started)['data']['enrolled']);
        $this->request('POST', "$course/enrollment", $this->c->learner);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM enrollment'), 'started once');
        self::assertTrue($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'][0]['enrolled']);
        self::assertFalse($this->json($this->request('GET', "$this->base/catalogue", $this->c->creator))['data'][0]['enrolled'], 'one person, one enrollment');
    }

    public function testADraftIsNotFoundAndAnArchivedCourseStaysWithWhoBeganIt(): void
    {
        [$draft] = $this->course('Brouillon');
        foreach (['GET' => '', 'POST' => '/enrollment'] as $method => $end) {
            self::assertSame(404, $this->request($method, "$this->base/catalogue/{$draft['id']}$end", $this->c->learner)->getStatusCode());
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM enrollment'));

        [$archived, , $pdf] = $this->course('Archivée', publish: true);
        $this->request('POST', "$this->base/catalogue/{$archived['id']}/enrollment", $this->c->learner);
        $this->request('PATCH', "$this->base/courses/{$archived['id']}", $this->c->creator, ['status' => 'archived']);

        self::assertSame(['Archivée'], array_column($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'], 'title'), 'begun, it stays');
        self::assertSame(200, $this->request('GET', "$this->base/course-files/$pdf/content", $this->c->learner)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "$this->base/catalogue", $this->c->creator))['data'], 'not begun, it is gone');
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/{$archived['id']}", $this->c->creator)->getStatusCode());
    }

    public function testALearnerReadsWhatAFollowedLessonShowsAndNothingElse(): void
    {
        [$course, $video, $pdf, $zip] = $this->course('Publiée', publish: true);
        $loose = $this->send('document', 'Hors formation.pdf', self::PDF . ' ');
        [, $draftVideo, $draftPdf] = $this->course('Brouillon');

        $media = "$this->base/media/$video";
        foreach (["$media", "$media/key", "$media/subtitles", "$media/hls/master"] as $address) {
            self::assertSame(200, $this->request('GET', $address, $this->c->learner)->getStatusCode(), $address);
        }
        self::assertSame(200, $this->request('GET', "$this->base/course-files/$pdf/content", $this->c->learner)->getStatusCode(), 'read in the page');
        self::assertSame(403, $this->request('GET', "$this->base/course-files/$pdf/content?download=1", $this->c->learner)->getStatusCode(), 'not let go by the creator');
        self::assertSame(200, $this->request('GET', "$this->base/course-files/$zip/content", $this->c->learner)->getStatusCode(), 'a resource is taken away');

        $lesson = $this->json($this->request('GET', "$this->base/courses/{$course['id']}", $this->c->creator))['data']['sections'][0]['lessons'][1]['id'];
        $this->request('PATCH', "$this->base/courses/{$course['id']}/lessons/$lesson", $this->c->creator, ['downloadable' => true]);
        self::assertSame(200, $this->request('GET', "$this->base/course-files/$pdf/content?download=1", $this->c->learner)->getStatusCode(), 'let go now');

        foreach (["$this->base/media/$draftVideo", "$this->base/media/$draftVideo/key", "$this->base/course-files/$draftPdf/content", "$this->base/course-files/$loose/content"] as $address) {
            self::assertSame(404, $this->request('GET', $address, $this->c->learner)->getStatusCode(), "a draft, or a file in no course: $address");
        }
        // What only a creator does stays closed.
        self::assertSame(403, $this->request('PUT', "$media/layouts", $this->c->learner, ['layouts' => []])->getStatusCode());
        self::assertSame(403, $this->request('DELETE', "$this->base/course-files/$loose", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('GET', "$this->base/courses/{$course['id']}", $this->c->learner)->getStatusCode(), 'the builder is not the catalogue');
    }

    public function testTheProgressOfALessonIsKeptToTheSecondAndFinishesTheCourse(): void
    {
        [$course] = $this->course('Publiée', publish: true);
        $path = "$this->base/catalogue/{$course['id']}";
        [$tutorial, $document] = array_column($this->json($this->request('GET', $path, $this->c->learner))['data']['sections'][0]['lessons'], 'id');
        $record = fn(string $lesson, array $body = []): array => $this->json($this->request('PUT', "$path/lessons/$lesson/progress", $this->c->learner, $body))['data'];

        $now = $record($tutorial);
        self::assertTrue($now['enrolled'], 'opening a lesson starts the course');
        self::assertSame($tutorial, $now['last_lesson_id']);

        $now = $record($tutorial, ['position_ms' => 4000]);
        // updated_at: when the lesson was last seen, for the freshness badge (#307).
        self::assertIsInt($now['progress'][$tutorial]['updated_at']);
        self::assertSame(['position_ms' => 4000, 'completed' => false], array_diff_key($now['progress'][$tutorial], ['updated_at' => true]));
        self::assertFalse($record($tutorial, ['completed' => true])['progress'][$tutorial]['completed'], 'a video is finished by watching it, not by a button');

        self::assertTrue($record($tutorial, ['position_ms' => 8100])['progress'][$tutorial]['completed'], '90 % of 9 s');
        $now = $record($tutorial, ['position_ms' => 1000]);
        self::assertSame(['position_ms' => 1000, 'completed' => true], array_diff_key($now['progress'][$tutorial], ['updated_at' => true]), 'watched again: resumed there, still finished');
        self::assertFalse($now['completed']);

        $now = $record($document, ['completed' => true]);
        self::assertTrue($now['progress'][$document]['completed'], 'a PDF is finished by its button');
        self::assertTrue($now['completed']);
        self::assertSame($document, $now['last_lesson_id']);
        self::assertNotNull($this->connection()->fetchOne('SELECT completed_at FROM enrollment'));
        self::assertSame([], $this->json($this->request('GET', $path, $this->c->creator))['data']['progress'], 'one person, one progress');
        [$mine] = $this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'];
        self::assertSame([2, true, $document], [$mine['done'], $mine['completed'], $mine['last_lesson_id']], 'my courses, as the list says');
        self::assertIsInt($mine['last_seen_at']);
        [$theirs] = $this->json($this->request('GET', "$this->base/catalogue", $this->c->creator))['data'];
        self::assertSame([0, false, null, null], [$theirs['done'], $theirs['completed'], $theirs['last_lesson_id'], $theirs['last_seen_at']]);

        // A lesson added after: the course is to finish again.
        $this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Ajout', 'body' => 'Encore']);
        self::assertFalse($this->json($this->request('GET', $path, $this->c->learner))['data']['completed']);

        // A lesson of a draft, or of another course through this one, is not reached.
        [$draft] = $this->course('Brouillon');
        $draftLesson = $this->json($this->request('GET', "$this->base/courses/{$draft['id']}", $this->c->creator))['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(404, $this->request('PUT', "$this->base/catalogue/{$draft['id']}/lessons/$draftLesson/progress", $this->c->learner)->getStatusCode());
        self::assertSame(404, $this->request('PUT', "$path/lessons/$draftLesson/progress", $this->c->learner)->getStatusCode());
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM lesson_progress'));
    }

    public function testPersonalNotesAreTheirAuthorsAlone(): void
    {
        [$course] = $this->course('Publiée', publish: true);
        $path = "$this->base/catalogue/{$course['id']}";
        [$tutorial, $document] = array_column($this->json($this->request('GET', $path, $this->c->learner))['data']['sections'][0]['lessons'], 'id');

        $made = $this->request('POST', "$path/lessons/$document/notes", $this->c->learner, ['body' => '  Relire la page 2  ']);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $this->request('POST', "$path/lessons/$tutorial/notes", $this->c->learner, ['body' => 'Le menu Insertion', 'at_ms' => 4200]);
        self::assertSame(400, $this->request('POST', "$path/lessons/$tutorial/notes", $this->c->learner, ['body' => '   '])->getStatusCode());

        $notes = $this->json($this->request('GET', "$path/notes", $this->c->learner))['data'];
        self::assertSame([['Le menu Insertion', 4200, $tutorial], ['Relire la page 2', null, $document]], array_map(static fn(array $n): array => [$n['body'], $n['at_ms'], $n['lesson_id']], $notes), 'in the order of the course');
        self::assertSame([], $this->json($this->request('GET', "$path/notes", $this->c->creator))['data'], 'nobody reads my notes');

        $note = "$path/notes/{$notes[0]['id']}";
        foreach (['PATCH' => ['body' => 'Volé'], 'DELETE' => []] as $method => $body) {
            self::assertSame(404, $this->request($method, $note, $this->c->creator, $body)->getStatusCode(), "another's note: $method");
        }
        self::assertSame('Le menu Insertion, onglet Tableau', $this->json($this->request('PATCH', $note, $this->c->learner, ['body' => 'Le menu Insertion, onglet Tableau']))['data']['body']);
        self::assertSame(204, $this->request('DELETE', $note, $this->c->learner)->getStatusCode());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM lesson_note'));

        [$draft] = $this->course('Brouillon');
        $draftLesson = $this->json($this->request('GET', "$this->base/courses/{$draft['id']}", $this->c->creator))['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(404, $this->request('POST', "$this->base/catalogue/{$draft['id']}/lessons/$draftLesson/notes", $this->c->learner, ['body' => 'x'])->getStatusCode());
        self::assertSame(404, $this->request('POST', "$path/lessons/$draftLesson/notes", $this->c->learner, ['body' => 'x'])->getStatusCode(), 'a lesson of another course');
    }

    public function testAnotherCompanyFindsNothingOfOurs(): void
    {
        [$course, $video, $pdf] = $this->course('Publiée', publish: true);
        $lesson = $this->json($this->request('GET', "$this->base/catalogue/{$course['id']}", $this->c->learner))['data']['sections'][0]['lessons'][0]['id'];
        $other = $this->company('autre');

        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/catalogue", $other->learner))['data']);
        foreach ([
            ['GET', "/catalogue/{$course['id']}"], ['POST', "/catalogue/{$course['id']}/enrollment"], ['PUT', "/catalogue/{$course['id']}/lessons/$lesson/progress"],
            ['GET', "/catalogue/{$course['id']}/notes"], ['POST', "/catalogue/{$course['id']}/lessons/$lesson/notes"],
            ['GET', "/media/$video"], ['GET', "/media/$video/key"], ['GET', "/course-files/$pdf/content"],
        ] as [$method, $end]) {
            self::assertSame(404, $this->request($method, $this->base . $end, $other->learner)->getStatusCode(), "our address: $end");
            self::assertSame(404, $this->request($method, "/api/workspaces/{$other->id()}$end", $other->learner)->getStatusCode(), "their address: $end");
            self::assertSame(401, $this->request($method, $this->base . $end, null)->getStatusCode(), "anonymous: $end");
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM enrollment'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM lesson_progress'));
    }

    /**
     * A course with a tutorial, a PDF read in the page and an attachment.
     *
     * @return array{0: array<string,mixed>, 1: string, 2: string, 3: string} The course, the video, the PDF, the attachment.
     */
    private function course(string $title, bool $publish = false): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $video = $this->readyVideo();
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'tutorial', 'request_id' => $video['request']]);
        $pdf = $this->send('document', "$title.pdf", self::PDF . $title);
        $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'document', 'file_id' => $pdf]))['data'];
        $zip = $this->send('attachment', "$title.zip", "PK\x03\x04" . str_repeat("\x00", 40) . $title);
        $this->request('POST', "$path/lessons/{$view['sections'][0]['lessons'][1]['id']}/resources", $this->c->creator, ['file_id' => $zip]);
        if ($publish) {
            $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return [$course, $video['asset'], $pdf, $zip];
    }

    private function send(string $kind, string $name, string $bytes): string
    {
        $started = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => $kind, 'name' => $name, 'size' => strlen($bytes)]);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['data']['id'];
        $this->request('PUT', "$this->base/course-files/$id/parts/1", $this->c->creator, $bytes, ['Content-Type' => 'application/octet-stream']);
        self::assertSame(200, $this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator)->getStatusCode());

        return $id;
    }
}
