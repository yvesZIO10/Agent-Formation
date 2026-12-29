<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\KnowledgeIndex;
use Assistant\Infrastructure\Embeddings;
use Assistant\Infrastructure\Qdrant;
use Doctrine\DBAL\ParameterType;
use ReflectionProperty;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Tests\Support\FakeEmbeddingsClient;
use User\Domain\ValueObjects\Role;

/**
 * The index of the assistant of the learners (lot 7, PR 1): the published courses cut in fragments, never a quiz nor
 * a draft; found by meaning and by words, within one company and the courses given; a change computes only what
 * changed; a course back to draft or deleted leaves the index; the super-admin sees it and rebuilds it.
 */
final class KnowledgeIndexTest extends AgentTestCase
{
    private const BOLD = 'Pour mettre un texte en gras, sélectionnez-le puis cliquez sur le bouton G de la barre.';

    private FakeEmbeddingsClient $openAi;
    /** @var array{0: GuardedClientInterface, 1: ?string} */
    private array $real;

    protected function setUp(): void
    {
        parent::setUp();
        $embeddings = $this->service(Embeddings::class);
        $this->real = [(new ReflectionProperty(Embeddings::class, 'http'))->getValue($embeddings), (new ReflectionProperty(Embeddings::class, 'apiKey'))->getValue($embeddings)];
        $this->openAi = new FakeEmbeddingsClient();
        $this->openAiKey('test-key');
    }

    protected function tearDown(): void
    {
        $embeddings = $this->service(Embeddings::class);
        (new ReflectionProperty(Embeddings::class, 'http'))->setValue($embeddings, $this->real[0]);
        (new ReflectionProperty(Embeddings::class, 'apiKey'))->setValue($embeddings, $this->real[1]);
        parent::tearDown();
    }

    public function testThePublishedCoursesAreFoundWithinTheirCompanyOnly(): void
    {
        $video = $this->readyVideo();
        $ours = $this->course($this->c, 'Mettre en forme un texte', self::BOLD, ['type' => 'tutorial', 'request_id' => $video['request']]);
        $draft = $this->course($this->c, 'Le brouillon secret', 'Le mot de passe du coffre est caché sous le clavier.', null, false);
        $other = $this->company('autre');
        $theirs = $this->course($other, 'Mettre en gras chez eux', self::BOLD);
        $quiz = $this->lesson($this->c, $ours, ['type' => 'quiz', 'title' => 'Le quiz du gras']);
        $this->index()->run();

        $chunks = $this->chunks($ours);
        self::assertSame(['course', 'step', 'step', 'text'], array_column($chunks, 'kind'), 'the presentation, the two steps of the tutorial, the text');
        self::assertSame([[0, 4000], [4000, 9000]], array_map(static fn(array $c): array => [(int) $c['start_ms'], (int) $c['end_ms']], array_values(array_filter($chunks, static fn(array $c): bool => $c['kind'] === 'step'))));
        self::assertStringContainsString('Nouvelle facture', $chunks[1]['label']);
        self::assertNotContains($quiz, array_column($chunks, 'lesson'), 'never a quiz');
        self::assertSame([], $this->chunks($draft), 'never a draft');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM knowledge_chunk WHERE indexed = 0 AND course_id IN (?, ?)', [Uuid::fromString($ours)->getBytes(), Uuid::fromString($theirs)->getBytes()], [ParameterType::BINARY, ParameterType::BINARY]));

        // Found by its words and its meaning, within its company and the courses given.
        $found = $this->index()->search($this->c->id(), [$ours], 'Comment mettre en gras ?');
        self::assertSame('text', $found[0]['kind']);
        self::assertSame([$ours], array_values(array_unique(array_column($found, 'course'))));
        self::assertSame([], $this->index()->search($this->c->id(), [$theirs], 'mettre en gras'), 'the course of another company');
        self::assertSame([], $this->index()->search($other->id(), [$ours], 'mettre en gras'), 'another company asking for ours');
        self::assertSame([], $this->index()->search($this->c->id(), [$draft], 'mot de passe du coffre'), 'a draft');
        self::assertSame([], $this->index()->search($this->c->id(), [], 'mettre en gras'), 'no course to read');
        $step = $this->index()->search($this->c->id(), [$ours], 'nouvelle facture');
        self::assertSame(['step', 0], [$step[0]['kind'], $step[0]['start_ms']], 'the step, at its time in the video');
    }

