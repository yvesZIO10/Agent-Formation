<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Progressive unlocking (lot 6, palier 3, PR 4): a lesson opens once the one
 * before is finished, a quiz once passed. The platform refuses what a closed
 * lesson holds — its content in the course, its progress, its quiz, its notes,
 * its video, its files and resources — and the builder sees everything open.
 */
final class CourseRulesTest extends AgentTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testALessonOpensOnceTheOneBeforeIsFinishedAndTheServerRefusesWhatIsClosed(): void
    {
        $c = $this->course(progressive: true);
        $learn = "$this->base/catalogue/{$c['id']}";
        $view = fn(): array => $this->json($this->request('GET', $learn, $this->c->learner))['data'];
        $lessons = fn(): array => array_column($view()['sections'][0]['lessons'], null, 'id');

        $now = $lessons();
        self::assertArrayNotHasKey('locked', $now[$c['text']]);
        self::assertSame('Ctrl + S enregistre.', $now[$c['text']]['body']);
        foreach (['quiz', 'tutorial', 'document'] as $closed) {
            self::assertTrue($now[$c[$closed]]['locked'] ?? false, "$closed is closed");
        }
        self::assertSame(['id', 'type', 'title', 'duration_ms', 'locked'], array_keys($now[$c['tutorial']]), 'a closed lesson shows its title and kind only');
        self::assertArrayNotHasKey('file', $now[$c['document']]);
        self::assertArrayNotHasKey('resources', $now[$c['document']]);

        $refused = [
            'progress' => $this->request('PUT', "$learn/lessons/{$c['tutorial']}/progress", $this->c->learner, ['position_ms' => 99999999]),
            'finished by its button' => $this->request('PUT', "$learn/lessons/{$c['document']}/progress", $this->c->learner, ['completed' => true]),
            'quiz' => $this->request('GET', "$learn/lessons/{$c['quiz']}/quiz", $this->c->learner),
            'quiz attempt' => $this->request('POST', "$learn/lessons/{$c['quiz']}/quiz/attempts", $this->c->learner),
            'note' => $this->request('POST', "$learn/lessons/{$c['document']}/notes", $this->c->learner, ['body' => 'Une note']),
        ];
        foreach ($refused as $what => $answer) {
            self::assertSame([403, 'lesson_locked'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $what);
        }
        self::assertSame(404, $this->request('GET', "$this->base/media/{$c['asset']}", $this->c->learner)->getStatusCode(), 'the video of a closed lesson');
        self::assertSame(404, $this->request('GET', "$this->base/course-files/{$c['pdf']}/content", $this->c->learner)->getStatusCode(), 'the PDF of a closed lesson');
        self::assertSame(404, $this->request('GET', "$this->base/course-files/{$c['zip']}/content", $this->c->learner)->getStatusCode(), 'a resource of a closed lesson');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM lesson_progress WHERE completed_at IS NOT NULL'));

        // The text finished: the quiz opens, not what follows it.
        $this->request('PUT', "$learn/lessons/{$c['text']}/progress", $this->c->learner, ['completed' => true]);
        $now = $lessons();
        self::assertArrayNotHasKey('locked', $now[$c['quiz']]);
        self::assertTrue($now[$c['tutorial']]['locked'] ?? false);

        // Failed, the quiz keeps what follows closed; passed, it opens it.
        $quiz = "$learn/lessons/{$c['quiz']}/quiz";
        $open = $this->json($this->request('POST', "$quiz/attempts", $this->c->learner))['data']['open'];
        $this->request('POST', "$quiz/attempts/{$open['id']}", $this->c->learner, ['answers' => [$open['questions'][0]['id'] => false]]);
        self::assertTrue($lessons()[$c['tutorial']]['locked'] ?? false, 'a failed quiz keeps the rest closed');
        $open = $this->json($this->request('POST', "$quiz/attempts", $this->c->learner))['data']['open'];
        $passed = $this->json($this->request('POST', "$quiz/attempts/{$open['id']}", $this->c->learner, ['answers' => [$open['questions'][0]['id'] => true]]));
        self::assertArrayNotHasKey('locked', array_column($passed['course']['sections'][0]['lessons'], null, 'id')[$c['tutorial']], 'the answer says it at once');
        self::assertSame(200, $this->request('GET', "$this->base/media/{$c['asset']}", $this->c->learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/course-files/{$c['pdf']}/content", $this->c->learner)->getStatusCode(), 'the PDF waits for the tutorial');

        // The tutorial seen to its end: the PDF opens, with its resource.
        $length = (int) $lessons()[$c['tutorial']]['duration_ms'];
        $this->request('PUT', "$learn/lessons/{$c['tutorial']}/progress", $this->c->learner, ['position_ms' => $length]);
        $now = $lessons();
        self::assertArrayNotHasKey('locked', $now[$c['document']]);
        self::assertSame($c['pdf'], $now[$c['document']]['file']['id']);
        self::assertSame(200, $this->request('GET', "$this->base/course-files/{$c['pdf']}/content", $this->c->learner)->getStatusCode());
        self::assertSame(200, $this->request('GET', "$this->base/course-files/{$c['zip']}/content", $this->c->learner)->getStatusCode());

        // Each their own way: another member starts from the first lesson.
        self::assertTrue(array_column($this->json($this->request('GET', $learn, $this->c->admin))['data']['sections'][0]['lessons'], null, 'id')[$c['quiz']]['locked'] ?? false);
    }

    public function testOffOrInTheBuilderEverythingIsOpenAndAFinishedLessonStaysOpen(): void
    {
        $c = $this->course(progressive: false);
        $learn = "$this->base/catalogue/{$c['id']}";
        $locked = fn(): array => array_keys(array_filter(array_column(
            $this->json($this->request('GET', $learn, $this->c->learner))['data']['sections'][0]['lessons'],
            'locked',
            'id',
        )));
        self::assertSame([], $locked(), 'off, every lesson is open');

        // Finished before the option: it stays open.
        $this->request('PUT', "$learn/lessons/{$c['document']}/progress", $this->c->learner, ['completed' => true]);
        $on = $this->request('PATCH', "$this->base/courses/{$c['id']}", $this->c->creator, ['progressive' => true]);
        self::assertSame([200, true], [$on->getStatusCode(), $this->json($on)['data']['progressive']]);
        self::assertSame([$c['quiz'], $c['tutorial']], $locked());

        $builder = $this->json($this->request('GET', "$this->base/courses/{$c['id']}", $this->c->creator))['data']['sections'][0]['lessons'];
        self::assertSame([], array_filter(array_column($builder, 'locked')), 'the builder and its preview see every lesson');
        self::assertSame($c['asset'], $builder[2]['video_id']);

        $wrong = $this->request('PATCH', "$this->base/courses/{$c['id']}", $this->c->creator, ['progressive' => 'oui']);
        self::assertSame([422, 'invalid_course'], [$wrong->getStatusCode(), $this->json($wrong)['code'] ?? null]);
        $copy = $this->json($this->request('POST', "$this->base/courses/{$c['id']}/duplicate", $this->c->creator))['data'];
        self::assertTrue($copy['progressive'], 'a copy keeps the rule');
        self::assertSame(403, $this->request('PATCH', "$this->base/courses/{$c['id']}", $this->c->learner, ['progressive' => false])->getStatusCode());
    }

    public function testInTheThreadTheRuleIsSetAtOnceOnADraftAndAfterAClickOnAPublishedCourse(): void
    {
        $draft = $this->course(progressive: false, publish: false);
        $thread = $this->json($this->request('POST', "$this->base/conversations", $this->c->creator, []))['id'];
        $toolbox = $this->service(ConversationToolbox::class);
        self::assertFalse($toolbox->needsConfirmation('set_course_rules', $this->conversation($thread), ['course' => $draft['id'], 'progressive' => true]));

        [$set, $failed] = $this->call($thread, 'set_course_rules', ['course' => $draft['id'], 'progressive' => true]);
        self::assertFalse($failed, json_encode($set) ?: '');
        self::assertTrue($set['progressive']);
        self::assertStringContainsString('brouillon', $set['applied']);
        self::assertTrue($this->call($thread, 'read_course', ['course' => $draft['id']])[0]['progressive']);
        [, $failed] = $this->call($thread, 'set_course_rules', ['course' => $draft['id'], 'progressive' => 'oui']);
        self::assertTrue($failed, 'true or false only');

        $published = $this->course(progressive: false);
        self::assertTrue($toolbox->needsConfirmation('set_course_rules', $this->conversation($thread), ['course' => $published['id'], 'progressive' => true]), 'its learners feel it at once');

        $other = $this->company('autre');
        $theirs = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data'];
        [, $failed] = $this->call($thread, 'set_course_rules', ['course' => $theirs['id'], 'progressive' => true]);
        self::assertTrue($failed, 'their course from our thread');
        [, $failed] = $this->call($thread, 'set_course_rules', ['course' => $draft['id'], 'progressive' => false], $this->c->learner);
        self::assertTrue($failed, 'only the creator of the thread');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT progressive FROM course WHERE title = ?', ['La leur']));
    }

    /**
     * A course: a text, a quiz of one question, a tutorial, then a PDF with a resource.
     *
     * @return array<string,string> its id, its lessons by kind, the asset, the PDF, the resource
     */
    private function course(bool $progressive, bool $publish = true): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Enregistrer']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $add = fn(array $lesson): array => $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, $lesson))['data'];
        $add(['type' => 'text', 'title' => 'Le raccourci', 'body' => 'Ctrl + S enregistre.']);
        $add(['type' => 'quiz', 'quiz' => ['questions' => [['type' => 'true_false', 'prompt' => 'Ctrl + S enregistre.', 'answers' => [true]]]]]);
        $video = $this->readyVideo();
        $add(['type' => 'tutorial', 'request_id' => $video['request']]);
        $pdf = $this->send('document', 'guide.pdf', self::PDF);
        $view = $add(['type' => 'document', 'file_id' => $pdf]);
        [$text, $quiz, $tutorial, $document] = array_column($view['sections'][0]['lessons'], 'id');
        $zip = $this->send('attachment', 'modele.zip', "PK\x03\x04" . str_repeat("\x00", 40));
        $this->request('POST', "$path/lessons/$document/resources", $this->c->creator, ['file_id' => $zip]);
        $this->request('PATCH', $path, $this->c->creator, ['progressive' => $progressive]);
        if ($publish) {
            $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return [
            'id' => $course['id'], 'text' => $text, 'quiz' => $quiz, 'tutorial' => $tutorial, 'document' => $document,
            'asset' => $video['asset'], 'pdf' => $pdf, 'zip' => $zip,
        ];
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
