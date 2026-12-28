<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Domain\Entities\AiModelEntity;
use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\AfterResponse;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;

/** The thread of a creator, against a fake provider that streams (tests/fake-claude.php) and two fake tools. */
abstract class ConversationTestCase extends HttpTestCase
{
    protected const KEY = 'sk-ant-only-for-the-fake-server';
    protected const OPENROUTER_KEY = 'sk-or-only-for-the-fake-server';

    /** @var resource|null */
    protected static $server = null;
    protected static string $stateFile = '';
    protected static string $url = '';

    protected Company $a;

    protected string $base;

    /** @var list<array<string,mixed>> What the fake tools received. */
    protected array $calls = [];

    /** @var array<string,ConversationTool> */
    private array $realTools = [];

    public static function setUpBeforeClass(): void
    {
        self::$stateFile = (string) tempnam(sys_get_temp_dir(), 'claude');
        $port = 20000 + getmypid() % 1000;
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
        // The provider that fails is asked again at once.
        ConversationTurns::$patience = 0.0;
        $_ENV['ENVIRONMENT'] = 'dev';
        $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE'] = '1';
        // The audit trail reads its keyring on first use.
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = json_encode(['1' => base64_encode(str_repeat('k', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';
        $this->relayTo(self::$url, self::KEY);

        $this->a = $this->company('alpha');
        $this->base = "/api/workspaces/{$this->a->id()}/conversations";
        $toolbox = $this->service(ConversationToolbox::class);
        // The real tools come back after: the other suites use them.
        $this->realTools = (new ReflectionProperty(ConversationToolbox::class, 'tools'))->getValue($toolbox);
        $toolbox->register($this->tool('start_recording'));
        $toolbox->register($this->tool('get_job_status'));
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(ConversationToolbox::class, 'tools'))->setValue($this->service(ConversationToolbox::class), $this->realTools);
        $this->relayTo('https://api.anthropic.com', null);
        unset($_ENV['ENVIRONMENT'], $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE'], $_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        ConversationTurns::$patience = 1.0;
        parent::tearDown();
    }

    protected function thread(): string
    {
        $created = $this->request('POST', $this->base, $this->a->creator, []);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());

        return $this->json($created)['id'];
    }

    /** A file dropped in the composer of a thread. */
    protected function drop(string $thread, string $name, string $contents): string
    {
        $response = $this->request('POST', "$this->base/$thread/files", $this->a->creator, [], [], ['file' => $this->upload($name, $contents)]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['id'];
    }

    protected function upload(string $name, string $contents): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream($contents), strlen($contents), UPLOAD_ERR_OK, $name);
    }

    /** @param list<string> $files */
    protected function say(string $id, string $text, array $files = []): \Psr\Http\Message\ResponseInterface
    {
        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => $text] + ($files === [] ? [] : ['files' => $files]));
        self::assertSame(202, $sent->getStatusCode(), (string) $sent->getBody());
        $this->service(AfterResponse::class)->run();

        return $sent;
    }

    /**
     * @param array<string,string> $headers
     * @return list<array{seq:int,type:string,data:array<string,mixed>}>
     */
    protected function events(string $id, array $headers = []): array
    {
        $response = $this->request('GET', "$this->base/$id/events?wait=0", $this->a->creator, [], $headers);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/event-stream', $response->getHeaderLine('Content-Type'));

        $events = [];
        foreach (array_filter(explode("\n\n", (string) $response->getBody())) as $frame) {
            preg_match('/^id: (\d+)\nevent: ([\w-]+)\ndata: (.*)$/s', $frame, $m);
            $events[] = ['seq' => (int) $m[1], 'type' => $m[2], 'data' => json_decode($m[3], true)];
        }

        return $events;
    }

    /** @param list<array{seq:int,type:string,data:array<string,mixed>}> $events */
    protected function streamedText(array $events): string
    {
        return implode('', array_map(
            static fn(array $e): string => $e['data']['text'],
            array_values(array_filter($events, static fn(array $e): bool => $e['type'] === 'text-delta')),
        ));
    }

