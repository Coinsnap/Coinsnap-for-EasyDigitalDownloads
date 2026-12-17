<?php
// Run: php tests/empty-webhook-list-test.php
// The real Coinsnap API answers GET /stores/{id}/webhooks with 400 {"message":"No webhooks found."} when the store
// has no webhook yet. That is an empty list: the connection check must go on and register the webhook,
// not report "API connection is not established". Every other failure of that call stays an error.
if (PHP_SAPI !== 'cli') {
    exit;
}
define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['opts'] = [];
$GLOBALS['edd'] = ['coinsnap_provider' => 'coinsnap', 'coinsnap_store_id' => 'STORE1', 'coinsnap_api_key' => 'KEY1', 'currency' => 'EUR'];
$GLOBALS['http'] = [];
$GLOBALS['errors'] = [];
$GLOBALS['meta'] = [];

class Easy_Digital_Downloads {}
class CheckoutStopped extends \RuntimeException {}

// The library reads the host with wp_parse_url() (Plugin Check asks for it instead of parse_url()).
if (!function_exists('wp_parse_url')) { function wp_parse_url($url, $component = -1) { return parse_url($url, $component); } }
function add_action(...$a) {}
function add_filter(...$a) {}
function is_admin() { return false; }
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
function esc_html($s) { return (string) $s; }
function esc_html__($s, $d = '') { return $s; }
function __($s, $d = '') { return $s; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function wp_verify_nonce($n, $a) { return $n === 'good'; }
function wp_die(...$a) { throw new CheckoutStopped('die'); }
function edd_insert_payment($d) { return 42; }
function edd_get_payment_meta($id, $k, $s = true) { return $GLOBALS['meta'][$k] ?? ''; }
function edd_update_payment_meta($id, $k, $v) { $GLOBALS['meta'][$k] = $v; }
function edd_record_gateway_error($t, $m, $p = 0) { $GLOBALS['errors'][] = $m; }
function edd_set_error($k, $m) { $GLOBALS['errors'][] = $m; }
function edd_send_back_to_checkout($a = '') { throw new CheckoutStopped('back'); }
function wp_redirect($url) { throw new CheckoutStopped('redirect ' . $url); }
function is_wp_error($r) { return false; }
function wp_strip_all_tags($s) { return strip_tags((string) $s); }
function get_locale() { return 'en_US'; }
function admin_url($p = '') { return 'https://shop.example/wp-admin/' . $p; }
function wp_remote_retrieve_headers($r) { return new class { public function getAll() { return []; } }; }

// Fake Coinsnap API as the real backend behaves; $GLOBALS['list'] overrides the answer to the webhook list call.
$GLOBALS['webhooks'] = [];
$GLOBALS['list'] = null;
function wp_remote_request($url, $args) {
    $GLOBALS['http'][] = $args['method'] . ' ' . $url;
    $r = function ($code, $body) { return ['response' => ['code' => $code], 'body' => json_encode($body)]; };
    if (preg_match('#/webhooks$#', $url) && $args['method'] === 'GET') {
        if ($GLOBALS['list'] !== null) {
            return $r($GLOBALS['list'][0], $GLOBALS['list'][1]);
        }
        return $GLOBALS['webhooks'] ? $r(200, array_values($GLOBALS['webhooks'])) : $r(400, ['message' => 'No webhooks found.']);
    }
    if (preg_match('#/webhooks/(\w+)$#', $url, $m) && $args['method'] === 'GET') {
        return isset($GLOBALS['webhooks'][$m[1]]) ? $r(200, $GLOBALS['webhooks'][$m[1]]) : $r(400, ['message' => "Webhook doesn't exist"]);
    }
    if (preg_match('#/webhooks$#', $url) && $args['method'] === 'POST') {
        $body = json_decode($args['body'], true);
        $GLOBALS['webhooks']['7'] = ['id' => '7', 'enabled' => 1, 'url' => $body['url'], 'events' => ['New']];
        return $r(200, ['id' => '7', 'secret' => 'NEWSECRET', 'url' => $body['url'], 'events' => ['New']]);
    }
    return $r(404, []);
}

require __DIR__ . '/../coinsnap-for-easy-digital-downloads.php';

$fail = 0;
function ok($c, $m) { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fail++; } }
function listResult() {
    try {
        return (new \Coinsnap\Client\Webhook('https://app.coinsnap.io', 'KEY1'))->getWebhooks('STORE1');
    } catch (\Throwable $e) {
        return get_class($e) . ' ' . $e->getCode();
    }
}
$plugin = CoinsnapEDD::getInstance();
$api = ['https://app.coinsnap.io', 'KEY1', 'STORE1'];

// 1. A store without webhooks: an empty list, and the connection check's steps register the webhook.
ok(listResult() === [], 'store without webhooks (400 "No webhooks found."): empty list');
try {
    $exists = $plugin->webhookExists(...$api);
} catch (\Throwable $e) {
    $exists = 'threw ' . get_class($e);
}
ok($exists === false, 'store without webhooks: webhookExists() is false, not an exception');
ok($plugin->registerWebhook(...$api) === true && $plugin->webhookConnected(), 'store without webhooks: the webhook is registered and counts as connected');
ok($plugin->webhookExists(...$api) === true, 'the registered webhook is found on the next check');

// 2. A stored webhook that is gone on a store that again has none: not found, no exception.
$GLOBALS['webhooks'] = [];
try {
    $exists = $plugin->webhookExists(...$api);
} catch (\Throwable $e) {
    $exists = 'threw ' . get_class($e);
}
ok($exists === false, 'stored webhook deleted on the server, store has none: webhookExists() is false');

// 3. Real failures of the list call are still errors.
foreach ([[401, ['message' => 'Unauthorized']], [429, ['message' => 'Too many requests']], [500, ['error' => 'x']], [400, ['message' => 'Store ID is required.']], [404, []]] as $case) {
    $GLOBALS['list'] = $case;
    $result = listResult();
    ok(is_string($result) && substr($result, -3) === (string) $case[0], 'list answers ' . $case[0] . ' ' . json_encode($case[1]) . ': still an exception');
}
$GLOBALS['list'] = [401, ['message' => 'Unauthorized']];
try {
    $plugin->webhookExists(...$api);
    ok(false, 'webhookExists() must throw when the API refuses the key');
} catch (\Throwable $e) {
    ok(true, 'webhookExists() throws when the API refuses the key');
}

echo $fail ? "\n$fail FAILED\n" : "\nALL PASS\n";
exit($fail ? 1 : 0);
