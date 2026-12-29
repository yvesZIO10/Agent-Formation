<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use stdClass;

/**
 * OpenAI has no Messages API: a request is rewritten for its Responses API, and its answer back, whole or as it
 * streams. The callers of `ClaudeRelay` speak one language whatever the provider. One instance reads one stream.
 *
 * Nothing is kept at OpenAI (`store: false`): the reasoning comes back sealed, travels in the `signature` of our
 * thinking block, and is given again with the thread. Events and fields checked against the real API on 28/12/2026.
 */
final class OpenAiMessages
{
    private string $buffer = '';
    private int $next = 0;
    private bool $calls = false;
    /** @var array<string,int> Our index of each part being written. */
    private array $open = [];

    /** The body of a Messages request, as the Responses API takes it. */
    public static function request(string $body): string
    {
        // Objects, not arrays: an empty `{}` of a schema or of a call must stay one.
        $asked = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        $input = [];
        foreach ($asked->messages ?? [] as $message) {
            array_push($input, ...self::items($message));
        }
        $system = $asked->system ?? '';
        $sent = [
            'model' => $asked->model,
            'input' => $input,
            'store' => false,
            'stream' => (bool) ($asked->stream ?? false),
            // Its reasoning counts in it.
            'max_output_tokens' => max(16, (int) ($asked->max_tokens ?? 16000)),
        ];
        $system = is_array($system) ? implode("\n\n", array_map(static fn(stdClass $b): string => (string) ($b->text ?? ''), $system)) : (string) $system;
        if ($system !== '') {
            $sent['instructions'] = $system;
        }
        if (isset($asked->output_config->effort)) {
            $sent['reasoning'] = ['effort' => $asked->output_config->effort, 'summary' => 'auto'];
        }
        if (isset($asked->output_config->format->schema)) {
            $sent['text'] = ['format' => ['type' => 'json_schema', 'name' => 'reponse', 'schema' => $asked->output_config->format->schema, 'strict' => true]];
        }
        if (isset($asked->session_id)) {
            $sent['prompt_cache_key'] = $asked->session_id;
        }
        /** @var stdClass $tool */
        foreach ($asked->tools ?? [] as $tool) {
            if (isset($tool->input_schema)) {
                $sent['tools'][] = [
                    'type' => 'function',
                    'name' => $tool->name,
                    'description' => $tool->description ?? '',
                    'parameters' => $tool->input_schema,
                    'strict' => false,
                ];
            }
        }

        return json_encode($sent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** A whole answer of the Responses API, as one of the Messages API; what is not an answer is left as it came. */
    public static function answer(string $body): string
    {
        $answer = json_decode($body, true);
        if (!is_array($answer['output'] ?? null)) {
            return $body;
        }
        $blocks = [];
        foreach ($answer['output'] as $item) {
            switch ($item['type'] ?? '') {
                case 'reasoning':
                    $blocks[] = ['type' => 'thinking', 'thinking' => implode("\n\n", array_column($item['summary'] ?? [], 'text')), 'signature' => self::seal($item)];
                    break;
                case 'message':
                    foreach ($item['content'] ?? [] as $part) {
                        $blocks[] = ['type' => 'text', 'text' => (string) ($part['text'] ?? $part['refusal'] ?? '')];
                    }
                    break;
                case 'function_call':
                    $input = json_decode((string) ($item['arguments'] ?? ''), true);
                    $blocks[] = ['type' => 'tool_use', 'id' => $item['call_id'], 'name' => $item['name'], 'input' => is_array($input) && $input !== [] ? $input : new stdClass()];
                    break;
            }
        }

        return json_encode([
            'id' => $answer['id'] ?? '',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $answer['model'] ?? '',
            'content' => $blocks,
            'stop_reason' => self::stopReason($answer, in_array('tool_use', array_column($blocks, 'type'), true)),
            'usage' => self::usage($answer),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** The events that end in this piece of the stream, as those of the Messages API. */
    public function read(string $chunk): string
    {
        $this->buffer .= $chunk;
        $lines = explode("\n", $this->buffer);
        $this->buffer = (string) array_pop($lines);
        $said = '';
        foreach ($lines as $line) {
            // Each event is one line of data, which names its own type.
            $event = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;
            foreach (is_array($event) ? $this->event($event) : [] as $ours) {
                $said .= "event: {$ours['type']}\ndata: " . json_encode($ours, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n\n";
            }
        }

        return $said;
    }

    /**
     * @param array<string,mixed> $e
     * @return list<array<string,mixed>>
     */
    private function event(array $e): array
    {
        $item = (array) ($e['item'] ?? []);
        $whole = 'item' . ($e['output_index'] ?? 0);
        $part = $whole . '.' . ($e['content_index'] ?? 0);
        switch ($e['type'] ?? '') {
            case 'response.created':
                return [['type' => 'message_start', 'message' => ['usage' => new stdClass()]]];
            case 'response.output_item.added':
                if (($item['type'] ?? '') === 'function_call') {
                    $this->calls = true;

                    return [$this->begin($whole, ['type' => 'tool_use', 'id' => $item['call_id'], 'name' => $item['name'], 'input' => new stdClass()])];
                }

                return ($item['type'] ?? '') === 'reasoning' ? [$this->begin($whole, ['type' => 'thinking', 'thinking' => '', 'signature' => ''])] : [];
            case 'response.content_part.added':
                return [$this->begin($part, ['type' => 'text', 'text' => ''])];
            case 'response.reasoning_summary_part.added':
                return ($e['summary_index'] ?? 0) > 0 ? $this->delta($whole, ['type' => 'thinking_delta', 'thinking' => "\n\n"]) : [];
            case 'response.reasoning_summary_text.delta':
                return $this->delta($whole, ['type' => 'thinking_delta', 'thinking' => $e['delta']]);
            case 'response.output_text.delta':
            case 'response.refusal.delta':
                return $this->delta($part, ['type' => 'text_delta', 'text' => $e['delta']]);
            case 'response.function_call_arguments.delta':
                return $this->delta($whole, ['type' => 'input_json_delta', 'partial_json' => $e['delta']]);
            case 'response.content_part.done':
                return $this->end($part);
            case 'response.output_item.done':
                $seal = ($item['type'] ?? '') === 'reasoning' ? $this->delta($whole, ['type' => 'signature_delta', 'signature' => self::seal($item)]) : [];

                return [...$seal, ...$this->end($whole)];
            case 'response.completed':
            case 'response.incomplete':
                $answer = (array) ($e['response'] ?? []);

                return [
                    ['type' => 'message_delta', 'delta' => ['stop_reason' => self::stopReason($answer, $this->calls)], 'usage' => self::usage($answer)],
                    ['type' => 'message_stop'],
                ];
            case 'response.failed':
            case 'error':
                $error = (array) ($e['response']['error'] ?? $e['error'] ?? $e);
                $code = (string) ($error['code'] ?? '');

                // Its own trouble or too many requests may pass; anything else would come again.
                return [['type' => 'error', 'error' => [
                    'type' => in_array($code, ['', 'server_error', 'rate_limit_exceeded', 'server_is_overloaded', 'slow_down'], true) ? 'api_error' : 'invalid_request_error',
                    'message' => (string) ($error['message'] ?? 'inconnue'),
                ]]];
        }

        return [];
    }

    /**
     * @param array<string,mixed> $block
     * @return array<string,mixed>
     */
    private function begin(string $key, array $block): array
    {
        $this->open[$key] = $this->next++;

        return ['type' => 'content_block_start', 'index' => $this->open[$key], 'content_block' => $block];
    }

    /**
     * @param array<string,mixed> $delta
     * @return list<array<string,mixed>>
     */
    private function delta(string $key, array $delta): array
    {
        return isset($this->open[$key]) ? [['type' => 'content_block_delta', 'index' => $this->open[$key], 'delta' => $delta]] : [];
    }

    /** @return list<array<string,mixed>> */
    private function end(string $key): array
    {
        $index = $this->open[$key] ?? null;
        unset($this->open[$key]);

        return $index === null ? [] : [['type' => 'content_block_stop', 'index' => $index]];
    }

    /** @return list<array<string,mixed>> What a message holds, one after the other: its words, its calls, its reasoning. */
    private static function items(stdClass $message): array
    {
        $user = $message->role !== 'assistant';
        $content = is_string($message->content) ? [(object) ['type' => 'text', 'text' => $message->content]] : $message->content;
        // Words before a call are a step of the work, not its answer: said so, or the model may stop there next time.
        $phase = $user ? [] : ['phase' => in_array('tool_use', array_column($content, 'type'), true) ? 'commentary' : 'final_answer'];
        /** @var list<array<string,mixed>> $items */
        $items = [];
        /** @var list<array<string,mixed>> $parts */
        $parts = [];
        $say = static function () use (&$items, &$parts, $message, $phase): void {
            if ($parts !== []) {
                $items[] = ['role' => $message->role, 'content' => $parts] + $phase;
                $parts = [];
            }
        };
        foreach ($content as $block) {
            $item = match ($block->type ?? '') {
                'tool_use' => ['type' => 'function_call', 'call_id' => $block->id, 'name' => $block->name, 'arguments' => json_encode($block->input ?? new stdClass(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
                'tool_result' => ['type' => 'function_call_output', 'call_id' => $block->tool_use_id, 'output' => self::output($block->content ?? '')],
                'thinking' => self::unseal($block),
                default => null,
            };
            if ($item !== null) {
                $say();
                $items[] = $item;
            } elseif (($part = self::part($block, $user)) !== null) {
                $parts[] = $part;
            }
        }
        $say();

        return $items;
    }

    /**
     * @param string|list<stdClass> $content
     * @return string|list<array<string,mixed>>
     */
    private static function output(string|array $content): string|array
    {
        $parts = is_string($content) ? [] : array_values(array_filter(array_map(static fn(stdClass $b): ?array => self::part($b, true), $content)));

        return $parts === [] ? (is_string($content) ? $content : '') : $parts;
    }

    /** @return array<string,mixed>|null */
    private static function part(stdClass $block, bool $user): ?array
    {
        $type = $block->type ?? '';
        if ($type === 'text') {
            return ($block->text ?? '') === '' ? null : ['type' => $user ? 'input_text' : 'output_text', 'text' => $block->text];
        }
        $source = $block->source ?? null;
        if (!$user || !in_array($type, ['image', 'document'], true) || $source === null) {
            return null;
        }
        $data = ($source->type ?? '') === 'base64' ? "data:{$source->media_type};base64,{$source->data}" : null;

        return match (true) {
            $type === 'image' => ['type' => 'input_image', 'image_url' => $data ?? $source->url ?? ''] + (isset($block->detail) ? ['detail' => $block->detail] : []),
            $data !== null => ['type' => 'input_file', 'filename' => $block->title ?? 'document.pdf', 'file_data' => $data],
            isset($source->url) => ['type' => 'input_file', 'file_url' => $source->url],
            default => ['type' => 'input_text', 'text' => (string) ($source->data ?? '')],
        };
    }

    /** @param array<string,mixed> $item */
    private static function seal(array $item): string
    {
        return isset($item['encrypted_content']) ? json_encode(['openai' => $item['id'] ?? '', 'sealed' => $item['encrypted_content']], JSON_THROW_ON_ERROR) : '';
    }

    /** @return array<string,mixed>|null Null: the reasoning of another provider, which this one cannot read. */
    private static function unseal(stdClass $block): ?array
    {
        $seal = json_decode((string) ($block->signature ?? ''), true);

        return is_array($seal) && isset($seal['openai'], $seal['sealed'])
            ? ['type' => 'reasoning', 'id' => $seal['openai'], 'summary' => [], 'encrypted_content' => $seal['sealed']]
            : null;
    }

    /** @param array<string,mixed> $answer */
    private static function stopReason(array $answer, bool $calls): string
    {
        return match (true) {
            ($answer['incomplete_details']['reason'] ?? null) === 'content_filter' => 'refusal',
            ($answer['status'] ?? '') === 'incomplete' => 'max_tokens',
            $calls => 'tool_use',
            default => 'end_turn',
        };
    }

    /**
     * Its count of the input holds what was read from its cache and written there; ours counts each apart.
     *
     * @param array<string,mixed> $answer
     * @return array<string,int>
     */
    private static function usage(array $answer): array
    {
        $usage = (array) ($answer['usage'] ?? []);
        $read = (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0);
        $written = (int) ($usage['input_tokens_details']['cache_write_tokens'] ?? 0);

        return [
            'input_tokens' => max(0, (int) ($usage['input_tokens'] ?? 0) - $read - $written),
            'cache_read_input_tokens' => $read,
            'cache_creation_input_tokens' => $written,
            'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
        ];
    }
}
