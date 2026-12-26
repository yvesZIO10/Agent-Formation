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
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$state['requests'][] = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'api_key' => $_SERVER['HTTP_X_API_KEY'] ?? '',
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'version' => $_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '',
    'beta' => $_SERVER['HTTP_ANTHROPIC_BETA'] ?? '',
    'body' => $body,
];

// The files of the provider: `files` holds those its sandbox made (name, contents) and those it was given.
if (str_starts_with($path, '/v1/files')) {
    [, , , $id, $part] = [...explode('/', $path), null, null];
    $known = $id === null ? null : ($state['files'][$id] ?? null);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = 'file_given' . str_pad((string) (count($state['files'] ?? []) + 1), 4, '0', STR_PAD_LEFT);
        $known = $state['files'][$id] = [
            'name' => $_FILES['file']['name'],
            'contents' => base64_encode((string) file_get_contents($_FILES['file']['tmp_name'])),
            'seconds' => (int) ($_POST['expires_in_seconds'] ?? 0),
        ];
    } elseif ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        unset($state['files'][$id]);
    }
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state));
    flock($handle, LOCK_UN);
    if ($known === null) {
        http_response_code(404);
    }
    if ($known !== null && $part === 'content') {
        echo base64_decode($known['contents']);
    } else {
        header('Content-Type: application/json');
        echo json_encode($known === null
            ? ['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => "File `{$id}` not found."]]
            : ['id' => $id, 'filename' => $known['name'], 'mime_type' => 'application/octet-stream', 'size_bytes' => strlen(base64_decode($known['contents'])), 'downloadable' => true]);
    }
    exit;
}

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

// What goes wrong with this answer alone: a `status` with its `headers` and `error`, or, once the stream has
// started, an `event` of error or a `cut`.
$broken = $queued['broken'] ?? [];
$status = $broken['status'] ?? $status;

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
foreach ($broken['headers'] ?? [] as $header) {
    header($header);
}
if ($status !== 200 && isset($broken['error'])) {
    header('Content-Type: application/json');
    echo json_encode(['type' => 'error', 'error' => $broken['error']]);
    exit;
}

// A streamed request gets its answer as the server-sent events of the API.
if ($status === 200 && (json_decode($body, true)['stream'] ?? false) === true) {
    header('Content-Type: text/event-stream');
    $send = static function (string $type, array $data): void {
        echo "event: {$type}
data: " . json_encode(['type' => $type, ...$data]) . "

";
    };
    $send('message_start', ['message' => ['id' => $answer['id'], 'role' => 'assistant', 'usage' => ['input_tokens' => $answer['usage']['input_tokens'], 'output_tokens' => 1]]
        + (isset($answer['container']) ? ['container' => ['id' => $answer['container'], 'expires_at' => '2026-01-01T00:00:00Z']] : [])]);
    foreach ($answer['content'] as $index => $block) {
        if ($block['type'] === 'text') {
            $send('content_block_start', ['index' => $index, 'content_block' => ['type' => 'text', 'text' => '']]);
            foreach (mb_str_split($block['text'], 5) as $i => $piece) {
                $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $piece]]);
                // `slow`: a pause in the middle of the words, for the stop button.
                if ($i === 60 && !empty($state['slow'])) {
                    flush();
                    usleep((int) ($state['slow'] * 1_000_000));
                }
            }
        } elseif ($block['type'] === 'thinking') {
            $send('content_block_start', ['index' => $index, 'content_block' => ['type' => 'thinking', 'thinking' => '']]);
            $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'thinking_delta', 'thinking' => $block['thinking']]]);
            $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'signature_delta', 'signature' => $block['signature']]]);
        } elseif (str_ends_with($block['type'], '_tool_result')) {
            $send('content_block_start', ['index' => $index, 'content_block' => $block]);
        } else {
            $send('content_block_start', ['index' => $index, 'content_block' => [...array_diff_key($block, ['json' => 1]), 'input' => []]]);
            // `json`: what the model wrote as the input, when it is not JSON.
            $json = $block['json'] ?? json_encode($block['input'] ?? new stdClass());
            foreach (str_split($json, 7) as $piece) {
                $send('content_block_delta', ['index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $piece]]);
            }
        }
        $send('content_block_stop', ['index' => $index]);
    }
    if (isset($broken['event'])) {
        $send('error', ['error' => ['type' => $broken['event'], 'message' => 'Trouble of the provider']]);
    } elseif (!($state['cut'] ?? $broken['cut'] ?? false)) {
        $send('message_delta', [
            'delta' => ['stop_reason' => $answer['stop_reason'], 'stop_details' => $answer['stop_details'] ?? null],
            'usage' => ['output_tokens' => $answer['usage']['output_tokens']] + array_intersect_key($answer['usage'], ['iterations' => 1]),
        ]);
        $send('message_stop', []);
    }
    exit;
}

header('Content-Type: application/json');
echo json_encode($answer);
