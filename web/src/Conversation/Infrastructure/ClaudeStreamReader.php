<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Closure;
use Conversation\Domain\Entities\ConversationMessageEntity;
use RuntimeException;

/**
 * Reads the server-sent events of a streamed Messages answer and rebuilds
 * the content blocks: text, and tool_use with its input put back together
 * from `input_json_delta`. Thinking and other blocks are kept as they come.
 *
 * ponytail: documented event shapes only (message_start, content_block_*,
 * message_delta, message_stop, ping, error).
 */
final class ClaudeStreamReader
{
    /** @var list<array<string,mixed>> */
    private array $blocks = [];

    /** @var array<int,string> */
    private array $partialJson = [];

    /** @var array<string,true> The ids of the calls whose input is not JSON: read as empty, never to be run. */
    private array $unreadable = [];

    /** @var array<string,mixed> Why the model refused, when it did. */
    private array $stopDetails = [];

    private string $buffer = '';

    private ?string $stopReason = null;

    private int $inputTokens = 0;

    private int $outputTokens = 0;

    private ?string $containerId = null;

    /**
     * @param Closure(string):void $onText Each piece of text, as it comes.
     * @param (Closure(string,string,string):void)|null $onToolInput The input of a tool call written so far
     *  (its id, its name, the JSON up to here): shown, never run, before the call is complete.
     * @param (Closure(string,string):void)|null $onServerTool Fired when Anthropic runs a server-side tool
     *  (`web_search`, `web_fetch`, `code_execution`) so the UI can show live progress.
     * @param (Closure(string):void)|null $onThinking Fired on each streamed Extended Thinking delta so the UI can show live reasoning.
     */
    public function __construct(
        private Closure $onText,
        private ?Closure $onToolInput = null,
        private ?Closure $onServerTool = null,
        private ?Closure $onThinking = null,
    ) {
    }

