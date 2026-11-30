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
