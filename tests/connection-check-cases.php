<?php
if (PHP_SAPI !== 'cli') {
    exit;
}
// The cases of connection-check-test.php (run_case() and ok() come from there).
$ourWebhook = ['id' => '7', 'secret' => 'S1', 'url' => 'https://shop.example/index.php?edd-listener=coinsnap', 'store' => 'coinsnap:STORE1'];
$onServer = ['7' => ['id' => '7', 'enabled' => 1, 'url' => $ourWebhook['url'], 'events' => ['New']]];

// --- the exchange rates service (needed for BTCPay only) fails
foreach (['timeout', 'limited'] as $rates) {
    [$json, $raw] = run_case(['rates' => $rates, 'stored' => $ourWebhook, 'webhooks' => $onServer]);
    ok(($json['result'] ?? null) === true && strpos($json['message'], 'Min order amount is 0.01 EUR') !== false, "Coinsnap, rates service $rates: connected, minimum amount shown");

    [$json, $raw] = run_case(['provider' => 'btcpay', 'rates' => $rates, 'stored' => ['store' => 'btcpay:STORE1'] + $ourWebhook, 'webhooks' => $onServer]);
    ok(is_array($json) && stripos($raw, 'fatal') === false, "BTCPay, rates service $rates: the check answers with JSON, no fatal error");
    ok(($json['result'] ?? null) === true && strpos($json['message'] ?? '', 'BTCPay server is connected (Exchange rates are not available right now)') !== false, "BTCPay, rates service $rates: connected, with a note that the rates are not available");

    [$json, $raw, $state] = run_case(['provider' => 'btcpay', 'rates' => $rates, 'run' => 'checkout', 'stored' => ['store' => 'btcpay:STORE1'] + $ourWebhook]);
    $shown = implode(' ', $json['shown'] ?? []);
    ok(($json['result'] ?? null) === 'back' && $shown !== '' && stripos($shown, 'rates') === false && strpos($shown, ' ') !== false, "BTCPay, rates service $rates: the customer gets a readable message, no internal error code");

    [$json, $raw] = run_case(['rates' => $rates, 'run' => 'checkout', 'stored' => $ourWebhook]);
    ok(($json['result'] ?? null) === 'redirect https://pay.example/i/inv1', "Coinsnap, rates service $rates: the customer is sent to the payment page");
}
[$json, $raw] = run_case(['provider' => 'btcpay', 'stored' => ['store' => 'btcpay:STORE1'] + $ourWebhook, 'webhooks' => $onServer]);
ok(($json['result'] ?? null) === true && strpos($json['message'], 'Min order amount is') !== false, 'BTCPay, rates service up: connected, minimum amount shown');

// --- the admin is told why the connection failed
$reasons = [
    'wrong API key or Store ID (401)' => [[401, ['message' => 'Unauthorized']], 'the API key or the Store ID was refused', 'HTTP 401: Unauthorized'],
    'store not found (400)' => [[400, ['errors' => [['message' => "Store doesn't exist."]]]], 'the store was not found', 'HTTP 400: Store doesn&#039;t exist.'],
    'too many requests (429)' => [[429, ['message' => 'Too many requests']], 'too many requests', 'HTTP 429'],
    'server error (500)' => [[500, ['error' => 'An error occurred.']], 'answered with an error', 'HTTP 500'],
    'server not reachable' => ['timeout', 'could not be reached', ''],
    'answer that is not a store' => [[200, 'not a store'], 'an unexpected error occurred', ''],
];
foreach ($reasons as $label => [$store, $expected, $detail]) {
    [$json, $raw, $state] = run_case(['store' => $store]);
    $message = (string) ($json['message'] ?? '');
    ok(($json['result'] ?? null) === false && strpos($message, 'EasyDigitalDownloads: API connection is not established: ') === 0 && strpos($message, $expected) !== false && ($detail === '' || strpos($message, $detail) !== false), "status, $label: says \"$expected\"");
    ok(strpos(implode("\n", $state['log'] ?? []), 'the connection check failed (status ' . ((is_array($store) && $store[0] !== 200) ? $store[0] : 0)) !== false, "$label: logged with the HTTP status");
    ok(strpos($raw, 'KEY1') === false && strpos($raw, 'STORE1') === false, "$label: no API key or store ID in the answer or the log");
}