    public function testWithoutOpenAiTheWordsStillFindIt(): void
    {
        $this->openAiKey('');
        $course = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->index()->run();

        self::assertSame([], $this->openAi->texts, 'nothing asked of OpenAI');
        self::assertSame(['text'], array_column($this->index()->search($this->c->id(), [$course], 'bouton gras'), 'kind'));

        // The key given later: the meaning is computed and pushed again.
        $this->openAiKey('test-key');
        $this->index()->run();
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM knowledge_chunk WHERE course_id = ? AND (embedding IS NULL OR indexed = 0)', [Uuid::fromString($course)->getBytes()], [ParameterType::BINARY]));
    }

    public function testAChangeComputesOnlyWhatChanged(): void
    {
        $course = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->index()->run();
        $before = array_column($this->chunks($course), 'id', 'kind');
        $paid = count($this->openAi->texts);

        $lesson = $this->chunks($course)[1]['lesson'];
        // A minute later: the change is newer than what the index read.
        $this->connection()->executeStatement('UPDATE knowledge_course SET indexed_at = indexed_at - INTERVAL 1 MINUTE WHERE course_id = ?', [Uuid::fromString($course)->getBytes()], [ParameterType::BINARY]);
        $changed = $this->request('PATCH', "/api/workspaces/{$this->c->id()}/courses/$course/lessons/$lesson", $this->c->creator, ['body' => '<p>Pour souligner un texte, cliquez sur le bouton S.</p>']);
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        $this->index()->run();

        $after = array_column($this->chunks($course), 'id', 'kind');
        self::assertSame($before['course'], $after['course'], 'the presentation kept');
        self::assertNotSame($before['text'], $after['text']);
        self::assertSame(1, count($this->openAi->texts) - $paid, 'one fragment computed again');
        self::assertSame([], array_filter(array_column($this->chunks($course), 'body'), static fn(string $b): bool => str_contains($b, 'gras')), 'the old passage gone');
        self::assertSame('text', $this->index()->search($this->c->id(), [$course], 'souligner')[0]['kind']);
    }

    /** Another model reads everything again; until it is done, the words alone: two models never mix. */
    public function testAnotherModelReadsEverythingAgain(): void
    {
        $course = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->index()->run();
        self::assertNotNull($this->index()->meaning('gras'));
        self::assertSame(0, $this->index()->state()['to_read']);

        $this->connection()->executeStatement('DELETE FROM `option` WHERE `key` = ?', ['assistant']);
        $this->connection()->executeStatement(
            'INSERT INTO `option` (id, `key`, value, created_at) VALUES (UUID_TO_BIN(UUID()), ?, ?, NOW())',
            ['assistant', json_encode(['embedding_model' => 'text-embedding-3-large'])],
        );
        self::assertNull($this->index()->meaning('gras'), 'the words alone');
        self::assertSame(count($this->chunks($course)), $this->index()->state()['to_read']);

        $read = count($this->openAi->texts);
        $this->index()->run();
        self::assertSame($read + count($this->chunks($course)), count($this->openAi->texts));
        self::assertSame(0, $this->index()->state()['to_read']);
        self::assertNotNull($this->index()->meaning('gras'));
        self::assertSame(
            ['text-embedding-3-large'],
            $this->connection()->fetchFirstColumn('SELECT DISTINCT embedding_model FROM knowledge_chunk WHERE course_id = ?', [Uuid::fromString($course)->getBytes()], [ParameterType::BINARY]),
        );
    }

    public function testACourseBackToDraftOrDeletedLeavesTheIndex(): void
    {
        $drafted = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $deleted = $this->course($this->c, 'Souligner', 'Pour souligner un texte, cliquez sur le bouton S.');
        $this->index()->run();
        $qdrant = $this->service(Qdrant::class);
        $words = \Assistant\Application\Words::vector('texte bouton');
        self::assertNotSame([], $qdrant->search($this->c->id(), [$drafted, $deleted], null, $words, 10));

        $this->connection()->executeStatement("UPDATE course SET status = 'draft' WHERE id = ?", [Uuid::fromString($drafted)->getBytes()], [ParameterType::BINARY]);
        $this->connection()->executeStatement('DELETE FROM course WHERE id = ?', [Uuid::fromString($deleted)->getBytes()], [ParameterType::BINARY]);
        $this->index()->run();

        self::assertSame([], $qdrant->search($this->c->id(), [$drafted, $deleted], null, $words, 10), 'their points left the index');
        self::assertSame([], $this->chunks($drafted));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM knowledge_course WHERE course_id IN (?, ?)', [Uuid::fromString($drafted)->getBytes(), Uuid::fromString($deleted)->getBytes()], [ParameterType::BINARY, ParameterType::BINARY]));
    }

