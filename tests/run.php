<?php
// End-to-end test: php tests/run.php   (uses a temporary database and a fake Meta API)
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__);
$tmp  = sys_get_temp_dir() . '/capi_test_' . bin2hex(random_bytes(4));
mkdir($tmp);
$app  = 'http://127.0.0.1:8791';
$env  = getenv() + [
    'APP_DATA_DIR'           => $tmp . '/data',
    'GRAPH_API_BASE'         => 'http://127.0.0.1:8792',
    'MOCK_LOG'               => $tmp . '/meta.log',
    'PHP_CLI_SERVER_WORKERS' => '4', // the simulator calls its own server
];
// Fixtures for the temporary database only.
const TEST_USER = 'admin';
const TEST_PASS = 'local-test-password';

$quiet   = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $tmp . '/server.log', 'a']];
$servers = [
    proc_open([PHP_BINARY, '-S', '127.0.0.1:8791', '-t', $root], $quiet, $p1, $root, $env),
    proc_open([PHP_BINARY, '-S', '127.0.0.1:8792', __DIR__ . '/mock_meta.php'], $quiet, $p2, $root, $env),
];
usleep(700000);
register_shutdown_function(function () use ($servers) {
    foreach ($servers as $server) {
        if (proc_get_status($server)['running']) {
            exec('pkill -P ' . (int) proc_get_status($server)['pid']);
            proc_terminate($server);
        }
    }
});

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    $failures += $ok ? 0 : 1;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
}

function http(string $url, ?string $body = null, array $headers = []): array
{
    global $tmp;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEFILE => $tmp . '/cookies', CURLOPT_COOKIEJAR => $tmp . '/cookies', CURLOPT_FOLLOWLOCATION => true,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch); // writes the cookie jar

    return [$code, $out];
}

function pdo(): PDO
{
    global $tmp;

    return new PDO('sqlite:' . $tmp . '/data/app.sqlite');
}

function val(string $sql): string
{
    return (string) pdo()->query($sql)->fetchColumn();
}

function csrf(string $html): string
{
    preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $m);

    return $m[1] ?? '';
}

function form(string $page, array $fields): array
{
    global $app;
    [, $html] = http("$app/dashboard.php");

    return http("$app/$page", http_build_query($fields + ['csrf' => csrf($html)]));
}

function meta_calls(): array
{
    global $tmp;

    return is_file("$tmp/meta.log") ? array_map(fn ($l) => json_decode($l, true), file("$tmp/meta.log")) : [];
}

function webhook(array $payload, array $headers = [], ?string $token = null): array
{
    global $app;
    $token ??= val("SELECT v FROM settings WHERE k='webhook_token'");

    return http("$app/webhook.php?token=$token", json_encode($payload), array_merge(['Content-Type: application/json'], $headers));
}

function order(string $id, string $status = 'PAID'): array
{
    return [
        'type' => 'PAYMENT_FORM_ORDER_WEBHOOK', 'event_time' => date('c'),
        'data' => [
            'form'  => ['form_url' => 'https://payments.cashfree.com/forms/demo', 'form_currency' => 'INR'],
            'order' => ['order_id' => $id, 'order_amount' => 22.00, 'order_status' => $status, 'transaction_id' => 1021206,
                'customer_details' => ['customer_name' => 'Ravi Kumar Sharma', 'customer_email' => ' Ravi@Example.com ', 'customer_phone' => '09876543210']],
        ],
    ];
}

function status_of(string $orderId): string
{
    usleep(500000); // webhook.php answers before it calls Meta

    return val("SELECT status FROM webhook_logs WHERE order_id='$orderId' ORDER BY id DESC LIMIT 1");
}

echo "Setup and login\n";
[, $html] = http("$app/index.php");
check('first run shows setup', str_contains($html, 'Setup key'));
[, $out] = http("$app/index.php", http_build_query(['csrf' => csrf($html), 'setup_key' => 'wrong', 'username' => TEST_USER, 'password' => TEST_PASS]));
check('wrong setup key refused', str_contains($out, 'Wrong setup key'));
[$code] = http("$app/index.php", http_build_query(['username' => TEST_USER, 'password' => TEST_PASS]));
check('missing CSRF token refused', $code === 403);
$key = trim((string) file_get_contents("$tmp/data/setup_key.txt"));
[, $out] = http("$app/index.php", http_build_query(['csrf' => csrf($html), 'setup_key' => $key, 'username' => TEST_USER, 'password' => TEST_PASS]));
check('admin created and logged in', str_contains($out, 'Webhook URL'));
check('password stored hashed', password_verify(TEST_PASS, val("SELECT v FROM settings WHERE k='admin_hash'")));

