<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\RunUsage;
use Agent\Infrastructure\ClaudeRelay;
use Option\Application\OptionSecretPolicy;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use Option\Infrastructure\Security\OptionSecretCipher;
use Option\Infrastructure\Security\OptionStorageCodec;
use Presentation\RequestHandlers\Agent\ClaudeMessagesRequestHandler;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;

/**
 * The real relay, the real guarded client, over real HTTP, against
 * tests/fake-claude.php. The relay is shared by the whole process: the address
 * and the key are set here and put back after each test, so that no other test
 * can reach anything but a refusal, and this one nothing but the fake server.
 */
final class ClaudeRelayTest extends AgentTestCase
{
    private const KEY = 'sk-ant-only-for-the-fake-server';
    private const MARKER = 'SCREEN-CONTENT-THAT-MUST-NOT-STAY';

    /** @var resource|null */
    private static $server = null;
    private static string $stateFile = '';
    private static string $url = '';
    private static int $port = 0;

    private string $token;
    private string $run;

    public static function setUpBeforeClass(): void
    {
        self::$stateFile = (string) tempnam(sys_get_temp_dir(), 'claude');
        self::$port = 19000 + getmypid() % 1000;
        self::$url = 'http://127.0.0.1:' . self::$port;
        self::$server = proc_open(
            ['php', '-S', '127.0.0.1:' . self::$port, dirname(__DIR__, 2) . '/fake-claude.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['FAKE_CLAUDE_STATE' => self::$stateFile, 'PATH' => getenv('PATH')],
        );

        for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', self::$port) === false; $try++) {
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

        // What lets AddressGuard reach a local server: dev, and said so.
        $_ENV['ENVIRONMENT'] = 'dev';
        $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE'] = '1';
        $this->relayTo(self::$url, self::KEY);

        $this->token = $this->paired()['token'];
        $this->run = $this->startRun($this->token);
    }

    protected function tearDown(): void
    {
        $this->relayTo('https://api.anthropic.com', null);
        unset($_ENV['ENVIRONMENT'], $_ENV['MCP_CONNECTIONS_ALLOW_PRIVATE']);
        parent::tearDown();
    }

    private function relayTo(string $url, ?string $key): void
    {
        $relay = $this->service(ClaudeRelay::class);
        (new ReflectionProperty(ClaudeRelay::class, 'baseUrl'))->setValue($relay, $url);
        (new ReflectionProperty(ClaudeRelay::class, 'apiKey'))->setValue($relay, $key);
    }

    /** @param array<string,mixed> $changes */
    private function world(array $changes): void
    {
        file_put_contents(self::$stateFile, json_encode(array_replace(
            json_decode((string) file_get_contents(self::$stateFile), true) ?: [],
            $changes,
        )));
    }

    /** @return list<array<string,mixed>> */
    private function received(): array
    {
        return (json_decode((string) file_get_contents(self::$stateFile), true) ?: [])['requests'] ?? [];
    }

    /** @return array<string,mixed> */
    private function messages(string $model = 'claude-haiku-5-5'): array
    {
        return [
            'model' => $model,
            'max_tokens' => 100,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode(self::MARKER)]],
                ['type' => 'text', 'text' => self::MARKER],
            ]]],
        ];
    }

    /** @param array<string,mixed>|null $body */
    private function relay(?array $body = null, array $headers = []): ResponseInterface
    {
        return $this->request(
            'POST',
            "/api/agent/runs/{$this->run}/claude/messages",
            null,
            $body ?? $this->messages(),
            ['Authorization' => "Bearer {$this->token}", ...$headers],
        );
    }

    private function assertNothingCharged(): void
    {
        $row = $this->runRow($this->run);
        self::assertSame(
            [0, 0, 0, 0, 0],
            array_map('intval', [$row['input_tokens'], $row['output_tokens'], $row['cache_read_tokens'], $row['cache_write_tokens'], $row['cost_micro_usd']]),
        );
    }

    public function testStoppedAWorkstationGetsNoMoreAnswers(): void
    {
        $this->connection()->executeStatement('UPDATE workspace SET agent_stopped_at = NOW()');

        $response = $this->relay();

        self::assertSame([423, 'agent_stopped'], [$response->getStatusCode(), $this->json($response)['code']]);
        self::assertSame([], $this->received());
        $this->assertNothingCharged();
    }

    public function testARequestGoesThroughWithThePlatformKeyAndItsCostIsKept(): void
    {
        $body = $this->messages();

        $response = $this->relay($body);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('Bonjour', $this->json($response)['content'][0]['text']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        [$received] = $this->received();
        self::assertSame('/v1/messages', $received['path']);
        self::assertSame(self::KEY, $received['api_key']);
        self::assertSame('2026-10-21', $received['version']);
        self::assertSame(json_encode($body), $received['body']);

        $row = $this->runRow($this->run);
        self::assertSame(1000, (int) $row['input_tokens']);
        self::assertSame(200, (int) $row['output_tokens']);
        self::assertSame(100, (int) $row['cache_read_tokens']);
        // Haiku 5.5: 1000 x 0.10 + 200 x 0.50 + 100 x 0.01 micro-dollars.
        self::assertSame(201, (int) $row['cost_micro_usd']);
        self::assertSame(['success'], $this->audited('agent.relay'));
    }

    /** The agent asks for its part; the back office says who plays it, and the run is charged at that price. */
    public function testTheBackOfficeSaysWhichModelAnswersAWorkstation(): void
    {
        $this->connection()->executeStatement('DELETE FROM `option` WHERE `key` = ?', ['ai']);
        $this->connection()->executeStatement(
            'INSERT INTO `option` (id, `key`, value, created_at) VALUES (UUID_TO_BIN(UUID()), ?, ?, NOW())',
            ['ai', json_encode(['capture_model' => 'claude-opus-5-5', 'capture_effort' => 'high'])],
        );
        $asked = $this->messages('claude-sonnet-5-5') + ['output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => ['type' => 'object', 'properties' => new \stdClass()]]]];

        self::assertSame(200, $this->relay($asked)->getStatusCode());

        $sent = json_decode($this->received()[0]['body']);
        self::assertSame('claude-opus-5-5', $sent->model);
        self::assertEquals(new \stdClass(), $sent->output_config->format->schema->properties, 'the rest goes as it came');
        self::assertSame(json_encode($asked['messages']), json_encode($sent->messages));
        // Opus 5.5: 1000 x 4 + 200 x 20 + 100 x 0.20 micro-dollars.
        self::assertSame(8020, (int) $this->runRow($this->run)['cost_micro_usd']);
    }

    public function testCallsAddUpOnTheRun(): void
    {
        $this->relay();
        $this->relay($this->messages('claude-sonnet-5-5'));

        // Sonnet 5.5: 1000 x 2 + 200 x 10 + 100 x 0.10 micro-dollars.
        self::assertSame(201 + 4010, (int) $this->runRow($this->run)['cost_micro_usd']);
        self::assertSame(2000, (int) $this->runRow($this->run)['input_tokens']);
    }

    public function testCostsAreIntegersRoundedUp(): void
    {
        $tokens = ['input' => 1, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];

        self::assertSame(1, RunUsage::costMicroUsd('claude-haiku-5-5', $tokens));
        self::assertSame(2, RunUsage::costMicroUsd('claude-sonnet-5-5', $tokens));
        self::assertSame(
            50_001,
            RunUsage::costMicroUsd('claude-haiku-5-5', ['input' => 100_001, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0]),
            'Haiku costs five times more above 100 000 tokens of prompt.',
        );
    }

    /** @dataProvider refusedModels */
    public function testOnlyTheTwoModelsPass(mixed $model): void
    {
        $response = $this->relay(['model' => $model] + $this->messages());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('model_not_allowed', $this->json($response)['code']);
        self::assertSame([], $this->received());
    }

    /** @return iterable<string,array{mixed}> */
    public static function refusedModels(): iterable
    {
        yield 'opus' => ['claude-opus-5-5'];
        yield 'fable' => ['claude-fable-5-1'];
        yield 'a dated name' => ['claude-haiku-5-5-20260401'];
        yield 'not a text' => [['claude-haiku-5-5']];
    }

    public function testStreamingIsRefused(): void
    {
        $response = $this->relay(['stream' => true] + $this->messages());

        self::assertSame('stream_not_supported', $this->json($response)['code']);
        self::assertSame([], $this->received());
    }

    public function testNoSubscriptionNoCall(): void
    {
        $this->connection()->executeStatement('UPDATE workspace SET subscription_id = NULL');

        $response = $this->relay();

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('subscription_required', $this->json($response)['code']);
        self::assertSame([], $this->received());
        $this->assertNothingCharged();
    }

    public function testAFinishedRunMakesNoCall(): void
    {
        $this->agent('PATCH', "/api/agent/runs/{$this->run}", $this->token, ['status' => 'failed']);

        $response = $this->relay();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame([], $this->received());
    }

    public function testATooLargeBodyIsRefusedBeforeBeingRead(): void
    {
        $declared = $this->relay(headers: ['Content-Length' => (string) (ClaudeMessagesRequestHandler::MAX_BODY_BYTES + 1)]);
        $sent = $this->relay(['padding' => str_repeat('x', ClaudeMessagesRequestHandler::MAX_BODY_BYTES + 1)] + $this->messages());

        self::assertSame(413, $declared->getStatusCode());
        self::assertSame(413, $sent->getStatusCode());
        self::assertSame('body_too_large', $this->json($sent)['code']);
        self::assertSame([], $this->received());
    }

    public function testAMalformedBodyIsRefused(): void
    {
        self::assertSame(400, $this->relay(['model' => 'claude-haiku-5-5'])->getStatusCode());
        self::assertSame([], $this->received());
    }

    /** @dataProvider ourFailures */
    public function testAFailureOnOurSideChargesNothing(int $status): void
    {
        $this->world(['status' => $status, 'answer' => ['type' => 'error', 'error' => ['type' => 'x', 'message' => self::KEY]]]);

        $response = $this->relay();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('service_unavailable', $this->json($response)['code'], 'no supplier named in the code (#322)');
        self::assertStringNotContainsString(self::KEY, (string) $response->getBody());
        $this->assertNothingCharged();
        self::assertSame(['failure'], $this->audited('agent.relay'));
    }

    /** @return iterable<string,array{int}> */
    public static function ourFailures(): iterable
    {
        yield 'a key refused' => [401];
        yield 'no access' => [403];
        yield 'our rate limit' => [429];
        yield 'an outage' => [500];
        yield 'overloaded' => [529];
    }

    public function testASuccessWithoutUsageChargesNothing(): void
    {
        $this->world(['answer' => ['type' => 'message']]);

        self::assertSame(503, $this->relay()->getStatusCode());
        $this->assertNothingCharged();
    }

    public function testAMissingKeyMakesNoCall(): void
    {
        $this->relayTo(self::$url, null);

        self::assertSame(503, $this->relay()->getStatusCode());
        self::assertSame([], $this->received());
        $this->assertNothingCharged();
    }

    public function testAnUnreachableServerChargesNothing(): void
    {
        $this->relayTo('http://127.0.0.1:9', self::KEY);

        self::assertSame(503, $this->relay()->getStatusCode());
        $this->assertNothingCharged();
    }

    public function testARequestAnthropicRefusesIsToldToTheAgent(): void
    {
        $this->world(['status' => 400, 'answer' => ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Bad']]]);

        $response = $this->relay();

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_request_error', $this->json($response)['error']['type']);
        $this->assertNothingCharged();
    }

    public function testTheKeyDoesNotFollowARedirectToAnotherOrigin(): void
    {
        $this->world(['status' => 307, 'location' => 'http://localhost:' . self::$port . '/ailleurs']);

        self::assertSame(200, $this->relay()->getStatusCode());

        [$first, $second] = $this->received();
        self::assertSame(self::KEY, $first['api_key']);
        self::assertSame('/ailleurs', $second['path']);
        self::assertSame('', $second['api_key']);
    }

    /** Success and every kind of failure, then a look at all that was written. */
    public function testNoBodyStaysAnywhere(): void
    {
        $logs = (string) $this->service('config.dirs.log');
        $encoded = base64_encode(self::MARKER);

        $this->relay();
        $this->world(['status' => 500, 'answer' => ['echo' => self::MARKER]]);
        $this->relay();
        $this->world(['status' => 400, 'answer' => ['echo' => self::MARKER]]);
        $this->relay();
        $this->relay(['model' => 'claude-opus-5-5'] + $this->messages());
        $this->relayTo('http://127.0.0.1:9', self::KEY);
        $this->relay();
        $this->relayTo(self::$url, null);
        $this->relay();

        self::assertNotSame([], $this->audited('agent.relay'));

        foreach (glob($logs . '/*') ?: [] as $file) {
            if (is_file($file)) {
                $content = (string) file_get_contents($file);
                self::assertStringNotContainsString(self::MARKER, $content, $file);
                self::assertStringNotContainsString($encoded, $content, $file);
            }
        }

        foreach (['security_audit_log', 'agent_run', 'training_request', 'workstation', 'option'] as $table) {
            $rows = json_encode($this->connection()->fetchAllAssociative(
                'SELECT * FROM `' . $table . '`',
            ), JSON_INVALID_UTF8_SUBSTITUTE);
            self::assertStringNotContainsString(self::MARKER, $rows, $table);
            self::assertStringNotContainsString($encoded, $rows, $table);
        }

        $tmp = glob(sys_get_temp_dir() . '/*') ?: [];
        foreach ($tmp as $file) {
            if (is_file($file) && $file !== self::$stateFile) {
                self::assertStringNotContainsString(self::MARKER, (string) file_get_contents($file), $file);
            }
        }
    }

    /** Nginx and PHP each move a large body to a file: neither may reach a disk. */
    public function testTheServerKeepsScreenshotsInMemory(): void
    {
        $root = dirname(__DIR__, 3);
        $nginx = (string) file_get_contents($root . '/docker/nginx.conf');
        $compose = (string) file_get_contents($root . '/docker-compose.yml');

        self::assertStringContainsString('client_body_buffer_size 31M;', $nginx);
        self::assertStringContainsString('fastcgi_max_temp_file_size 0;', $nginx);
        self::assertMatchesRegularExpression('/tmpfs:\s+- \/tmp:/', $compose);
    }

    public function testTheKeyOptionIsASecret(): void
    {
        self::assertTrue($this->service(OptionSecretPolicy::class)->isSecretPath(['option', 'anthropic', 'api_key']));

        $stored = $this->service(OptionStorageCodec::class)->encode(
            new Key('anthropic'),
            new Value(json_encode(['api_key' => self::KEY])),
        );

        self::assertTrue($this->service(OptionSecretCipher::class)->isEnvelope($stored->value));
        self::assertStringNotContainsString(self::KEY, $stored->value);
    }
}
