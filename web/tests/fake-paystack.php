<?php

declare(strict_types=1);

/**
 * A local HTTP server that answers like the Paystack API, as its documentation
 * describes it. Run by TestsIntegrationMySqlPaystackTestCase with `php -S`. What each transaction
 * looks like is set in a JSON file, which also logs every request: a test sets
 * the world, then reads what was asked of it.
 *
 * With FAKE_PAYSTACK_PUBLIC_URL set (compose profile "test" only) it also shows
 * a checkout page, so that a browser can pay like a customer.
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

$public = getenv('FAKE_PAYSTACK_PUBLIC_URL');

if ($public && preg_match('~\A/checkout/(.+)\z~', $path, $match) === 1) {
    $reference = rawurldecode($match[1]);
    $pending = $state['pending'][$reference] ?? null;
    if ($pending === null) {
        $reply(404, ['status' => false, 'message' => 'Unknown transaction']);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $state['transactions'][$reference] = ['status' => 'success', 'amount' => $pending['amount']];
        $persist = $state;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($persist));
        flock($handle, LOCK_UN);
        header('Location: ' . $pending['callback_url'] . '?reference=' . rawurlencode($reference), true, 302);
        exit;
    }

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state));
    flock($handle, LOCK_UN);
    header('Content-Type: text/html; charset=utf-8');
    $amount = number_format($pending['amount'] / 100, 0, ',', ' ');
    echo "<!doctype html><meta charset=utf-8><title>Faux Paystack</title>"
        . "<h1>Faux Paystack, mode test</h1><p>Montant : $amount XOF</p>"
        . "<form method=post><button>Payer</button></form>";
    exit;
}

if ($path === '/transaction/initialize') {
    $state['pending'][$body['reference']] = ['amount' => $body['amount'], 'callback_url' => $body['callback_url']];
    $reply(200, ['status' => true, 'message' => 'Authorization URL created', 'data' => [
        'authorization_url' => $public
            ? $public . '/checkout/' . rawurlencode($body['reference'])
            : 'https://checkout.paystack.com/fake',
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

if ($path === '/bank') {
    parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
    $mobile = ($query['type'] ?? '') === 'mobile_money';
    $reply(200, ['status' => true, 'data' => $mobile
        ? [['name' => 'ORANGE CIV', 'code' => 'ORANGE_CI', 'type' => 'mobile_money', 'currency' => 'XOF', 'active' => true]]
        : [['name' => 'Banque Atlantique Côte d\'Ivoire', 'code' => 'CI034', 'type' => 'nuban', 'currency' => 'XOF', 'active' => true]]]);
}

if ($path === '/transferrecipient') {
    if (!preg_match('/\A\d{6,}\z/', (string) ($body['account_number'] ?? ''))) {
        $reply(400, ['status' => false, 'message' => 'Account number is invalid']);
    }
    $code = 'RCP_' . substr(hash('sha256', $body['bank_code'] . $body['account_number']), 0, 12);
    $state['recipients'][$code] = $body;
    $reply(201, ['status' => true, 'data' => ['recipient_code' => $code, 'type' => $body['type'], 'currency' => 'XOF']]);
}

if ($path === '/transfer') {
    if (isset($state['transfers'][$body['reference']])) {
        $reply(400, ['status' => false, 'message' => 'Duplicate transfer reference']);
    }
    if (($state['transfer_refused'] ?? null) !== null) {
        $reply(400, ['status' => false, 'message' => $state['transfer_refused']]);
    }
    $state['transfers'][$body['reference']] = $body;
    $reply(200, ['status' => true, 'message' => 'Transfer has been queued', 'data' => [
        'reference' => $body['reference'],
        'transfer_code' => 'TRF_' . substr(hash('sha256', $body['reference']), 0, 10),
        'amount' => $body['amount'],
        'status' => $state['transfer_status'] ?? 'pending',
    ]]);
}

if ($path === '/refund') {
    if (($state['refuse_refund'] ?? false) === true) {
        $reply(400, ['status' => false, 'message' => 'Refund cannot be processed']);
    }
    $id = 3018284 + count($state['refunds'] ?? []);
    $state['refunds'][] = ['id' => $id, 'transaction' => $body['transaction'], 'amount' => $body['amount']];
    $reply(200, ['status' => true, 'message' => 'Refund has been queued for processing', 'data' => [
        'id' => $id,
        'amount' => $body['amount'],
        'currency' => $body['currency'] ?? 'XOF',
        'status' => 'pending',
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
        // What Paystack keeps, in subunits: 3,5 % here unless the world says otherwise.
        'fees' => $transaction['fees'] ?? (int) round($transaction['amount'] * 0.035),
        'customer' => ['id' => 181873746, 'email' => 'paid-with@agent-formation.test'],
        'authorization' => [
            'authorization_code' => 'AUTH_fake12345',
            'channel' => 'card',
            'reusable' => true,
        ],
    ]]);
}

$reply(404, ['status' => false, 'message' => 'Unknown route']);
