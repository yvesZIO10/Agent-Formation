<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Assistant\Infrastructure\Embeddings;
use ReflectionProperty;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Tests\Support\FakeEmbeddingsClient;

/**
 * The assistant of the learners played (lot 7): Claude answers from a local fake server, OpenAI gives the meaning of
 * the texts from their words; courses of one text lesson are made and published.
 */
abstract class AssistantTestCase extends AgentTestCase
{
    protected const BOLD = 'Pour mettre un texte en gras, sélectionnez-le puis cliquez sur le bouton G de la barre.';
    protected const KEY = 'sk-ant-test';

    protected static string $url;
    protected static string $stateFile;
    /** @var resource */
    private static $server;

    protected string $path;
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

    protected function claudeSays(string $text): void
    {
        $state = json_decode((string) file_get_contents(self::$stateFile), true) ?: [];
        $state['answer'] = ['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]];
        file_put_contents(self::$stateFile, json_encode($state));
    }

    /** @return list<array<string,mixed>> the bodies of the questions put to Claude */
    protected function sentToClaude(): array
    {
        $requests = (json_decode((string) file_get_contents(self::$stateFile), true) ?: [])['requests'] ?? [];

        return array_values(array_map(static fn(array $r): array => json_decode($r['body'], true), $requests));
    }

    protected function relayTo(string $url, ?string $key): void
    {
        $relay = $this->service(ClaudeRelay::class);
        (new ReflectionProperty(ClaudeRelay::class, 'baseUrl'))->setValue($relay, $url);
        (new ReflectionProperty(ClaudeRelay::class, 'apiKey'))->setValue($relay, $key);
    }

    /** A course of one text lesson, published unless said. */
    protected function course(Company $company, string $title, string $text, bool $publish = true): string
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

    protected function lessonOf(Company $company, string $course): string
    {
        return $this->json($this->request('GET', "/api/workspaces/{$company->id()}/courses/$course", $company->creator))['data']['sections'][0]['lessons'][0]['id'];
    }
}
