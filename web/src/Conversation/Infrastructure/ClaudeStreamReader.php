<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Closure;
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

    private string $buffer = '';

    private ?string $stopReason = null;

    private int $inputTokens = 0;

    private int $outputTokens = 0;

    private ?string $containerId = null;

    private ?\DateTimeImmutable $containerExpiresAt = null;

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
        if ($this->stopReason === null) {
            throw new RuntimeException("La réponse de Claude s'est arrêtée avant la fin.");
        }
    }

    /** The creator stopped the answer: what was written stays, a tool call half written goes. */
    public function stop(): void
    {
        $this->blocks = array_values(array_filter($this->blocks, static fn(array $b): bool => ($b['type'] ?? '') === 'text'));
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

    public function containerExpiresAt(): ?\DateTimeImmutable
    {
        return $this->containerExpiresAt;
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
                $this->inputTokens = (int) ($usage['input_tokens'] ?? 0)
                    + (int) ($usage['cache_read_input_tokens'] ?? 0)
                    + (int) ($usage['cache_creation_input_tokens'] ?? 0);
                $this->outputTokens = (int) ($usage['output_tokens'] ?? 0);
                $this->captureContainer($event['message']['container'] ?? null);
                break;
            case 'content_block_start':
                $this->blocks[$index] = (array) ($event['content_block'] ?? []);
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
                    $this->blocks[$index]['input'] = is_array($input) ? $input : [];
                    unset($this->partialJson[$index]);
                }
                break;
            case 'message_delta':
                $this->stopReason = $event['delta']['stop_reason'] ?? $this->stopReason;
                $this->outputTokens = (int) ($event['usage']['output_tokens'] ?? $this->outputTokens);
                $this->captureContainer($event['delta']['container'] ?? $event['container'] ?? null);
                break;
            case 'error':
                throw new RuntimeException('Claude a renvoyé une erreur : ' . ($event['error']['message'] ?? 'inconnue'));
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
        if (is_string($container['expires_at'] ?? null) && $container['expires_at'] !== '') {
            try {
                $this->containerExpiresAt = new \DateTimeImmutable($container['expires_at']);
            } catch (\Throwable) {
                $this->containerExpiresAt = null;
            }
        }
    }
}