    /**
     * @param list<array{seq:int,type:string,data:array<string,mixed>}> $events
     * @return array<string,mixed>
     */
    protected function only(array $events, string $type): array
    {
        $found = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === $type));
        self::assertCount(1, $found, $type);

        return $found[0]['data'];
    }

    /** @param array<string,mixed> $result */
    protected function tool(string $name, array $result = ['ok' => true]): ConversationTool
    {
        $calls = &$this->calls;

        return new class ($name, $calls, $result) implements ConversationTool {
            /**
             * @param list<array<string,mixed>> $calls
             * @param array<string,mixed> $result
             */
            public function __construct(private string $name, private array &$calls, private array $result)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function definition(): array
            {
                return ['name' => $this->name, 'description' => 'Outil de test', 'input_schema' => ['type' => 'object']];
            }

            public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
            {
                $this->calls[] = ['name' => $this->name, 'input' => $input];

                return $this->result;
            }
        };
    }

    /** A model of OpenRouter able to converse, added by the administrator, offered to every plan. */
    /** What the back office sets for the chat of the creators. */
    protected function creatorChat(?string $model, ?string $effort = null): void
    {
        $this->connection()->executeStatement('DELETE FROM `option` WHERE `key` = ?', ['ai']);
        $this->connection()->executeStatement(
            'INSERT INTO `option` (id, `key`, value, created_at) VALUES (UUID_TO_BIN(UUID()), ?, ?, NOW())',
            ['ai', json_encode(['creator_model' => $model, 'creator_effort' => $effort])],
        );
    }

    protected function openRouterModel(int $context = 200_000): AiModelEntity
    {
        $model = new AiModelEntity('openrouter', 'openai/gpt-test', 'llm', 'GPT Test', [
            'id' => 'openai/gpt-test', 'name' => 'GPT Test', 'type' => 'llm', 'tools' => true, 'messages_api' => true, 'context' => $context,
            'reasoning' => ['supported_efforts' => ['low', 'medium', 'high'], 'default_effort' => 'medium'],
            // As much as the model the tests speak to by default.
            'prices' => ['prompt' => '0.000002', 'completion' => '0.00001'],
        ]);
        $model->configure(null, null, true, null, null, 100);
        $this->em()->persist($model);
        $this->em()->flush();

        return $model;
    }

    /** @return array<string,mixed> */
    protected function text(string $text): array
    {
        return $this->answer([['type' => 'text', 'text' => $text]], 'end_turn');
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    protected function toolUse(string $id, string $name, array $input): array
    {
        return $this->answer([
            ['type' => 'text', 'text' => 'Je prépare cela.'],
            ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input],
        ], 'tool_use');
    }

    /**
     * @param list<array<string,mixed>> $content
     * @return array<string,mixed>
     */
    protected function answer(array $content, string $stop): array
    {
        return [
            'id' => 'msg_fake',
            'type' => 'message',
            'role' => 'assistant',
            'content' => $content,
            'stop_reason' => $stop,
            'usage' => ['input_tokens' => 500, 'output_tokens' => 50],
        ];
    }

    /** @param list<array<string,mixed>> $answers */
    protected function answers(array $answers): void
    {
        $this->world(['answers' => $answers]);
    }

    /** @param array<string,mixed> $changes */
    protected function world(array $changes): void
    {
        file_put_contents(self::$stateFile, json_encode(array_replace(
            json_decode((string) file_get_contents(self::$stateFile), true) ?: [],
            $changes,
        )));
    }

    /** @return list<array<string,mixed>> Every request, the short ones aside included. */
    protected function received(): array
    {
        return (json_decode((string) file_get_contents(self::$stateFile), true) ?: [])['requests'] ?? [];
    }

    /** @return array<string,array{name:string,contents:string,seconds?:int}> The files the provider holds, by id. */
    protected function held(): array
    {
        return (json_decode((string) file_get_contents(self::$stateFile), true) ?: [])['files'] ?? [];
    }

    /** @return list<array<string,mixed>> The turns of Claude only: streamed requests. */
    protected function streamed(): array
    {
        return array_values(array_filter(
            $this->received(),
            static fn(array $r): bool => (json_decode($r['body'], true)['stream'] ?? false) === true,
        ));
    }

    protected function relayTo(string $url, ?string $key): void
    {
        $relay = $this->service(ClaudeRelay::class);
        (new ReflectionProperty(ClaudeRelay::class, 'baseUrl'))->setValue($relay, $url);
        (new ReflectionProperty(ClaudeRelay::class, 'apiKey'))->setValue($relay, $key);
        (new ReflectionProperty(ClaudeRelay::class, 'openRouterUrl'))->setValue($relay, $url);
        (new ReflectionProperty(ClaudeRelay::class, 'openRouterKey'))->setValue($relay, self::OPENROUTER_KEY);
    }
}
