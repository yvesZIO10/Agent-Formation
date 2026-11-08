<?php

declare(strict_types=1);

/**
 * A local HTTP server that answers like POST /v1/messages, run by
 * ClaudeRelayTest with `php -S`. A JSON file sets what it answers and logs what
 * it received: a test sets the world, then reads what was asked of it.
 *
 * ponytail: documented shapes only, never compared with the real API.
 */

$file = getenv('FAKE_CLAUDE_STATE');
$handle = fopen($file, 'c+');
flock($handle, LOCK_EX);
$state = json_decode(stream_get_contents($handle) ?: '{}', true) ?: [];

$body = (string) file_get_contents('php://input');
$state['requests'][] = [
    'path' => (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'api_key' => $_SERVER['HTTP_X_API_KEY'] ?? '',
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'version' => $_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '',
    'body' => $body,
];

$status = $state['status'] ?? 200;
$location = $state['location'] ?? null;
// A queue of answers, one per request, for a turn that calls tools: then `answer`, then the default.
// Only a streamed request takes from it: a short call aside (a title) gets `title` or the default.
$streamed = (json_decode($body, true)['stream'] ?? false) === true;
$queued = $streamed && isset($state['answers']) && $state['answers'] !== [] ? array_shift($state['answers']) : null;
if (!$streamed && isset($state['title'])) {
    $queued = ['id' => 'msg_title', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => $state['title']]],
        'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 20, 'output_tokens' => 5]];
}
$answer = $queued ?? $state['answer'] ?? [
    'id' => 'msg_fake',
    'type' => 'message',
    'role' => 'assistant',
    'content' => [['type' => 'text', 'text' => 'Bonjour']],
    'stop_reason' => 'end_turn',
    'usage' => [
        'input_tokens' => 1000,
        'output_tokens' => 200,
        'cache_read_input_tokens' => 100,
        'cache_creation_input_tokens' => 0,
    ],
];

// Once only: the redirected request is answered normally.
unset($state['status'], $state['location']);
ftruncate($handle, 0);
rewind($handle);
fwrite($handle, json_encode($state));
flock($handle, LOCK_UN);

http_response_code($status);
if ($location !== null) {
    header('Location: ' . $location);
}

// A streamed request gets its answer as the server-sent events of the API.
if ($status === 200 && (json_decode($body, true)['stream'] ?? false) === true) {
    header('Content-Type: text/event-stream');
    $send = static function (string $type, array $data): void {
        echo "event: {$type}
data: " . json_encode(['type' => $type, ...$data]) . "

";
    };
    $send('message_start', ['message' => ['id' => $answer['id'], 'role' => 'assistant', 'usage' => ['input_tokens' => $answer['usage']['input_tokens'], 'output_tokens' => 1]]]);
    foreach ($answer['content'] as $index => $block) {
        if ($block['type'] === 'text') {
            $send('content_block_start', ['index' => $index, 'content_block' => ['type' => 'text', 'text' => '']]);
            foreach (mb_str_split($block['text'], 5) as $piece) {
                $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $piece]]);
            }
        } elseif ($block['type'] === 'thinking') {
            $send('content_block_start', ['index' => $index, 'content_block' => ['type' => 'thinking', 'thinking' => '']]);
            $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'thinking_delta', 'thinking' => $block['thinking']]]);
            $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'signature_delta', 'signature' => $block['signature']]]);
        } else {
            $send('content_block_start', ['index' => $index, 'content_block' => [...$block, 'input' => []]]);
            $json = json_encode($block['input'] ?? new stdClass());
            foreach (str_split($json, 7) as $piece) {
                $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $piece]]);
            }
        }
        $send('content_block_stop', ['index' => $index]);
    }
    // `slow`: a pause between pieces, for the stop button.
    if (!empty($state['slow'])) {
        usleep((int) ($state['slow'] * 1_000_000));
    }
    if (!($state['cut'] ?? false)) {
        $send('message_delta', ['delta' => ['stop_reason' => $answer['stop_reason']], 'usage' => ['output_tokens' => $answer['usage']['output_tokens']]]);
        $send('message_stop', []);
    }
    exit;
}

header('Content-Type: application/json');
echo json_encode($answer);
