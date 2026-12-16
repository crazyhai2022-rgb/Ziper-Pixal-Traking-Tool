<?php
// End-to-end test: php tests/run.php   (uses a temporary database and a fake Meta API)
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

date_default_timezone_set('Asia/Kolkata'); // same clock as the app, so "today" matches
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

function webhook(array $payload, array $headers = [], ?string $token = null, int $project = 1): array
{
    global $app;
    $token ??= val("SELECT webhook_token FROM projects WHERE id=$project");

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

function status_of(string $orderId, int $project = 1): string
{
    usleep(500000); // webhook.php answers before it calls Meta

    return val("SELECT status FROM webhook_logs WHERE order_id='$orderId' AND project_id=$project ORDER BY id DESC LIMIT 1");
}

echo "Setup and login\n";
[, $html] = http("$app/login.php");
check('first run shows setup', str_contains($html, 'Setup key'));
[, $out] = http("$app/login.php", http_build_query(['csrf' => csrf($html), 'setup_key' => 'wrong', 'username' => TEST_USER, 'password' => TEST_PASS]));
check('wrong setup key refused', str_contains($out, 'Wrong setup key'));
[$code] = http("$app/login.php", http_build_query(['username' => TEST_USER, 'password' => TEST_PASS]));
check('missing CSRF token refused', $code === 403);
$key = trim((string) file_get_contents("$tmp/data/setup_key.txt"));
[, $out] = http("$app/login.php", http_build_query(['csrf' => csrf($html), 'setup_key' => $key, 'username' => TEST_USER, 'password' => TEST_PASS]));
check('admin created and logged in', str_contains($out, 'Payment history'));
check('password stored hashed', password_verify(TEST_PASS, val("SELECT v FROM settings WHERE k='admin_hash'")));

echo "Settings and simulator\n";
$settings = ['action' => 'save', 'name' => 'Client A', 'pixel_id' => '1234567890', 'currency' => 'INR', 'test_event_code' => 'TEST123', 'action_source' => 'website', 'access_token' => 'good-token', 'cashfree_secret' => 'cf-secret'];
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

echo "Multiple projects\n";
[, $out] = form('dashboard.php', ['action' => 'new_project', 'name' => 'Client B']);
check('second project created', str_contains($out, 'Project created') && val('SELECT COUNT(*) FROM projects') === '2');
check('each project has its own token', val('SELECT COUNT(DISTINCT webhook_token) FROM projects') === '2');
$b = ['p' => '2', 'action' => 'save', 'name' => 'Client B', 'pixel_id' => '9999999', 'currency' => 'INR', 'test_event_code' => 'TESTB', 'action_source' => 'website', 'access_token' => 'b-token', 'cashfree_secret' => ''];
[, $out] = form('dashboard.php', $b);
check('project B settings saved separately', val('SELECT pixel_id FROM projects WHERE id=2') === '9999999' && val('SELECT pixel_id FROM projects WHERE id=1') === '1234567890');
$before = count(meta_calls());
webhook(order('ORDER_1'), [], null, 2); // same order id as project A's ORDER_1
check('same order id is sent again for another project', status_of('ORDER_1', 2) === 'success' && count(meta_calls()) === $before + 1);
$calls = meta_calls();
$call  = end($calls);
check('project B uses its own pixel and token', $call['uri'] === '/v25.0/9999999/events' && $call['post']['access_token'] === 'b-token' && $call['post']['test_event_code'] === 'TESTB');
check('logs stay in their own project', val("SELECT COUNT(*) FROM webhook_logs WHERE project_id=2") === '1' && val("SELECT COUNT(*) FROM webhook_logs WHERE order_id='ORDER_1' AND project_id=1 AND status='success'") === '1');
[, $out] = http("$app/dashboard.php?p=2&tab=logs");
check('logs page renders completely', str_contains($out, '</html>'));
check('dashboard shows only project B logs', str_contains($out, 'ORDER_1') && !str_contains($out, 'ORDER_2') && str_contains($out, 'Client A') && str_contains($out, 'Client B'));
$p = order('ORDER_A_ONLY');
webhook($p, $signed($p), null, 1);
check('project A still works after adding B', status_of('ORDER_A_ONLY', 1) === 'success');
[, $out] = form('dashboard.php', ['p' => '2', 'action' => 'test']);
check('simulator works inside project B', str_contains($out, 'Test passed') && val("SELECT COUNT(*) FROM webhook_logs WHERE project_id=2 AND source='simulator'") === '1');
$bToken = val('SELECT webhook_token FROM projects WHERE id=2');
[, $out] = form('dashboard.php', ['p' => '2', 'action' => 'delete_project']);
[$code] = webhook(order('X9'), [], $bToken);
check('deleted project: token dead, logs and events removed', $code === 401 && val('SELECT COUNT(*) FROM projects') === '1'
    && val('SELECT COUNT(*) FROM webhook_logs WHERE project_id=2') === '0' && val("SELECT COUNT(*) FROM sent_events WHERE event_id LIKE '2|%'") === '0');
check('project A untouched by the delete', val("SELECT COUNT(*) FROM webhook_logs WHERE project_id=1") !== '0' && val("SELECT COUNT(*) FROM sent_events WHERE event_id LIKE '1|%'") !== '0');
[, $out] = form('dashboard.php', ['p' => '1', 'action' => 'delete_project']);
check('last project cannot be deleted', val('SELECT COUNT(*) FROM projects') === '1');

echo "Payment report\n";
$today = date('Y-m-d');
$sum   = fn (): float => (float) val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE project_id=1");
$n     = (int) val('SELECT COUNT(*) FROM payments WHERE project_id=1');
$total = $sum();
check('real paid orders are counted once, failed and test ones not', val("SELECT COUNT(*) FROM payments WHERE order_id='ORDER_1' AND project_id=1") === '1'
    && val("SELECT COUNT(*) FROM payments WHERE order_id IN ('ORDER_FAILED', 'X2') OR order_id LIKE 'TEST_%'") === '0');
$p = order('=cmd|calc');
$p['data']['order']['customer_details']['customer_name'] = '=HYPERLINK("x")';
webhook($p, $signed($p));
usleep(500000);
$p = order('SAMPLE_1');
$p['data']['form']['form_url'] = 'https://payments-test.cashfree.com/forms/webhook-trial-1';
webhook($p, $signed($p));
usleep(500000);
check('Cashfree sample webhook is not money', (int) val('SELECT COUNT(*) FROM payments WHERE project_id=1') === $n + 1 && $sum() === $total + 22);
[, $out] = http("$app/dashboard.php?p=1");
check('dashboard shows today, week and month totals', str_contains($out, 'This week') && str_contains($out, '₹' . number_format($sum(), 2)));
$todayCount = (int) val('SELECT COUNT(*) FROM payments WHERE project_id=1');
check('today shows transaction count and recent payments', str_contains($out, "$todayCount transactions") && str_contains($out, 'Payment history')
    && str_contains($out, '=HYPERLINK(&quot;x&quot;)') && str_contains($out, '✓ Successful'));
[, $out] = http("$app/dashboard.php?p=1&from=2000-01-01&to=2000-01-31");
check('custom date range filters', str_contains($out, 'No payments in these dates'));
[$code, $csv] = http("$app/report.php?p=1&from=$today&to=$today");
check('CSV report downloads with rows and total', $code === 200 && str_contains($csv, 'ORDER_1') && str_contains($csv, 'Total amount') && str_contains($csv, number_format($sum(), 2, '.', '')));
check('spreadsheet formulas are neutralised', str_contains($csv, "'=HYPERLINK") && str_contains($csv, "'=cmd|calc"));
[, $csv] = http("$app/report.php?p=1&from=$today&to=$today&type=daily");
check('day-wise summary downloads', str_contains($csv, "$today," . val('SELECT COUNT(*) FROM payments WHERE project_id=1') . ','));
$before = val('SELECT COUNT(*) FROM payments');
form('dashboard.php', ['p' => '1', 'action' => 'clear_logs']);
check('clearing logs keeps the money report', val('SELECT COUNT(*) FROM payments') === $before && val('SELECT COUNT(*) FROM webhook_logs WHERE project_id=1') === '0');
$p = order('AFTER_CLEAR');
webhook($p, $signed($p));
usleep(500000);
pdo()->exec("DELETE FROM payments; DELETE FROM settings WHERE k = 'payments_backfilled'");
http("$app/dashboard.php");
check('older webhooks are filled into the report once', val("SELECT group_concat(order_id) FROM payments") === 'AFTER_CLEAR' && val('SELECT meta_sent FROM payments') === '1');

echo "Automatic retry\n";
$stuck = function (string $id, string $status, int $age, int $tries = 0, ?array $payload = null): void {
    pdo()->prepare('INSERT INTO webhook_logs (project_id, received_at, source, order_id, status, raw_payload, retry_count) VALUES (1, ?, ?, ?, ?, ?, ?)')
        ->execute([time() - $age, 'cashfree', $id, $status, json_encode($payload ?? order($id)), $tries]);
};
$trigger = function (string $id) use ($signed): void {
    $p = order($id);
    webhook($p, $signed($p));
    usleep(1500000);
};
$stuck('STUCK_1', 'received', 600);
$stuck('STUCK_2', 'failed', 3600);
$stuck('TOO_NEW', 'received', 30);
$stuck('TOO_OLD', 'received', 7 * 86400);
$stuck('GAVE_UP', 'failed', 3600, 5);
$sample = order('SAMPLE_STUCK');
$sample['data']['form']['form_url'] = 'https://payments-test.cashfree.com/forms/webhook-trial-1';
$stuck('SAMPLE_STUCK', 'failed', 3600, 0, $sample);
$trigger('TRIGGER_1');
check('stuck and failed payments are sent again', status_of('STUCK_1') === 'success' && status_of('STUCK_2') === 'success');
$trigger('TRIGGER_2');
check('new, old, given-up and sample rows are left alone', status_of('TOO_NEW') === 'received' && status_of('TOO_OLD') === 'received'
    && status_of('GAVE_UP') === 'failed' && status_of('SAMPLE_STUCK') === 'failed');
pdo()->exec("UPDATE webhook_logs SET status = 'failed', retried_at = " . time() . " WHERE order_id = 'STUCK_1'");
$trigger('TRIGGER_3');
check('next try waits before running again', val("SELECT status || retry_count FROM webhook_logs WHERE order_id='STUCK_1'") === 'failed1');

echo "Profile and search\n";
[, $out] = form('dashboard.php', ['p' => '1', 'action' => 'save', 'name' => 'Renamed Shop', 'avatar' => '7']);
check('project can be renamed and given a photo', val('SELECT name || avatar FROM projects WHERE id=1') === 'Renamed Shop7' && str_contains($out, 'Renamed Shop') && str_contains($out, 'aria-label="Ira"'));
check('profile save keeps other settings', val('SELECT pixel_id FROM projects WHERE id=1') === '1234567890' && val('SELECT access_token FROM projects WHERE id=1') !== '');
[, $out] = http("$app/dashboard.php?p=1&q=AFTER_CLEAR");
check('payment history can be searched', str_contains($out, 'AFTER_CLEAR') && !str_contains($out, 'TRIGGER_1'));
[, $out] = http("$app/dashboard.php?p=1&q=%25zzz");
check('search text is not a wildcard', str_contains($out, 'Nothing matches'));

echo "Razorpay\n";
[, $out] = form('dashboard.php', ['action' => 'new_project', 'name' => 'Razor Shop', 'gateway' => 'razorpay']);
$rp = (int) val("SELECT id FROM projects WHERE name='Razor Shop'");
check('razorpay project created', val("SELECT gateway FROM projects WHERE id=$rp") === 'razorpay' && str_contains($out, 'payment.captured'));
form('dashboard.php', ['p' => (string) $rp, 'action' => 'save', 'pixel_id' => '7777', 'access_token' => 'rp-token', 'razorpay_secret' => 'rp-secret', 'test_event_code' => 'TESTRP', 'action_source' => 'website']);
$rzp = function (string $event, string $id, string $status = 'captured', array $extra = []): array {
    return ['entity' => 'event', 'event' => $event, 'created_at' => time(), 'payload' => ['payment' => ['entity' => [
        'id' => 'pay_' . $id, 'order_id' => 'order_' . $id, 'amount' => 12550, 'currency' => 'INR', 'status' => $status,
        'email' => 'Buyer@Example.com', 'contact' => '+919812345678', 'notes' => [], 'created_at' => time() - 5,
    ]]] + $extra];
};
$sign = fn (array $p, string $secret = 'rp-secret'): array => ['X-Razorpay-Signature: ' . hash_hmac('sha256', (string) json_encode($p, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), $secret)];
$p = $rzp('payment.captured', 'A1');
[$code] = webhook($p, $sign($p, 'wrong'), null, $rp);
check('wrong razorpay signature gives 401', $code === 401);
[$code] = webhook($p, $sign($p), null, $rp);
usleep(700000);
$calls = meta_calls();
$call  = end($calls);
$sent  = json_decode($call['post']['data'], true)[0];
check('razorpay payment reaches its own pixel', $code === 200 && status_of('order_A1', $rp) === 'success' && $call['uri'] === '/v25.0/7777/events');
check('paise become rupees and PII is hashed', $sent['custom_data']['value'] === 125.5 && $sent['user_data']['em'][0] === hash('sha256', 'buyer@example.com') && $sent['user_data']['ph'][0] === hash('sha256', '919812345678'));
$before = count(meta_calls());
$p = $rzp('payment_link.paid', 'A1', 'captured', ['payment_link' => ['entity' => ['customer' => ['name' => 'Link Buyer']]]]);
webhook($p, $sign($p), null, $rp);
usleep(700000);
check('second event for the same payment is not counted or sent twice', count(meta_calls()) === $before
    && val("SELECT COUNT(*) || name || gateway FROM payments WHERE project_id=$rp") === '1Link Buyerrazorpay');
$p = $rzp('payment.failed', 'A2', 'failed');
webhook($p, $sign($p), null, $rp);
usleep(500000);
check('failed payment ignored', status_of('order_A2', $rp) === 'ignored');
$p = order('CF_ON_RAZOR');
[$code] = webhook($p, $sign($p), null, $rp);
check('cashfree webhook on a razorpay project is refused', $code === 400 && val("SELECT COUNT(*) FROM payments WHERE order_id='CF_ON_RAZOR'") === '0');
[$code] = webhook($rzp('payment.captured', 'B1'), [], null, 1);
check('razorpay webhook cannot enter a cashfree project', $code === 400 && val("SELECT COUNT(*) FROM payments WHERE order_id='order_B1'") === '0');
[, $out] = form('dashboard.php', ['p' => (string) $rp, 'action' => 'test']);
check('razorpay test button works and is not counted as money', str_contains($out, 'Test passed') && val("SELECT COUNT(*) FROM payments WHERE project_id=$rp") === '1');
[, $csv] = http("$app/report.php?p=$rp&from=$today&to=$today");
check('report names the gateway', str_contains($csv, 'Razorpay') && str_contains($csv, '125.50'));
form('dashboard.php', ['p' => (string) $rp, 'action' => 'delete_project']);

echo "Accounts\n";
$jar = $tmp . '/cookies';
[, $out] = http("$app/dashboard.php?p=1");
check('admin sees the admin panel link', str_contains($out, 'admin.php'));
[$code, $out] = http("$app/admin.php");
check('admin panel opens for admin', $code === 200 && str_contains($out, 'New sign ups'));
check('existing projects belong to the admin', val('SELECT COUNT(*) FROM projects WHERE user_id <> 1') === '0');
rename($jar, "$jar.admin");
[, $html] = http("$app/index.php");
check('public home page shows the website', str_contains($html, 'SkyPayTrack') && str_contains($html, 'signup.php'));
[, $html] = http("$app/signup.php");
$person = ['name' => 'New Person', 'email' => 'New@Example.com', 'category' => 'E-commerce', 'password' => 'another-test-pass'];
[, $out] = http("$app/signup.php", http_build_query(['csrf' => csrf($html), 'password' => 'short'] + $person));
check('short password refused', str_contains($out, 'at least 8') && val('SELECT COUNT(*) FROM users') === '1');
[, $out] = http("$app/signup.php", http_build_query(['csrf' => csrf($html)] + $person));
$other = (int) val("SELECT id FROM users WHERE email='new@example.com'");
check('sign up creates the account with category and logs in', $other > 1 && val("SELECT category FROM users WHERE id=$other") === 'E-commerce' && str_contains($out, 'Payment history'));
check('password is hashed', password_verify('another-test-pass', val("SELECT password_hash FROM users WHERE id=$other")));
check('new user gets an empty project of their own', val("SELECT COUNT(*) FROM projects WHERE user_id=$other") === '1' && !str_contains($out, 'Renamed Shop') && !str_contains($out, 'TRIGGER_1'));
$theirs = val('SELECT webhook_token FROM projects WHERE id=1');
foreach (['home', 'settings', 'logs'] as $tabName) {
    [, $out] = http("$app/dashboard.php?p=1&tab=$tabName");
    check("new user cannot read someone else's $tabName", !str_contains($out, $theirs) && !str_contains($out, 'Renamed Shop') && !str_contains($out, 'TRIGGER_1') && !str_contains($out, '1234567890'));
}
[$code, $out] = http("$app/report.php?p=1&from=2000-01-01&to=2100-01-01");
check("new user cannot download someone else's report", $code === 404 && !str_contains($out, 'Order ID'));
foreach (['save' => ['name' => 'Hacked'], 'regenerate' => [], 'clear_logs' => [], 'delete_project' => [], 'test' => []] as $action => $extra) {
    [$code] = form('dashboard.php', ['p' => '1', 'action' => $action] + $extra);
    check("new user cannot $action someone else's project", $code === 403);
}
check('that project is unchanged', val("SELECT name || webhook_token FROM projects WHERE id=1") === 'Renamed Shop' . $theirs);
[$code] = http("$app/admin.php");
check('admin panel is closed to normal users', $code === 403);
[$code] = form('admin.php', ['action' => 'password', 'id' => '1', 'password' => 'stolen-password']);
check('normal user cannot change the admin password', $code === 403);
rename($jar, "$jar.user");
rename("$jar.admin", $jar);
form('admin.php', ['action' => 'block', 'id' => (string) $other]);
rename($jar, "$jar.admin");
rename("$jar.user", $jar);
[, $out] = http("$app/dashboard.php");
check('blocked user is signed out', str_contains($out, 'Sign in to your dashboard'));
rename("$jar.admin", $jar);
form('admin.php', ['action' => 'signups', 'open' => '0']);
rename($jar, "$jar.admin");
@unlink($jar);
[, $out] = http("$app/signup.php");
check('closed sign ups show no form', str_contains($out, 'sign ups are closed') && !str_contains($out, 'name="password"'));
@unlink($jar);
rename("$jar.admin", $jar);

echo "Token and logout\n";
$old = val("SELECT webhook_token FROM projects WHERE id=1");
form('dashboard.php', ['action' => 'regenerate']);
[$code] = webhook(order('X3'), [], $old);
check('old token stops working', $code === 401);
form('logout.php', []);
[, $out] = http("$app/dashboard.php");
check('logout protects dashboard', str_contains($out, 'Sign in to your dashboard'));
[, $out] = http("$app/report.php?p=1");
check('report needs login', str_contains($out, 'Sign in to your dashboard') && !str_contains($out, 'Order ID'));
for ($i = 0; $i < 6; $i++) {
    [, $html] = http("$app/login.php");
    [, $out] = http("$app/login.php", http_build_query(['csrf' => csrf($html), 'username' => TEST_USER, 'password' => 'wrong']));
}
check('brute force is throttled', str_contains($out, 'Too many attempts'));

echo "Upgrade from the single-project version\n";
$legacyDir = $tmp . '/legacy';
mkdir($legacyDir);
$old = new PDO('sqlite:' . $legacyDir . '/app.sqlite');
$old->exec('CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
$old->exec('CREATE TABLE webhook_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, received_at INTEGER NOT NULL, source TEXT NOT NULL, event_type TEXT, order_id TEXT, payment_id TEXT, amount REAL, currency TEXT, email_masked TEXT, phone_masked TEXT, status TEXT NOT NULL, message TEXT, raw_payload TEXT, capi_request TEXT, capi_response TEXT, http_code INTEGER)');
$old->exec('CREATE TABLE sent_events (event_id TEXT PRIMARY KEY, state TEXT NOT NULL, updated_at INTEGER NOT NULL)');
$old->exec('CREATE TABLE login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');
foreach (['webhook_token' => 'oldtoken123', 'app_key' => 'oldkey', 'pixel_id' => '555', 'access_token' => 'old-access', 'cashfree_secret' => 'old-secret',
    'test_event_code' => '', 'currency' => 'USD', 'action_source' => 'other', 'admin_user' => 'admin', 'admin_hash' => password_hash(TEST_PASS, PASSWORD_DEFAULT)] as $k => $v) {
    $old->prepare('INSERT INTO settings VALUES (?, ?)')->execute([$k, $v]);
}
$old->exec("INSERT INTO webhook_logs (received_at, source, status) VALUES (1, 'cashfree', 'success')");
$old->exec("INSERT INTO sent_events VALUES ('OLD_ORDER', 'sent', 1)");
unset($old);

$script = 'define("APP", true); require "db.php"; require "capi.php"; $p = project(1); '
    . 'echo json_encode([$p["name"], $p["webhook_token"], $p["pixel_id"], $p["access_token"], $p["cashfree_secret"], $p["currency"], $p["action_source"], '
    . '(int) db()->query("SELECT project_id FROM webhook_logs")->fetchColumn(), (bool) db()->query("SELECT 1 FROM sent_events WHERE event_id = \'1|OLD_ORDER\'")->fetchColumn(), '
    . 'claim_event("1|OLD_ORDER"), count(projects(1))]);';
$result = json_decode((string) shell_exec('cd ' . escapeshellarg($root) . ' && APP_DATA_DIR=' . escapeshellarg($legacyDir) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1'), true);
check('old token, pixel, secrets and currency move into project 1', $result && array_slice($result, 1, 6) === ['oldtoken123', '555', 'old-access', 'old-secret', 'USD', 'other']);
check('upgraded project stays on Cashfree with a photo', str_contains((string) shell_exec('cd ' . escapeshellarg($root) . ' && APP_DATA_DIR=' . escapeshellarg($legacyDir) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("APP", true); require "db.php"; $p = project(1); echo $p["gateway"] . $p["avatar"];')), 'cashfree0'));
check('old logs and sent events belong to project 1', $result && $result[7] === 1 && $result[8] === true);
check('old orders are still not sent twice', $result && $result[9] === false && $result[10] === 1);

foreach ($servers as $server) {
    // Stop the worker processes first, otherwise they keep the port busy.
    exec('pkill -P ' . (int) proc_get_status($server)['pid']);
    proc_terminate($server);
}
$log = (string) @file_get_contents("$tmp/server.log");
check('no PHP warnings or errors', !preg_match('/(Warning|Fatal error|Deprecated|Notice):/', $log));
if ($failures) {
    echo $log;
}
echo $failures ? "\n$failures FAILED\n" : "\nAll tests passed\n";
exit($failures ? 1 : 0);
