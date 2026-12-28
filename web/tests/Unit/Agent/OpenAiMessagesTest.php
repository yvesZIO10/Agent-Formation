<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Infrastructure\ClaudeRelay;
use Conversation\Infrastructure\AnswerInterrupted;
use Conversation\Infrastructure\ClaudeStreamReader;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\TextResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeGuardedClient;

/** A chat on a GPT model, through the relay: the events are those the real API sent on 28/12/2026. */
final class OpenAiMessagesTest extends TestCase
{
    private static function relay(FakeGuardedClient $http): ClaudeRelay
    {
        return new ClaudeRelay($http, new RequestFactory(), new StreamFactory(), openAiKey: 'only-for-this-test');
    }

    private static function reader(string &$said, string &$thought): ClaudeStreamReader
    {
        return new ClaudeStreamReader(
            static function (string $text) use (&$said): void {
                $said .= $text;
            },
            onThinking: static function (string $text) use (&$thought): void {
                $thought .= $text;
            },
        );
    }

    /** @param list<array<string,mixed>> $events */
    private static function sse(array $events): TextResponse
    {
        return new TextResponse(implode('', array_map(static fn(array $e): string => "event: {$e['type']}\ndata: " . json_encode($e) . "\n\n", $events)));
    }

    public function testAnAnswerThatThinksSpeaksAndCallsAToolGoesThereAndBack(): void
    {
        $http = new FakeGuardedClient([self::sse([
            ['type' => 'response.created', 'response' => ['usage' => null]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'half']],
            ['type' => 'response.reasoning_summary_part.added', 'output_index' => 0, 'summary_index' => 0],
            ['type' => 'response.reasoning_summary_text.delta', 'output_index' => 0, 'summary_index' => 0, 'delta' => 'Haïti,'],
            ['type' => 'response.reasoning_summary_text.delta', 'output_index' => 0, 'summary_index' => 0, 'delta' => ' donc Port-au-Prince.'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'sealed']],
            ['type' => 'response.output_item.added', 'output_index' => 1, 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.content_part.added', 'output_index' => 1, 'content_index' => 0, 'part' => ['type' => 'output_text', 'text' => '']],
            ['type' => 'response.output_text.delta', 'output_index' => 1, 'content_index' => 0, 'delta' => 'Je regarde.'],
            ['type' => 'response.content_part.done', 'output_index' => 1, 'content_index' => 0],
            ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => ['type' => 'message', 'id' => 'msg_1']],
            ['type' => 'response.output_item.added', 'output_index' => 2, 'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'meteo', 'arguments' => '']],
            ['type' => 'response.function_call_arguments.delta', 'output_index' => 2, 'delta' => '{"ville":'],
            ['type' => 'response.function_call_arguments.delta', 'output_index' => 2, 'delta' => '"Port-au-Prince"}'],
            ['type' => 'response.output_item.done', 'output_index' => 2, 'item' => ['type' => 'function_call', 'id' => 'fc_1']],
            ['type' => 'response.completed', 'response' => ['status' => 'completed', 'usage' => ['input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 600, 'cache_write_tokens' => 100], 'output_tokens' => 68]]],
        ]), self::sse([])]);
        $relay = self::relay($http);
        $ask = [
            'model' => 'gpt-6-luna', 'max_tokens' => 32000, 'stream' => true, 'system' => 'Tu aides.', 'session_id' => 'fil', 'provider' => ['data_collection' => 'deny'],
            'output_config' => ['effort' => 'xhigh'],
            'tools' => [['name' => 'meteo', 'description' => 'Le temps', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]]],
            'messages' => [['role' => 'user', 'content' => 'Quel temps ?']],
        ];

        $said = $thought = '';
        $reader = self::reader($said, $thought);
        $reader->read($relay->stream(json_encode($ask), 'openai')->chunks());

        self::assertSame(['Je regarde.', 'Haïti, donc Port-au-Prince.', 'tool_use'], [$said, $thought, $reader->stopReason()]);
        self::assertSame([1000, 68], [$reader->inputTokens(), $reader->outputTokens()]);
        [, , $call] = $blocks = $reader->blocks();
        self::assertSame(['call_1', 'meteo', ['ville' => 'Port-au-Prince']], [$call['id'], $call['name'], $call['input']]);

        $sent = (string) $http->requests[0]->getBody();
        self::assertSame('https://api.openai.com/v1/responses', (string) $http->requests[0]->getUri());
        self::assertStringContainsString('"properties":{}', $sent, 'an empty schema stays an object');
        $sent = json_decode($sent, true);
        self::assertSame(['effort' => 'xhigh', 'summary' => 'auto'], $sent['reasoning']);
        self::assertSame([false, 32000, 'Tu aides.', 'fil'], [$sent['store'], $sent['max_output_tokens'], $sent['instructions'], $sent['prompt_cache_key']]);
        self::assertArrayNotHasKey('provider', $sent);

        // The thread goes back whole, its reasoning sealed as it came, and that of Claude stays behind.
        $ask['messages'][] = ['role' => 'assistant', 'content' => [['type' => 'thinking', 'thinking' => 'x', 'signature' => 'claude'], ...$blocks]];
        $ask['messages'][] = ['role' => 'user', 'content' => [
            ['type' => 'tool_result', 'tool_use_id' => 'call_1', 'content' => [['type' => 'text', 'text' => '31 °C'], ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AAAA']]]],
            ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => 'BBBB']],
            ['type' => 'text', 'text' => 'Et demain ?'],
        ]];
        $relay->stream(json_encode($ask), 'openai')->body();
        self::assertSame([
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Quel temps ?']]],
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'sealed'],
            ['role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Je regarde.']], 'phase' => 'commentary'],
            ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'meteo', 'arguments' => '{"ville":"Port-au-Prince"}'],
            ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => [['type' => 'input_text', 'text' => '31 °C'], ['type' => 'input_image', 'image_url' => 'data:image/png;base64,AAAA']]],
            ['role' => 'user', 'content' => [['type' => 'input_file', 'filename' => 'document.pdf', 'file_data' => 'data:application/pdf;base64,BBBB'], ['type' => 'input_text', 'text' => 'Et demain ?']]],
        ], json_decode((string) $http->requests[1]->getBody(), true)['input']);
    }

    public function testAWholeAnswerIsReadTheSameWay(): void
    {
        $http = new FakeGuardedClient([new JsonResponse([
            'id' => 'resp_1', 'status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'model' => 'gpt-6-luna',
            'output' => [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [['type' => 'summary_text', 'text' => 'Bon.']]], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Un titre']]]],
            'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
        ])]);

        $answer = json_decode((string) self::relay($http)->send('{"model":"gpt-6-luna","max_tokens":5,"messages":[]}', [], 'openai')->getBody(), true);

        self::assertSame([['type' => 'thinking', 'thinking' => 'Bon.', 'signature' => ''], ['type' => 'text', 'text' => 'Un titre']], $answer['content']);
        self::assertSame(['max_tokens', 20, 5], [$answer['stop_reason'], $answer['usage']['input_tokens'], $answer['usage']['output_tokens']]);
        self::assertArrayNotHasKey('reasoning', json_decode((string) $http->requests[0]->getBody(), true));
    }

    public function testATroubleOfItsOwnIsWorthAnotherTry(): void
    {
        $relay = self::relay(new FakeGuardedClient([self::sse([['type' => 'response.failed', 'response' => ['error' => ['code' => 'server_error', 'message' => 'Panne']]]])]));
        $said = $thought = '';

        $this->expectException(AnswerInterrupted::class);
        self::reader($said, $thought)->read($relay->stream('{"model":"gpt-6-luna","stream":true,"messages":[]}', 'openai')->chunks());
    }
}
