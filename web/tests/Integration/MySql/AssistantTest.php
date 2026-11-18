<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Assistant\Application\KnowledgeIndex;
use Assistant\Application\LearnerAssistant;
use Assistant\Infrastructure\Embeddings;
use Doctrine\DBAL\ParameterType;
use ReflectionProperty;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Tests\Support\FakeEmbeddingsClient;
use User\Domain\ValueObjects\Role;

/**
 * The assistant of the learners (lot 7, PR 2): a member asks; the courses they may read are searched, never another
 * company's nor a draft; Claude answers from the extracts and cites them, or says it does not know; each question is
 * kept with what it cost; the day has a limit; the questions mixing several courses take the stronger model.
 */
final class AssistantTest extends AgentTestCase
{
    private const BOLD = 'Pour mettre un texte en gras, sélectionnez-le puis cliquez sur le bouton G de la barre.';
    private const KEY = 'sk-ant-test';

    private static string $url;
    private static string $stateFile;
    /** @var resource */
    private static $server;

    private string $path;
    /** @var array{0: GuardedClientInterface, 1: ?string} */
    private array $realEmbeddings;
    /** @var array{0: string, 1: ?string} */
    private array $realRelay;

    public static function setUpBeforeClass(): void
    {
        self::$stateFile = (string) tempnam(sys_get_temp_dir(), 'claude');
        $port = 21000 + getmypid() % 1000;
        self::$url = 'http://127.0.0.1:' . $port;
        self::$server = proc_open(
            ['php', '-S', '127.0.0.1:' . $port, dirname(__DIR__, 2) . '/fake-claude.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['FAKE_CLAUDE_STATE' => self::$stateFile, 'PATH' => getenv('PATH')],
        );
        for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', $port) === false; $try++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        unlink(self::$stateFile);
    }

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(self::$stateFile, '{}');
        // The fake Claude listens on the loopback: allowed in development only.
        $_ENV['ENVIRONMENT'] = 'dev';
        $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE'] = '1';
        $this->path = "/api/workspaces/{$this->c->id()}/assistant/questions";
        $embeddings = $this->service(Embeddings::class);
        $this->realEmbeddings = [(new ReflectionProperty(Embeddings::class, 'http'))->getValue($embeddings), (new ReflectionProperty(Embeddings::class, 'apiKey'))->getValue($embeddings)];
        (new ReflectionProperty(Embeddings::class, 'http'))->setValue($embeddings, new FakeEmbeddingsClient());
        (new ReflectionProperty(Embeddings::class, 'apiKey'))->setValue($embeddings, 'test-key');
        $relay = $this->service(ClaudeRelay::class);
        $this->realRelay = [(new ReflectionProperty(ClaudeRelay::class, 'baseUrl'))->getValue($relay), (new ReflectionProperty(ClaudeRelay::class, 'apiKey'))->getValue($relay)];
        $this->relayTo(self::$url, self::KEY);
    }

