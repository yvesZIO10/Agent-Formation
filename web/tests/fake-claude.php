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
    'version' => $_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '',
    'body' => $body,
];

$status = $state['status'] ?? 200;
$location = $state['location'] ?? null;
$answer = $state['answer'] ?? [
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
header('Content-Type: application/json');
if ($location !== null) {
    header('Location: ' . $location);
}
echo json_encode($answer);
