<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Translation;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * Talks to OpenAI's chat completions endpoint, or anything that speaks the
 * same shape — OpenRouter, Groq, Together, a local Ollama, an in-house
 * gateway. `--base-url` is the only knob that changes.
 *
 * The API key is passed in per run and lives in this object for the lifetime
 * of the process. It is never written anywhere: this is the operator's own
 * key for a one-off task, not a setting of the installation.
 */
class OpenAiTranslator
{
    public const DEFAULT_BASE_URL = 'https://api.openai.com/v1';
    public const DEFAULT_MODEL = 'gpt-4.1-mini';

    private HttpClientInterface $client;

    /** Set once the API rejects `temperature`; some models only allow 1. */
    private bool $omitTemperature = false;

    public function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
        private string $model = self::DEFAULT_MODEL,
        private string $baseUrl = self::DEFAULT_BASE_URL,
        private float $temperature = 0.2,
        private int $timeout = 180,
        ?HttpClientInterface $client = null,
    ) {
        $this->client = $client ?? HttpClient::create();
    }

    /**
     * Start a batch. The response is lazy, so several can be in flight at
     * once — see how the command groups them by --concurrency.
     *
     * @param TranslationRequest[] $requests
     */
    public function send(array $requests, string $language): ResponseInterface
    {
        return $this->request($this->body($requests, $language));
    }

    /**
     * Ask again for the entries whose placeholders came back wrong.
     *
     * @param TranslationRequest[] $requests
     * @param array<string,string> $problems Request id => what went wrong
     */
    public function retry(
        array $requests,
        string $language,
        array $problems
    ): ResponseInterface {
        $body = $this->body($requests, $language);
        $body['messages'][] = [
            'role' => 'user',
            'content' => "Your previous answer changed placeholders that must "
                . "be copied verbatim. Fix these and return the same JSON "
                . "shape:\n"
                . json_encode($problems, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        ];

        return $this->request($body);
    }

    /**
     * Read a batch's answer.
     *
     * @return array<string,string|string[]> Request id => translation(s)
     * @throws TranslationException
     */
    public function read(ResponseInterface $response): array
    {
        try {
            $status = $response->getStatusCode();
            $payload = $response->toArray(false);
        } catch (Throwable $e) {
            throw new TranslationException($e->getMessage(), 0, $e);
        }

        if ($status !== 200) {
            $message = $payload['error']['message']
                ?? sprintf('The API returned HTTP %d.', $status);

            // Newer models reject any temperature but their default. Remember
            // that so the rest of the run stops sending it.
            if (stripos($message, 'temperature') !== false) {
                $this->omitTemperature = true;
            }

            throw new TranslationException($message);
        }

        $content = $payload['choices'][0]['message']['content'] ?? null;

        if (!is_string($content) || $content === '') {
            throw new TranslationException('The API returned an empty answer.');
        }

        return $this->decode($content);
    }

    public function shouldRetryWithoutTemperature(): bool
    {
        return $this->omitTemperature;
    }

    public function model(): string
    {
        return $this->model;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @param array<string,mixed> $body
     */
    private function request(array $body): ResponseInterface
    {
        return $this->client->request(
            'POST',
            rtrim($this->baseUrl, '/') . '/chat/completions',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $body,
                'timeout' => $this->timeout,
            ]
        );
    }

    /**
     * @param TranslationRequest[] $requests
     * @return array<string,mixed>
     */
    private function body(array $requests, string $language): array
    {
        $items = array_map(
            fn(TranslationRequest $request) => $request->toPayload(),
            array_values($requests)
        );

        $body = [
            'model' => $this->model,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->instructions($language),
                ],
                [
                    'role' => 'user',
                    'content' => json_encode(
                        ['items' => $items],
                        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
                    ),
                ],
            ],
        ];

        if (!$this->omitTemperature) {
            $body['temperature'] = $this->temperature;
        }

        return $body;
    }

    private function instructions(string $language): string
    {
        return <<<PROMPT
        You translate user interface strings for a web application into {$language}.

        You are given JSON: {"items": [{"id", "text", "used_as"?, "plural_text"?, "plural_forms"?}]}.

        Rules:
        - Translate "text" only. Never translate, reorder the characters of, or
          remove a placeholder. Placeholders look like :name, %s, %d, %1\$s,
          {name}, {{ name }}, or an HTML tag such as <strong>. Copy each one
          exactly as it appears; you may move it to wherever the target
          language needs it, and its position will usually change.
        - "used_as" says where the string appears — button, heading, label,
          country, nav, tone, and so on. Use it to choose the right wording and
          register; never translate it or include it in the output.
        - Keep the tone, capitalisation style and any trailing punctuation of
          the source. UI strings are short: do not add explanations, quotes or
          markdown.
        - Leave product names, brand names and code identifiers untranslated.
        - An item with "plural_text" needs one translation per entry in
          "plural_forms", in that exact order; each entry says which numbers
          that form covers in {$language}. Answer with an array of strings of
          exactly that length.

        Answer with JSON only, no prose:
        {"translations": {"<id>": "translated text", "<id of a plural item>": ["form 1", "form 2"]}}
        Every id you were given must appear exactly once.
        PROMPT;
    }

    /**
     * @return array<string,string|string[]>
     */
    private function decode(string $content): array
    {
        $data = json_decode($content, true);

        // Models occasionally wrap the object in prose or a fenced block.
        if (!is_array($data) && preg_match('/\{.*\}/s', $content, $m)) {
            $data = json_decode($m[0], true);
        }

        if (!is_array($data)) {
            throw new TranslationException(
                'The API answer was not valid JSON.'
            );
        }

        $translations = $data['translations'] ?? $data;

        if (!is_array($translations)) {
            throw new TranslationException(
                'The API answer had no translations object.'
            );
        }

        $result = [];

        foreach ($translations as $id => $value) {
            if (is_string($value)) {
                $result[(string) $id] = $value;
            } elseif (is_array($value)) {
                $result[(string) $id] = array_values(array_map(
                    fn($form) => is_string($form) ? $form : '',
                    $value
                ));
            }
        }

        return $result;
    }
}