    /** @param iterable<string> $chunks */
    public function read(iterable $chunks): void
    {
        foreach ($chunks as $chunk) {
            $this->buffer .= str_replace("\r\n", "\n", $chunk);
            while (($end = strpos($this->buffer, "\n\n")) !== false) {
                $frame = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 2);
                $this->frame($frame);
            }
        }
        // The stream can close without an error and without its end.
        if ($this->stopReason === null) {
            throw new AnswerInterrupted("La réponse de l'IA s'est arrêtée avant la fin.");
        }
    }

    /** The creator stopped the answer: what was written stays, a tool call half written goes. */
    public function stop(): void
    {
        $said = $this->blocks();
        $this->blocks = [];
        foreach ($said as $i => $block) {
            if (($block['type'] ?? '') === 'text') {
                $this->blocks[] = ['text' => substr(ConversationMessageEntity::words(array_slice($said, 0, $i + 1)), strlen(ConversationMessageEntity::words(array_slice($said, 0, $i))))] + $block;
            }
        }
        $this->partialJson = [];
        $this->stopReason = 'stopped';
    }

    /** @return list<array<string,mixed>> In the order of their index. */
    public function blocks(): array
    {
        ksort($this->blocks);

        return array_values($this->blocks);
    }

    public function stopReason(): ?string
    {
        return $this->stopReason;
    }

    /** @return array<string,mixed> */
    public function stopDetails(): array
    {
        return $this->stopDetails;
    }

    /** Whether the model wrote for this call something that is not JSON. */
    public function isUnreadable(string $toolUseId): bool
    {
        return isset($this->unreadable[$toolUseId]);
    }

    public function inputTokens(): int
    {
        return $this->inputTokens;
    }

    public function outputTokens(): int
    {
        return $this->outputTokens;
    }

    public function containerId(): ?string
    {
        return $this->containerId;
    }

    private function frame(string $frame): void
    {
        $data = '';
        foreach (explode("\n", $frame) as $line) {
            if (str_starts_with($line, 'data:')) {
                $data .= ltrim(substr($line, 5));
            }
        }
        if ($data === '') {
            return;
        }
        $event = json_decode($data, true);
        if (!is_array($event)) {
            return;
        }
        $index = (int) ($event['index'] ?? 0);
        switch ($event['type'] ?? '') {
            case 'message_start':
                $usage = $event['message']['usage'] ?? [];
                $this->inputTokens = self::tokensRead($usage);
                $this->outputTokens = (int) ($usage['output_tokens'] ?? 0);
                $this->captureContainer($event['message']['container'] ?? null);
                break;
            case 'content_block_start':
                $said = ConversationMessageEntity::words($this->blocks());
                $this->blocks[$index] = (array) ($event['content_block'] ?? []);
                // Words that come after an action begin a paragraph: the page shows them as they are read back later.
                if (ConversationMessageEntity::words($this->blocks()) !== $said) {
                    ($this->onText)(substr(ConversationMessageEntity::words($this->blocks()), strlen($said)));
                }
                $bType = (string) ($this->blocks[$index]['type'] ?? '');
                if ($bType === 'tool_use' || $bType === 'server_tool_use') {
                    $this->partialJson[$index] = '';
                    if ($bType === 'server_tool_use' && $this->onServerTool !== null) {
                        ($this->onServerTool)(
                            (string) ($this->blocks[$index]['id'] ?? ''),
                            (string) ($this->blocks[$index]['name'] ?? ''),
                        );
                    }
                }
                break;
            case 'content_block_delta':
                $delta = (array) ($event['delta'] ?? []);
                match ($delta['type'] ?? '') {
                    'text_delta' => $this->text($index, (string) ($delta['text'] ?? '')),
                    'input_json_delta' => $this->toolInput($index, (string) ($delta['partial_json'] ?? '')),
                    'thinking_delta' => $this->thinking($index, (string) ($delta['thinking'] ?? '')),
                    'signature_delta' => $this->blocks[$index]['signature'] = ($this->blocks[$index]['signature'] ?? '') . ($delta['signature'] ?? ''),
                    'compaction_delta' => $this->blocks[$index]['content'] = ($this->blocks[$index]['content'] ?? '') . ($delta['content'] ?? ''),
                    'citations_delta' => $this->citation($index, $delta['citation'] ?? null),
                    default => null,
                };
                break;
            case 'content_block_stop':
                if (isset($this->partialJson[$index])) {
                    $input = $this->partialJson[$index] === '' ? [] : json_decode($this->partialJson[$index], true);
                    if (!is_array($input)) {
                        $this->unreadable[(string) ($this->blocks[$index]['id'] ?? '')] = true;
                    }
                    $this->blocks[$index]['input'] = is_array($input) ? $input : [];
                    unset($this->partialJson[$index]);
                }
                break;
            case 'message_delta':
                $this->stopReason = $event['delta']['stop_reason'] ?? $this->stopReason;
                $this->stopDetails = is_array($event['delta']['stop_details'] ?? null) ? $event['delta']['stop_details'] : $this->stopDetails;
                $this->outputTokens = (int) ($event['usage']['output_tokens'] ?? $this->outputTokens);
                // OpenRouter counts what it read only here.
                $this->inputTokens = $this->inputTokens ?: self::tokensRead($event['usage'] ?? []);
                $this->captureContainer($event['delta']['container'] ?? $event['container'] ?? null);
                break;
            case 'error':
                // It comes after a 200: the kinds that are the provider's own trouble are worth another try.
                $why = "Le service d'IA a renvoyé une erreur : " . ($event['error']['message'] ?? 'inconnue');
                throw in_array($event['error']['type'] ?? '', ['overloaded_error', 'api_error', 'rate_limit_error', 'timeout_error'], true)
                    ? new AnswerInterrupted($why)
                    : new RuntimeException($why);
        }
    }

    private function toolInput(int $index, string $json): void
    {
        $this->partialJson[$index] = ($this->partialJson[$index] ?? '') . $json;
        if ($this->onToolInput !== null) {
            ($this->onToolInput)((string) ($this->blocks[$index]['id'] ?? ''), (string) ($this->blocks[$index]['name'] ?? ''), $this->partialJson[$index]);
        }
    }

    private function text(int $index, string $text): void
    {
        $this->blocks[$index]['text'] = ($this->blocks[$index]['text'] ?? '') . $text;
        ($this->onText)($text);
    }

    private function thinking(int $index, string $thinking): void
    {
        $this->blocks[$index]['thinking'] = ($this->blocks[$index]['thinking'] ?? '') . $thinking;
        if ($this->onThinking !== null && $thinking !== '') {
            ($this->onThinking)($thinking);
        }
    }

    private function citation(int $index, mixed $citation): void
    {
        if (!is_array($citation)) {
            return;
        }
        $existing = is_array($this->blocks[$index]['citations'] ?? null) ? $this->blocks[$index]['citations'] : [];
        $existing[] = $citation;
        $this->blocks[$index]['citations'] = $existing;
    }

    /** @param array<string,mixed> $usage */
    private static function tokensRead(array $usage): int
    {
        return (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0);
    }

    private function captureContainer(mixed $container): void
    {
        if (!is_array($container) || !is_string($container['id'] ?? null)) {
            return;
        }
        $id = trim($container['id']);
        if ($id === '' || strlen($id) > 128) {
            return;
        }
        $this->containerId = $id;
    }
}