    public function testTheSuperAdminSeesItAndRebuildsIt(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();
        $course = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->index()->run();

        self::assertSame(401, $this->request('GET', '/admin/api/knowledge', $this->c->owner)->getStatusCode());
        self::assertSame(401, $this->request('POST', '/admin/api/knowledge/rebuild', $this->c->owner)->getStatusCode());
        $state = $this->json($this->request('GET', '/admin/api/knowledge', $root))['data'];
        self::assertTrue($state['reachable']);
        self::assertTrue($state['meaning']);
        self::assertSame(0, $state['waiting']);

        $rebuilt = $this->json($this->request('POST', '/admin/api/knowledge/rebuild', $root))['data'];
        self::assertGreaterThan(0, $rebuilt['waiting'], 'every fragment to push again');
        self::assertSame([], $this->index()->search($this->c->id(), [$course], 'bouton gras'), 'the index emptied');
        $paid = count($this->openAi->texts);
        $this->index()->run();
        self::assertSame($paid, count($this->openAi->texts), 'nothing computed again');
        self::assertSame('text', $this->index()->search($this->c->id(), [$course], 'bouton gras')[0]['kind'], 'back, from MySQL');
        self::assertNotSame([], $this->audited('assistant.index.rebuilt'));
    }

    private function index(): KnowledgeIndex
    {
        return $this->service(KnowledgeIndex::class);
    }

    private function openAiKey(string $key): void
    {
        $embeddings = $this->service(Embeddings::class);
        (new ReflectionProperty(Embeddings::class, 'http'))->setValue($embeddings, $this->openAi);
        (new ReflectionProperty(Embeddings::class, 'apiKey'))->setValue($embeddings, $key);
    }

    /** @return list<array<string,mixed>> the fragments of a course, in order, the ids as text */
    private function chunks(string $course): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, lesson_id, kind, label, body, start_ms, end_ms FROM knowledge_chunk WHERE course_id = ? ORDER BY position',
            [Uuid::fromString($course)->getBytes()],
            [ParameterType::BINARY],
        );

        return array_map(static fn(array $r): array => ['id' => Uuid::fromBytes($r['id'])->toString(), 'lesson' => $r['lesson_id'] === null ? null : Uuid::fromBytes($r['lesson_id'])->toString()] + $r, $rows);
    }

    /**
     * A course of one text lesson, and one more lesson if given; published unless said.
     *
     * @param array<string,mixed>|null $more
     */
    private function course(Company $company, string $title, string $text, ?array $more = null, bool $publish = true): string
    {
        $base = "/api/workspaces/{$company->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $company->creator, ['title' => $title]))['data'];
        $section = $course['sections'][0]['id'];
        if ($more !== null) {
            $added = $this->request('POST', "$base/courses/{$course['id']}/sections/$section/lessons", $company->creator, $more);
            self::assertContains($added->getStatusCode(), [200, 201], (string) $added->getBody());
        }
        $this->request('POST', "$base/courses/{$course['id']}/sections/$section/lessons", $company->creator, ['type' => 'text', 'title' => 'Lire', 'body' => "<p>$text</p>"]);
        if ($publish) {
            $done = $this->request('PATCH', "$base/courses/{$course['id']}", $company->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return $course['id'];
    }

    /** @param array<string,mixed> $lesson */
    private function lesson(Company $company, string $course, array $lesson): string
    {
        $base = "/api/workspaces/{$company->id()}/courses/$course";
        $section = $this->json($this->request('GET', $base, $company->creator))['data']['sections'][0]['id'];
        $added = $this->request('POST', "$base/sections/$section/lessons", $company->creator, $lesson);
        self::assertContains($added->getStatusCode(), [200, 201], (string) $added->getBody());
        $lessons = $this->json($this->request('GET', $base, $company->creator))['data']['sections'][0]['lessons'];

        return (string) end($lessons)['id'];
    }
}
