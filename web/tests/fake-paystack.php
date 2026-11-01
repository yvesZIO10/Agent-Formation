<?php

declare(strict_types=1);

/**
 * A local HTTP server that answers like the Paystack API, as its documentation
 * describes it. Run by TestsIntegrationMySqlPaystackTestCase with `php -S`. What each transaction
 * looks like is set in a JSON file, which also logs every request: a test sets
 * the world, then reads what was asked of it.
 *
 * ponytail: documented samples only, never compared with the real Paystack.
 */

$file = getenv('FAKE_PAYSTACK_STATE');
$handle = fopen($file, 'c+');
flock($handle, LOCK_EX);
$state = json_decode(stream_get_contents($handle) ?: '{}', true) ?: [];

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$state['requests'][] = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'body' => $body,
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
];

$reply = static function (int $status, array $answer) use (&$state, $handle): never {
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state));
    flock($handle, LOCK_UN);
    http_response_code($status);
    header('Content-Type: application/json');
    // An empty array stands for a cut connection: nothing readable comes back.
    echo $answer === [] ? '' : json_encode($answer);
    exit;
};

if (($state['down'] ?? false) === true) {
    $reply(503, ['status' => false, 'message' => 'Service unavailable']);
}

if ($path === '/transaction/initialize') {
    $reply(200, ['status' => true, 'message' => 'Authorization URL created', 'data' => [
        'authorization_url' => 'https://checkout.paystack.com/fake',
        'access_code' => 'fake',
        'reference' => $body['reference'],
    ]]);
}

if ($path === '/transaction/charge_authorization') {
    // Paystack refuses a reference it has already seen.
    if (isset($state['charged'][$body['reference']])) {
        $reply(400, ['status' => false, 'message' => 'Duplicate Transaction Reference']);
    }

    $outcome = $state['next_charge'] ?? 'success';
    $state['charged'][$body['reference']] = $body['amount'];
    if (($state['lose_charge_answer'] ?? false) === true) {
        $state['transactions'][$body['reference']] = ['status' => $outcome, 'amount' => $body['amount']];
        $reply(502, []);
    }

    $state['transactions'][$body['reference']] = ['status' => $outcome, 'amount' => $body['amount']];
    $reply(200, ['status' => true, 'message' => 'Charge attempted', 'data' => [
        'status' => $outcome,
        'reference' => $body['reference'],
        'amount' => $body['amount'],
        'currency' => 'XOF',
    ]]);
}

if (preg_match('~\A/transaction/verify/(.+)\z~', $path, $match) === 1) {
    $transaction = $state['transactions'][rawurldecode($match[1])] ?? null;
    if ($transaction === null) {
        $reply(400, ['status' => false, 'message' => 'Transaction reference not found']);
    }

    $reply(200, ['status' => true, 'message' => 'Verification successful', 'data' => $transaction + [
        'id' => 4099260516,
        'domain' => 'test',
        'reference' => rawurldecode($match[1]),
        'currency' => 'XOF',
        'channel' => 'card',
        'paid_at' => '2026-11-01T09:15:02.000Z',
        'customer' => ['id' => 181873746, 'email' => 'paid-with@agent-formation.test'],
        'authorization' => [
            'authorization_code' => 'AUTH_fake12345',
            'channel' => 'card',
            'reusable' => true,
        ],
    ]]);
}

$reply(404, ['status' => false, 'message' => 'Unknown route']);