    protected function tearDown(): void
    {
        $embeddings = $this->service(Embeddings::class);
        (new ReflectionProperty(Embeddings::class, 'http'))->setValue($embeddings, $this->realEmbeddings[0]);
        (new ReflectionProperty(Embeddings::class, 'apiKey'))->setValue($embeddings, $this->realEmbeddings[1]);
        $this->relayTo(...$this->realRelay);
        unset($_ENV['ENVIRONMENT'], $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE']);
        parent::tearDown();
    }

    public function testTheAnswerCitesItsSourcesAndIsKept(): void
    {
        $ours = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Sélectionnez le texte, puis cliquez sur le bouton G [2]. Rien de plus [9].');

        $asked = $this->request('POST', $this->path, $this->c->learner, ['question' => 'Comment mettre un texte en gras ?']);
        self::assertSame(201, $asked->getStatusCode(), (string) $asked->getBody());
        $question = $this->json($asked)['data'];
        self::assertSame('answered', $question['status']);
        self::assertSame('Sélectionnez le texte, puis cliquez sur le bouton G [1]. Rien de plus .', $question['answer'], 'renumbered, an unknown number dropped');
        self::assertCount(1, $question['sources']);
        self::assertSame($ours, $question['sources'][0]['course']);

        // What Claude was given: the prompt, the question, the extracts of our course only.
        $sent = $this->sentToClaude();
        self::assertCount(1, $sent);
        self::assertSame('claude-haiku-5-5', $sent[0]['model']);
        self::assertSame(['type' => 'disabled'], $sent[0]['thinking']);
        self::assertStringContainsString('INCONNU', $sent[0]['system']);
        self::assertStringContainsString(self::BOLD, $sent[0]['messages'][0]['content']);

        $row = $this->connection()->fetchAssociative('SELECT status, model, input_tokens, output_tokens, cost_micro_usd FROM learner_question WHERE id = ?', [Uuid::fromString($question['id'])->getBytes()], [ParameterType::BINARY]);
        self::assertSame(['answered', 'claude-haiku-5-5', 1000, 200], [$row['status'], $row['model'], (int) $row['input_tokens'], (int) $row['output_tokens']]);
        self::assertSame(200, (int) $row['cost_micro_usd'], '1000 × 0.10 + 200 × 0.50 micro-dollars');

        $history = $this->json($this->request('GET', $this->path, $this->c->learner));
        self::assertSame([$question['id']], array_column($history['data'], 'id'));
        self::assertSame(29, $history['left']);
        self::assertSame([], $this->json($this->request('GET', $this->path, $this->c->creator))['data'], 'one\'s own questions only');
    }

    public function testItSaysWhenItDoesNotKnowAndHoldsTheWordBack(): void
    {
        $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('INCONNU');
        $assistant = $this->service(LearnerAssistant::class);
        $courses = $assistant->readable($this->c->learner);
        $streamed = '';

        $question = $assistant->ask($this->c->workspace, $this->c->learner, $courses, 'Comment payer mes impôts ?', null, null, null, static function (string $text) use (&$streamed): void {
            $streamed .= $text;
        });
        self::assertSame(['unanswered', null, []], [$question['status'], $question['answer'], $question['sources']]);
        self::assertSame('', $streamed, 'the word never reaches the screen');

        $this->claudeSays('Cliquez sur G [1].');
        $question = $assistant->ask($this->c->workspace, $this->c->learner, $courses, 'Et le gras ?', null, null, null, static function (string $text) use (&$streamed): void {
            $streamed .= $text;
        });
        self::assertSame('Cliquez sur G [1].', $streamed, 'the answer, as written');
        self::assertSame('answered', $question['status']);

        // Nothing to read: nothing asked of Claude.
        $other = $this->company('autre');
        $before = count($this->sentToClaude());
        $nothing = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/assistant/questions", $other->learner, ['question' => 'Comment mettre en gras ?']))['data'];
        self::assertSame('unanswered', $nothing['status']);
        self::assertCount($before, $this->sentToClaude());
    }

    public function testTheAssistantReadsOnlyWhatThePersonMayRead(): void
    {
        $ours = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->course($this->c, 'Le brouillon', 'Le mot de passe du coffre-fort est caché sous le clavier du bureau.', false);
        $other = $this->company('autre');
        $theirs = $this->course($other, 'Chez eux', 'Pour mettre en gras chez nous, appuyez sur F12 dans le logiciel maison.');
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Appuyez sur F12 [1].');

        $this->json($this->request('POST', "/api/workspaces/{$other->id()}/assistant/questions", $other->learner, ['question' => 'Comment mettre en gras ? Et le mot de passe du coffre ?']));
        $extracts = $this->sentToClaude()[0]['messages'][0]['content'];
        self::assertStringContainsString('F12', $extracts);
        self::assertStringNotContainsString('bouton G', $extracts, 'never another company');
        self::assertStringNotContainsString('coffre-fort', $extracts, 'never a draft');

        // Their course, their lesson, their question: refused or ignored here.
        self::assertSame(404, $this->request('POST', $this->path, $this->c->learner, ['question' => 'Gras ?', 'course' => $theirs])->getStatusCode());
        $theirLesson = $this->lessonOf($other, $theirs);
        self::assertSame(404, $this->request('POST', $this->path, $this->c->learner, ['question' => 'Gras ?', 'course' => $ours, 'lesson' => $theirLesson])->getStatusCode());
        $theirQuestion = $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assistant/questions", $other->learner))['data'][0]['id'];
        $this->claudeSays('Cliquez sur G [1].');
        $mine = $this->request('POST', $this->path, $this->c->learner, ['question' => 'Et le gras ?', 'follows' => $theirQuestion]);
        self::assertSame(201, $mine->getStatusCode(), (string) $mine->getBody());
        self::assertCount(1, $this->sentToClaude()[1]['messages'], 'not their exchange');
        self::assertContains($this->request('GET', $this->path, $other->owner)->getStatusCode(), [403, 404], 'another company\'s route');
    }

    public function testTheLimitsAndTheRefusals(): void
    {
        $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Cliquez sur G [1].');

        foreach (['empty' => '  ', 'too long' => str_repeat('a', 1001), 'a list' => ['a']] as $case => $question) {
            self::assertSame(422, $this->request('POST', $this->path, $this->c->learner, ['question' => $question])->getStatusCode(), $case);
        }
        $this->connection()->insert('`option`', ['id' => Uuid::uuid7()->getBytes(), '`key`' => 'assistant', 'value' => json_encode(['daily_limit' => 2]), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')], ['id' => ParameterType::BINARY]);
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(201, $this->request('POST', $this->path, $this->c->learner, ['question' => "Le gras ? $i"])->getStatusCode());
        }
        $refused = $this->request('POST', $this->path, $this->c->learner, ['question' => 'Encore le gras ?']);
        self::assertSame([429, 'too_many_questions'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);
        self::assertSame(0, $this->json($this->request('GET', $this->path, $this->c->learner))['left']);
        self::assertSame(201, $this->request('POST', $this->path, $this->c->creator, ['question' => 'Le gras ?'])->getStatusCode(), 'a limit per person');

        $this->relayTo(self::$url, null);
        $off = $this->request('POST', $this->path, $this->c->owner, ['question' => 'Le gras ?']);
        self::assertSame([503, 'claude_unavailable'], [$off->getStatusCode(), $this->json($off)['code'] ?? null]);
        $this->relayTo(self::$url, self::KEY);

        // The company as the entity manager holds it now: the requests cleared it.
        $workspace = $this->scope()->global(fn() => $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->c->workspace->getId()));
        $workspace->removeSubscription();
        $this->em()->flush();
        $unpaid = $this->request('POST', $this->path, $this->c->owner, ['question' => 'Le gras ?']);
        self::assertSame([422, 'subscription_required'], [$unpaid->getStatusCode(), $this->json($unpaid)['code'] ?? null]);
    }

    public function testAQuestionMixingThreeCoursesTakesTheStrongerModel(): void
    {
        foreach (['Word', 'Excel', 'Outlook'] as $software) {
            $this->course($this->c, "Le gras dans $software", "Dans $software, pour mettre un texte en gras, cliquez sur le bouton G du ruban.");
        }
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Partout, le bouton G [1] [2] [3].');

        $question = $this->json($this->request('POST', $this->path, $this->c->learner, ['question' => 'Comment mettre en gras dans Word, Excel et Outlook ?']))['data'];
        self::assertSame('claude-sonnet-5-5', $this->sentToClaude()[0]['model']);
        self::assertSame(['type' => 'between_tools'], $this->sentToClaude()[0]['thinking']);
        self::assertCount(3, $question['sources']);
    }

    public function testTheSuperAdminSetsTheModelsAndTheLimit(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();
        foreach (['a model of another kind' => ['model' => 'gpt-5'], 'a limit of 0' => ['daily_limit' => 0], 'too many' => ['daily_limit' => 501], 'not a number' => ['daily_limit' => 'trente']] as $case => $set) {
            self::assertSame(422, $this->request('POST', '/admin/api/options', $root, ['assistant' => $set])->getStatusCode(), $case);
        }
        self::assertSame(204, $this->request('POST', '/admin/api/options', $root, ['assistant' => ['model' => 'claude-sonnet-5-5', 'model_complex' => 'claude-opus-5-5', 'daily_limit' => '12']])->getStatusCode());
        self::assertSame(['model' => 'claude-sonnet-5-5', 'model_complex' => 'claude-opus-5-5', 'daily_limit' => 12], $this->service(LearnerAssistant::class)->settings());
    }

    private function claudeSays(string $text): void
    {
        $state = json_decode((string) file_get_contents(self::$stateFile), true) ?: [];
        $state['answer'] = ['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]];
        file_put_contents(self::$stateFile, json_encode($state));
    }

    /** @return list<array<string,mixed>> the bodies of the questions put to Claude */
    private function sentToClaude(): array
    {
        $requests = (json_decode((string) file_get_contents(self::$stateFile), true) ?: [])['requests'] ?? [];

        return array_values(array_map(static fn(array $r): array => json_decode($r['body'], true), $requests));
    }

    private function relayTo(string $url, ?string $key): void
    {
        $relay = $this->service(ClaudeRelay::class);
        (new ReflectionProperty(ClaudeRelay::class, 'baseUrl'))->setValue($relay, $url);
        (new ReflectionProperty(ClaudeRelay::class, 'apiKey'))->setValue($relay, $key);
    }

    /** A course of one text lesson, published unless said. */
    private function course(Company $company, string $title, string $text, bool $publish = true): string
    {
        $base = "/api/workspaces/{$company->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $company->creator, ['title' => $title]))['data'];
        $this->request('POST', "$base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $company->creator, ['type' => 'text', 'title' => 'Lire', 'body' => "<p>$text</p>"]);
        if ($publish) {
            $done = $this->request('PATCH', "$base/courses/{$course['id']}", $company->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return $course['id'];
    }

    private function lessonOf(Company $company, string $course): string
    {
        return $this->json($this->request('GET', "/api/workspaces/{$company->id()}/courses/$course", $company->creator))['data']['sections'][0]['lessons'][0]['id'];
    }
}
