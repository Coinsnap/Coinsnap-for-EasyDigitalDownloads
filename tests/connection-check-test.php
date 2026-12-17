<?php
// Run: php tests/connection-check-test.php
// The admin connection check (the AJAX handler behind "Connection Status") and what a customer sees when a
// payment can't start. The handler ends with exit(), so every case runs in a child process.
if (PHP_SAPI !== 'cli') {
    exit;
}
define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);

if (($argv[1] ?? '') !== 'child') {
    $fail = 0;
    function ok($c, $m) { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fail++; } }
    // Runs one case in a child process; returns [the answer or null, raw output, state after the run].
    function run_case(array $case) {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=' . (E_ALL & ~E_DEPRECATED) . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg(json_encode($case)) . ' 2>&1', $out);
        $raw = implode("\n", $out);
        // First line: the handler's answer; last line: the state after the run (requests, stored webhook, log).
        $answer = json_decode($out[0] ?? '', true);
        $state = json_decode($out[count($out) - 1] ?? '', true);
        return [is_array($answer) ? $answer : null, $raw, is_array($state) ? $state : []];
    }
    require __DIR__ . '/connection-check-cases.php';
    echo $fail ? "\n$fail FAILED\n" : "\nALL PASS\n";
    exit($fail ? 1 : 0);
}

// ---------------------------------------------------------------- child: one case
$case = json_decode($argv[2], true) + ['provider' => 'coinsnap', 'rates' => 'up', 'store' => [200, ['storeId' => 'STORE1']], 'webhooks' => [], 'list' => null, 'get' => null, 'create' => null, 'stored' => null, 'run' => 'check'];
$GLOBALS['case'] = $case;
$GLOBALS['opts'] = $case['stored'] ? ['edd_settings_coinsnap_webhook' => $case['stored']] : [];
$GLOBALS['edd'] = ['coinsnap_provider' => $case['provider'], 'coinsnap_store_id' => 'STORE1', 'coinsnap_api_key' => 'KEY1', 'currency' => 'EUR',
    'btcpay_server_url' => 'https://btcpay.example', 'btcpay_store_id' => 'STORE1', 'btcpay_api_key' => 'KEY1'];
$GLOBALS['http'] = [];
$GLOBALS['errors'] = [];
$GLOBALS['meta'] = [];
$GLOBALS['webhooks'] = $case['webhooks'];

class Easy_Digital_Downloads {}
class CheckoutStopped extends \RuntimeException {}
class T_WP_Error { public function get_error_message() { return 'cURL error 28: Operation timed out'; } public function get_error_code() { return 'http_request_failed'; } }