echo "Settings and simulator\n";
$settings = ['action' => 'save', 'pixel_id' => '1234567890', 'currency' => 'INR', 'test_event_code' => 'TEST123', 'action_source' => 'website', 'access_token' => 'good-token', 'cashfree_secret' => 'cf-secret'];
[, $out] = form('dashboard.php', $settings);
check('settings saved', str_contains($out, 'Settings saved'));
check('secrets are not printed back', !str_contains($out, 'good-token') && !str_contains($out, 'cf-secret'));
[, $out] = form('dashboard.php', ['action' => 'test']);
check('simulator passes through webhook.php to Meta', str_contains($out, 'Test passed'));
$call = meta_calls()[0] ?? [];
check('uses configured pixel and API version', ($call['uri'] ?? '') === '/v25.0/1234567890/events');
check('test event code sent', ($call['post']['test_event_code'] ?? '') === 'TEST123');

echo "Webhook security\n";
[$code] = webhook(order('X1'), [], 'wrong-token');
check('wrong token gives 401', $code === 401);
[$code] = webhook(order('X2'), ['x-webhook-signature: nope', 'x-webhook-timestamp: 1']);
check('wrong signature gives 401', $code === 401 && status_of('X2') === 'rejected');
[$code] = http("$app/webhook.php");
check('GET gives 405', $code === 405);

$signed = function (array $payload): array {
    $ts = (string) (time() * 1000);

    return ['x-webhook-timestamp: ' . $ts, 'x-webhook-signature: ' . base64_encode(hash_hmac('sha256', $ts . json_encode($payload), 'cf-secret', true))];
};

echo "Real webhook flow\n";
$p = order('ORDER_1');
[$code, $out] = webhook($p, $signed($p));
check('signed webhook gets 200', $code === 200 && $out === '{"ok":true}');
check('Purchase sent', status_of('ORDER_1') === 'success');
$calls = meta_calls();
$event = json_decode(end($calls)['post']['data'], true)[0];
check('email hashed after trim and lowercase', $event['user_data']['em'][0] === hash('sha256', 'ravi@example.com'));
check('phone has country code', $event['user_data']['ph'][0] === hash('sha256', '919876543210'));
check('first and last name hashed', $event['user_data']['fn'][0] === hash('sha256', 'ravi') && $event['user_data']['ln'][0] === hash('sha256', 'sharma'));
check('value, currency, event_id', $event['custom_data']['value'] == 22 && $event['custom_data']['currency'] === 'INR' && $event['event_id'] === 'ORDER_1');
$before = count(meta_calls());
webhook($p, $signed($p));
check('Cashfree retry is not sent twice', status_of('ORDER_1') === 'duplicate' && count(meta_calls()) === $before);
$p = order('ORDER_FAILED', 'FAILED');
webhook($p, $signed($p));
check('unpaid order ignored', status_of('ORDER_FAILED') === 'ignored' && count(meta_calls()) === $before);
$p = ['type' => 'PAYMENT_SUCCESS_WEBHOOK', 'data' => [
    'order' => ['order_id' => 'PG_1', 'order_amount' => 170.00, 'order_currency' => 'INR'],
    'payment' => ['cf_payment_id' => '55', 'payment_status' => 'SUCCESS', 'payment_time' => date('c')],
    'customer_details' => ['customer_name' => 'Asha', 'customer_email' => 'asha@example.com', 'customer_phone' => '+91 98765 00000'],
]];
webhook($p, $signed($p));
check('PAYMENT_SUCCESS_WEBHOOK also works', status_of('PG_1') === 'success');

echo "Failure and retry\n";
form('dashboard.php', ['access_token' => 'bad'] + $settings);
$p = order('ORDER_2');
webhook($p, $signed($p));
check('Meta error is logged as failed', status_of('ORDER_2') === 'failed');
form('dashboard.php', $settings);
[, $out] = form('dashboard.php', ['action' => 'retry', 'id' => val("SELECT id FROM webhook_logs WHERE order_id='ORDER_2'")]);
check('Retry sends it', status_of('ORDER_2') === 'success');
check('email and phone masked in logs', str_contains($out, 'Ra***@Example.com') && str_contains($out, '******3210'));

echo "Token and logout\n";
$old = val("SELECT v FROM settings WHERE k='webhook_token'");
form('dashboard.php', ['action' => 'regenerate']);
[$code] = webhook(order('X3'), [], $old);
check('old token stops working', $code === 401);
form('logout.php', []);
[, $out] = http("$app/dashboard.php");
check('logout protects dashboard', str_contains($out, 'Sign in'));
for ($i = 0; $i < 6; $i++) {
    [, $html] = http("$app/index.php");
    [, $out] = http("$app/index.php", http_build_query(['csrf' => csrf($html), 'username' => TEST_USER, 'password' => 'wrong']));
}
check('brute force is throttled', str_contains($out, 'Too many attempts'));

foreach ($servers as $server) {
    // Stop the worker processes first, otherwise they keep the port busy.
    exec('pkill -P ' . (int) proc_get_status($server)['pid']);
    proc_terminate($server);
}
$log = (string) @file_get_contents("$tmp/server.log");
check('no PHP warnings or errors', !preg_match('/(Warning|Fatal|Deprecated|Notice):/', $log));
if ($failures) {
    echo $log;
}
echo $failures ? "\n$failures FAILED\n" : "\nAll tests passed\n";
exit($failures ? 1 : 0);