// --- a refused webhook: the API's reason is shown to the admin (escaped) and logged
$refusals = [
    'not HTTPS' => [[400, ['message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url']], '(Webhook: Webhook URL must be a valid HTTPS URL. (HTTP 400))'],
    'not reachable' => [[400, ['message' => 'The provided URL (https://shop.example/index.php?edd-listener=coinsnap) is not reachable. Please ensure that the URL is correct.']], 'is not reachable'],
    'webhook limit' => [[403, ['message' => 'This store has reached its webhook limit']], 'This store has reached its webhook limit (HTTP 403)'],
    'no reason given' => [[500, []], '(Webhook: HTTP 500)'],
    'not reachable (network)' => ['timeout', '(Webhook: the payment server could not be reached)'],
];
foreach ($refusals as $label => [$create, $expected]) {
    [$json, $raw, $state] = run_case(['create' => $create]);
    $message = (string) ($json['message'] ?? '');
    ok(($json['result'] ?? null) === false && strpos($message, 'Coinsnap server is disconnected (Webhook') !== false && strpos($message, $expected) !== false, "webhook refused, $label: the admin sees \"$expected\"");
    ok(strpos(implode("\n", $state['log'] ?? []), 'the webhook could not be registered (status ' . (is_array($create) ? $create[0] : 0)) !== false, "webhook refused, $label: logged with the HTTP status");
}
[$json, $raw, $state] = run_case(['create' => [400, ['message' => '<script>alert(1)</script>' . str_repeat('x & y ', 100)]]]);
$message = (string) ($json['message'] ?? '');
ok(strpos($message, '<') === false && strpos($message, '&amp;') !== false && strlen($message) < 420, 'webhook refused: the reason is escaped plain text of at most 200 characters');
[$json, $raw, $state] = run_case([]);
ok(($json['result'] ?? null) === true && ($state['stored']['id'] ?? null) === '7' && ($state['connected'] ?? null) === true, 'store without webhooks, webhook accepted: connected and stored');

// --- the stored webhook no longer exists on the payment server
[$json, $raw, $state] = run_case(['stored' => $ourWebhook]);
ok(($json['result'] ?? null) === true && ($state['stored']['secret'] ?? null) === 'NEWSECRET' && ($state['connected'] ?? null) === true, 'stored webhook gone on the server: registered again with a new secret, settings say connected');
[$json, $raw, $state] = run_case(['stored' => $ourWebhook, 'create' => [400, ['message' => 'Webhook URL must be a valid HTTPS URL.']]]);
ok(($json['result'] ?? null) === false && strpos((string) ($json['message'] ?? ''), 'disconnected (Webhook') !== false, 'stored webhook gone and it cannot be registered again: settings say disconnected');
ok(array_key_exists('stored', $state) && $state['stored'] === null && ($state['connected'] ?? null) === false, 'stored webhook gone and it cannot be registered again: the stale secret is forgotten, checkout no longer counts as connected');
[$json, $raw, $state] = run_case(['stored' => $ourWebhook, 'get' => [500, ['error' => 'x']]]);
ok(($state['stored']['secret'] ?? null) === 'S1' && ($state['connected'] ?? null) === true, 'webhook lookup fails with 500: the stored secret is kept');
[$json, $raw, $state] = run_case(['stored' => $ourWebhook, 'get' => 'timeout']);
ok(($state['stored']['secret'] ?? null) === 'S1' && strpos((string) ($json['message'] ?? ''), 'could not be reached') !== false, 'webhook lookup times out: the stored secret is kept, status says the server could not be reached');
[$json, $raw, $state] = run_case(['stored' => ['store' => 'btcpay:OTHER'] + $ourWebhook, 'create' => [400, ['message' => 'no']]]);
ok(($state['stored']['secret'] ?? null) === 'S1', 'a record of another provider or store is left alone');
[$json, $raw, $state] = run_case(['stored' => $ourWebhook, 'webhooks' => $onServer]);
ok(($json['result'] ?? null) === true && ($state['stored']['secret'] ?? null) === 'S1' && count(preg_grep('#^POST /webhooks#', $state['http'] ?? [])) === 0, 'stored webhook still on the server: connected, nothing registered');
[$json, $raw, $state] = run_case(['run' => 'checkout', 'stored' => $ourWebhook]);
ok(($json['result'] ?? null) === 'redirect https://pay.example/i/inv1' && count(preg_grep('#/webhooks#', $state['http'] ?? [])) === 0, 'checkout still makes no webhook API call');