// The library reads the host with wp_parse_url() (Plugin Check asks for it instead of parse_url()).
if (!function_exists('wp_parse_url')) { function wp_parse_url($url, $component = -1) { return parse_url($url, $component); } }
function add_action(...$a) {}
function add_filter(...$a) {}
function is_admin() { return true; }
function get_bloginfo($k) { return '6.8'; }
function get_plugins() { return []; }
function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
function add_option($k, $v, $x = '', $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['opts'][$k]); return true; }
function edd_get_option($k, $d = '') { return $GLOBALS['edd'][$k] ?? $d; }
function edd_get_currency() { return 'EUR'; }
function edd_get_success_page_uri() { return 'https://shop.example/success'; }
function home_url($p = '') { return 'https://shop.example/' . ltrim($p, '/'); }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function esc_url_raw($u) { return $u; }
function esc_url($u) { return $u; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_html__($s, $d = '') { return $s; }
function __($s, $d = '') { return $s; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function wp_verify_nonce($n, $a) { return true; }
function current_user_can($c) { return true; }
function wp_send_json_error($v = null, $code = 0) { echo json_encode(['success' => false, 'data' => $v]); exit; }
function wp_die(...$a) { throw new CheckoutStopped('die'); }
function edd_insert_payment($d) { return 42; }
function edd_get_payment_meta($id, $k, $s = true) { return $GLOBALS['meta'][$k] ?? ''; }
function edd_update_payment_meta($id, $k, $v) { $GLOBALS['meta'][$k] = $v; }
function edd_record_gateway_error($t, $m, $p = 0) { $GLOBALS['errors'][] = $m; }
function edd_set_error($k, $m) { $GLOBALS['shown'][] = $m; }
function edd_send_back_to_checkout($a = '') { throw new CheckoutStopped('back'); }
function wp_redirect($url) { throw new CheckoutStopped('redirect ' . $url); }
function is_wp_error($r) { return $r instanceof T_WP_Error; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function get_locale() { return 'en_US'; }
function admin_url($p = '') { return 'https://shop.example/wp-admin/' . $p; }
function wp_remote_retrieve_headers($r) { return new class { public function getAll() { return []; } }; }

// Fake API as the real backend answers; the case can override the answer of each call ('timeout' = no answer).
function wp_remote_request($url, $args) {
    $c = $GLOBALS['case'];
    $GLOBALS['http'][] = $args['method'] . ' ' . preg_replace('#^https://[^/]+/api/v1/stores/STORE1#', '', $url);
    $r = function ($code, $body) { return ['response' => ['code' => $code], 'body' => json_encode($body)]; };
    $answer = function ($spec) use ($r) { return $spec === 'timeout' ? new T_WP_Error() : $r($spec[0], $spec[1]); };
    if (strpos($url, 'coingecko') !== false) {
        if ($c['rates'] === 'timeout') { return new T_WP_Error(); }
        if ($c['rates'] === 'limited') { return $r(429, ['status' => ['error_code' => 429]]); }
        return $r(200, ['rates' => ['btc' => ['value' => 1], 'eur' => ['value' => 60000]]]);
    }
    if (substr($url, -16) === '/payment-methods') { return $r(200, [['paymentMethodId' => 'BTC-LN', 'enabled' => true]]); }
    if (strpos($url, '/rates?') !== false) { return $r(200, [['currencyPair' => 'BTC_EUR', 'rate' => '60000']]); }
    if (preg_match('#/stores/STORE1$#', $url)) { return $answer($c['store']); }
    if (preg_match('#/webhooks$#', $url) && $args['method'] === 'GET') {
        if ($c['list'] !== null) { return $answer($c['list']); }
        return $GLOBALS['webhooks'] ? $r(200, array_values($GLOBALS['webhooks'])) : $r(400, ['message' => 'No webhooks found.']);
    }
    if (preg_match('#/webhooks/(\w+)$#', $url, $m) && $args['method'] === 'GET') {
        if ($c['get'] !== null) { return $answer($c['get']); }
        return isset($GLOBALS['webhooks'][$m[1]]) ? $r(200, $GLOBALS['webhooks'][$m[1]]) : $r(400, ['message' => "Webhook doesn't exist"]);
    }
    if (preg_match('#/webhooks$#', $url) && $args['method'] === 'POST') {
        if ($c['create'] !== null) { return $answer($c['create']); }
        $body = json_decode($args['body'], true);
        $GLOBALS['webhooks']['7'] = ['id' => '7', 'enabled' => 1, 'url' => $body['url'], 'events' => ['New']];
        return $r(200, ['id' => '7', 'secret' => 'NEWSECRET', 'url' => $body['url'], 'events' => ['New']]);
    }
    if (preg_match('#/invoices$#', $url)) { return $r(200, ['id' => 'inv1', 'checkoutLink' => 'https://pay.example/i/inv1']); }
    return $r(404, []);
}
// sleep() between the retries of a rate-limited rates call: no waiting in the test.
eval('namespace Coinsnap\Client; function sleep($s) { return 0; }');
ini_set('error_log', '/dev/null');

require __DIR__ . '/../coinsnap-for-easy-digital-downloads.php';
$plugin = CoinsnapEDD::getInstance();

// The state after the run, appended to the handler's JSON by the shutdown function.
register_shutdown_function(function () {
    echo "\n" . json_encode(['http' => $GLOBALS['http'], 'stored' => $GLOBALS['opts']['edd_settings_coinsnap_webhook'] ?? null, 'log' => $GLOBALS['errors'], 'connected' => CoinsnapEDD::getInstance()->webhookConnected()]);
});

if ($case['run'] === 'checkout') {
    $data = [
        'gateway_nonce' => 'good', 'price' => 10.0, 'date' => '2026-11-18 10:00:00', 'user_email' => 'b@example.com', 'purchase_key' => 'k', 'tax' => 0,
        'downloads' => [], 'cart_details' => [], 'buy_now' => false, 'post_data' => ['edd-gateway' => 'coinsnap'],
        'user_info' => ['email' => 'b@example.com', 'first_name' => 'A', 'last_name' => 'B'],
    ];
    try {
        $plugin->coinsnap_payment($data);
        $result = 'none';
    } catch (CheckoutStopped $e) {
        $result = $e->getMessage();
    }
    echo json_encode(['result' => $result, 'shown' => $GLOBALS['shown'] ?? []]);
    exit;
}
$plugin->coinsnapConnectionHandler();
