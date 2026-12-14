<?php
/** Admin dashboard: one tab per project (website / client) with its own webhook URL, settings, test and logs. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/capi.php';

start_app_session();

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = [$type, $message];
}

function save_settings(int $id): void
{
    $name     = mb_substr(post('name'), 0, 60);
    $pixel    = post('pixel_id');
    $currency = strtoupper(post('currency'));
    $source   = post('action_source');

    if ($name === '') {
        flash('error', 'Project name cannot be empty. Nothing was saved.');

        return;
    }
    if ($pixel !== '' && !ctype_digit($pixel)) {
        flash('error', 'Pixel ID must contain digits only. Nothing was saved.');

        return;
    }
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        flash('error', 'Currency must be a 3 letter code like INR. Nothing was saved.');

        return;
    }
    $fields = [
        'name'            => $name,
        'pixel_id'        => $pixel,
        'currency'        => $currency,
        'test_event_code' => post('test_event_code'),
        'action_source'   => in_array($source, ['website', 'system_generated', 'other'], true) ? $source : 'website',
    ];
    // Secret fields are never printed back: empty means "keep the saved value".
    foreach (['access_token', 'cashfree_secret'] as $key) {
        if (isset($_POST['clear_' . $key])) {
            $fields[$key] = '';
        } elseif (post($key) !== '') {
            $fields[$key] = post($key);
        }
    }
    update_project($id, $fields);
    flash('ok', 'Settings saved.');
}

/** Send a realistic Payment Form webhook to this project's own webhook URL. */
function run_simulator(array $project): void
{
    if ($project['test_event_code'] === '' && !isset($_POST['send_live'])) {
        flash('error', 'Add a Meta Test Event Code first, or tick the box to send a real (live) test purchase.');

        return;
    }

    $raw = (string) json_encode([
        'data' => [
            'form'  => [
                'form_id'       => 'test-form',
                'form_url'      => 'https://payments.cashfree.com/forms/test-form',
                'form_currency' => $project['currency'],
            ],
            'order' => [
                'order_amount'     => 499.00,
                'order_id'         => 'TEST_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)),
                'order_status'     => 'PAID',
                'transaction_id'   => random_int(1000000, 9999999),
                'customer_details' => [
                    'customer_name'  => 'Test Customer',
                    'customer_email' => 'test.customer@example.com',
                    'customer_phone' => '9999999999',
                ],
            ],
        ],
        'event_time' => date('c'),
        'type'       => 'PAYMENT_FORM_ORDER_WEBHOOK',
    ], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

    $headers = [
        'Content-Type: application/json',
        'X-Simulator-Signature: ' . hash_hmac('sha256', $raw, setting('app_key')),
    ];
    if ($project['cashfree_secret'] !== '') {
        $timestamp = (string) (time() * 1000);
        $headers[] = 'x-webhook-timestamp: ' . $timestamp;
        $headers[] = 'x-webhook-signature: ' . cashfree_signature($raw, $timestamp, (string) $project['cashfree_secret']);
    }

    session_write_close(); // do not hold the session lock during the HTTP call
    $ch = curl_init(webhook_url($project));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $raw,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 40,
    ]);
    $body  = curl_exec($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    session_start();

    $result = is_string($body) ? json_decode($body, true) : null;
    $_SESSION['test_result'] = [
        'webhook_http_code' => $code,
        'webhook_response'  => $result ?? ($body === false ? 'cURL error: ' . $error : substr((string) $body, 0, 2000)),
    ];
    if (($result['status'] ?? '') === 'success') {
        flash('ok', 'Test passed: Meta received the Purchase event.');
    } else {
        flash('error', 'Test failed. See the exact response below.');
    }
}

// Which project is open. An unknown id falls back to the first project.
$requested = (int) ($_POST['p'] ?? $_GET['p'] ?? 0);
$current   = project($requested) ?? projects()[0];
$pid       = (int) $current['id'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $goto = $pid;
    switch (post('action')) {
        case 'new_project':
            $name = mb_substr(post('name'), 0, 60);
            if ($name === '') {
                flash('error', 'Give the project a name, for example the website or client name.');
            } else {
                $goto = create_project($name);
                flash('ok', 'Project created. Copy its webhook URL into Cashfree, then add its Pixel ID and token.');
            }
            break;
        case 'save':
            save_settings($pid);
            break;
        case 'regenerate':
            regenerate_token($pid);
            flash('ok', 'New token created. Update the webhook URL in Cashfree now; the old URL no longer works.');
            break;
        case 'test':
            run_simulator($current);
            break;
        case 'retry':
            $stmt = db()->prepare("SELECT id FROM webhook_logs WHERE id = ? AND project_id = ? AND status IN ('failed', 'received')");
            $stmt->execute([(int) post('id'), $pid]);
            if ($id = $stmt->fetchColumn()) {
                $result = process_log((int) $id);
                flash($result['status'] === 'success' ? 'ok' : 'error', $result['message']);
            }
            break;
        case 'clear_logs':
            db()->prepare('DELETE FROM webhook_logs WHERE project_id = ?')->execute([$pid]);
            flash('ok', 'Logs cleared.');
            break;
        case 'delete_project':
            if (count(projects()) > 1) {
                delete_project($pid);
                $goto = (int) projects()[0]['id'];
                flash('ok', 'Project "' . $current['name'] . '" deleted.');
            } else {
                flash('error', 'You need at least one project.');
            }
            break;
    }
    header('Location: dashboard.php?p=' . $goto);
    exit;
}

$flash      = $_SESSION['flash'] ?? null;
$testResult = $_SESSION['test_result'] ?? null;
unset($_SESSION['flash'], $_SESSION['test_result']);

backfill_payments();

// Report period: chosen dates, or this month by default.
$presets = period_presets();
$from    = clean_date($_GET['from'] ?? null, $presets['This month'][0]);
$to      = clean_date($_GET['to'] ?? null, $presets['This month'][1]);
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$periodRows   = payment_rows($pid, $from, $to);
$periodTotals = payment_totals($pid, $from, $to);
$periodDays   = daily_totals($periodRows);
$maxDay       = $periodDays ? max(array_column($periodDays, 'total')) : 0;
$query        = 'p=' . $pid . '&from=' . $from . '&to=' . $to;

$allProjects = projects();
$logs        = db()->prepare('SELECT * FROM webhook_logs WHERE project_id = ? ORDER BY id DESC LIMIT 50');
$logs->execute([$pid]);
$logs = $logs->fetchAll();

// Small numbers on each project tab: purchases sent today, and failures in the last 7 days.
$stats = [];
$since = db()->prepare("SELECT project_id,
    SUM(CASE WHEN status = 'success' AND received_at >= ? AND source = 'cashfree' THEN 1 ELSE 0 END) AS ok_today,
    SUM(CASE WHEN status IN ('failed', 'rejected') AND received_at >= ? AND source = 'cashfree' THEN 1 ELSE 0 END) AS bad_week
    FROM webhook_logs GROUP BY project_id");
$since->execute([strtotime('today'), time() - 7 * 86400]);
foreach ($since->fetchAll() as $row) {
    $stats[(int) $row['project_id']] = $row;
}

$pretty = static function (?string $json): string {
    if ($json === null || $json === '') {
        return '—';
    }
    $data = json_decode($json);

    return $data === null ? $json : (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};

$badge = [
    'success'   => 'bg-green-100 text-green-800',
    'failed'    => 'bg-red-100 text-red-800',
    'rejected'  => 'bg-red-100 text-red-800',
    'received'  => 'bg-amber-100 text-amber-800',
    'duplicate' => 'bg-slate-200 text-slate-700',
    'ignored'   => 'bg-slate-200 text-slate-700',
];

$card  = 'rounded-2xl bg-white p-6 shadow-sm';
$input = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200';
$btn   = 'rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700';
$btn2  = 'rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold hover:bg-slate-50';
$pre   = 'max-h-72 overflow-auto rounded-lg bg-slate-900 p-3 text-xs text-slate-100';

$hidden = csrf_field() . '<input type="hidden" name="p" value="' . $pid . '">';

page_header($current['name'] . ' · Dashboard');
?>
<header class="border-b bg-white">
  <div class="mx-auto flex max-w-5xl items-center justify-between px-4 py-3">
    <h1 class="font-bold">Cashfree → Meta CAPI</h1>
    <form method="post" action="logout.php"><?= csrf_field() ?><button class="<?= $btn2 ?>">Logout</button></form>
  </div>
</header>

<main class="mx-auto max-w-5xl space-y-6 px-4 py-6">
  <nav class="flex flex-wrap items-center gap-2" aria-label="Projects">
    <?php foreach ($allProjects as $item): $active = (int) $item['id'] === $pid; $st = $stats[(int) $item['id']] ?? null; ?>
      <a href="dashboard.php?p=<?= (int) $item['id'] ?>"
         class="flex items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold <?= $active ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 bg-white hover:bg-slate-50' ?>">
        <?= e($item['name']) ?>
        <?php if ($st && (int) $st['ok_today'] > 0): ?>
          <span class="rounded-full bg-green-100 px-2 text-xs text-green-800" title="Purchases sent today"><?= (int) $st['ok_today'] ?> today</span>
        <?php endif; ?>
        <?php if ($st && (int) $st['bad_week'] > 0): ?>
          <span class="rounded-full bg-red-100 px-2 text-xs text-red-800" title="Failed in the last 7 days"><?= (int) $st['bad_week'] ?> failed</span>
        <?php endif; ?>
      </a>
    <?php endforeach; ?>
    <details class="relative">
      <summary class="cursor-pointer rounded-full border border-dashed border-indigo-400 px-4 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">+ New project</summary>
      <form method="post" class="absolute left-0 z-10 mt-2 w-72 space-y-2 rounded-xl border bg-white p-4 shadow-lg">
        <?= $hidden ?><input type="hidden" name="action" value="new_project">
        <label class="block text-sm font-medium">Website or client name
          <input class="<?= $input ?>" name="name" maxlength="60" required placeholder="e.g. Sharma Coaching">
        </label>
        <button class="<?= $btn ?>">Create project</button>
      </form>
    </details>
  </nav>

  <?php if ($flash): ?>
    <p class="rounded-lg px-4 py-3 text-sm <?= $flash[0] === 'ok' ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800' ?>"><?= e($flash[1]) ?></p>
  <?php endif; ?>
  <?php if ($current['test_event_code'] !== ''): ?>
    <p class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900"><strong>Test mode is ON for this project.</strong> Real purchases are also sent with the Test Event Code. Remove it after testing.</p>
  <?php endif; ?>

  <section class="<?= $card ?>" id="report">
    <h2 class="mb-3 font-semibold">Payments <span class="text-sm font-normal text-slate-500">received in <?= e($current['name']) ?></span></h2>
    <div class="grid gap-3 sm:grid-cols-3">
      <?php foreach (['Today', 'This week', 'This month'] as $label): $t = payment_totals($pid, ...$presets[$label]); ?>
        <div class="rounded-xl border border-slate-200 p-4">
          <p class="text-xs font-semibold uppercase text-slate-500"><?= $label === 'Today' ? 'Today’s sales' : $label ?></p>
          <p class="text-2xl font-bold"><?= e(money_list($t['amounts'], $current['currency'])) ?></p>
          <p class="text-sm font-semibold text-slate-600"><?= number_format($t['count']) ?> transaction<?= $t['count'] === 1 ? '' : 's' ?></p>
        </div>
      <?php endforeach; ?>
    </div>

    <?php $recent = recent_payments($pid); ?>
    <h3 class="mt-5 text-xs font-semibold uppercase tracking-widest text-slate-500">Recent payments</h3>
    <?php if ($recent): ?>
      <ul class="divide-y">
        <?php foreach ($recent as $r): ?>
          <li class="flex items-center justify-between gap-3 py-2">
            <span class="min-w-0">
              <span class="block truncate font-medium"><?= e($r['name'] !== '' ? $r['name'] : 'Customer') ?></span>
              <span class="text-xs text-slate-500"><?= e(date('g:i A, d M y', (int) $r['paid_at'])) ?></span>
            </span>
            <span class="shrink-0 text-right">
              <span class="block font-semibold"><?= e(money((float) $r['amount'], $r['currency'])) ?></span>
              <span class="text-xs text-green-700">✓ Successful</span>
            </span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p class="mt-2 text-sm text-slate-500">No payments yet.</p>
    <?php endif; ?>

    <div class="mt-5 flex flex-wrap gap-2">
      <?php foreach ($presets as $label => [$pFrom, $pTo]): $on = $pFrom === $from && $pTo === $to; ?>
        <a href="dashboard.php?p=<?= $pid ?>&from=<?= $pFrom ?>&to=<?= $pTo ?>#report"
           class="rounded-full border px-3 py-1 text-sm <?= $on ? 'border-indigo-600 bg-indigo-50 font-semibold text-indigo-700' : 'border-slate-300 hover:bg-slate-50' ?>"><?= $label ?></a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="dashboard.php#report" class="mt-3 flex flex-wrap items-end gap-3">
      <input type="hidden" name="p" value="<?= $pid ?>">
      <label class="text-sm font-medium">From<input type="date" name="from" value="<?= $from ?>" class="<?= $input ?>"></label>
      <label class="text-sm font-medium">To<input type="date" name="to" value="<?= $to ?>" class="<?= $input ?>"></label>
      <button class="<?= $btn ?>">Show</button>
    </form>

    <div class="mt-4 rounded-xl bg-indigo-50 p-4">
      <p class="text-xs font-semibold uppercase text-indigo-700"><?= e(date('d M Y', strtotime($from))) ?> – <?= e(date('d M Y', strtotime($to))) ?></p>
      <p class="text-3xl font-bold"><?= e(money_list($periodTotals['amounts'], $current['currency'])) ?></p>
      <p class="text-sm text-slate-600"><?= number_format($periodTotals['count']) ?> transaction<?= $periodTotals['count'] === 1 ? '' : 's' ?></p>
      <div class="mt-3 flex flex-wrap gap-2">
        <a href="report.php?<?= e($query) ?>" class="<?= $btn ?>">Download report (CSV)</a>
        <a href="report.php?<?= e($query) ?>&type=daily" class="<?= $btn2 ?>">Download day-wise summary</a>
      </div>
    </div>

    <?php if ($periodDays): ?>
      <table class="mt-4 w-full text-sm">
        <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-1">Date</th><th>Transactions</th><th class="text-right">Amount</th><th class="hidden w-1/3 sm:table-cell"></th></tr></thead>
        <tbody class="divide-y">
          <?php foreach (array_slice($periodDays, 0, 62) as $d): ?>
            <tr>
              <td class="py-2"><?= e(date('d M, D', strtotime($d['date']))) ?></td>
              <td><?= (int) $d['count'] ?></td>
              <td class="text-right font-medium"><?= e(money($d['total'], $d['currency'])) ?></td>
              <td class="hidden pl-4 sm:table-cell"><div class="h-2 rounded-full bg-indigo-500" style="width: <?= $maxDay > 0 ? max(2, round($d['total'] / $maxDay * 100)) : 0 ?>%"></div></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (count($periodDays) > 62): ?><p class="mt-2 text-xs text-slate-500">Showing the latest 62 days. Download the report for all of them.</p><?php endif; ?>
    <?php else: ?>
      <p class="mt-4 text-sm text-slate-500">No payments in these dates.</p>
    <?php endif; ?>
    <p class="mt-3 text-xs text-slate-500">Counts successful payments this app received from Cashfree. Test events are not counted, and refunds or Cashfree fees are not subtracted.</p>
  </section>

  <section class="<?= $card ?>">
    <h2 class="font-semibold">1. Webhook URL <span class="text-sm font-normal text-slate-500">for <?= e($current['name']) ?></span></h2>
    <p class="mb-3 text-sm text-slate-500">Paste this in this client's Cashfree webhook settings. Every project has its own URL. Keep it private.</p>
    <div class="flex flex-col gap-2 sm:flex-row">
      <input id="webhook-url" class="<?= $input ?> mt-0 font-mono" readonly value="<?= e(webhook_url($current)) ?>">
      <button type="button" id="copy-btn" class="<?= $btn ?> whitespace-nowrap">Copy URL</button>
    </div>
    <form method="post" class="mt-3" data-confirm="Create a new token? The current webhook URL will stop working.">
      <?= $hidden ?><input type="hidden" name="action" value="regenerate">
      <button class="<?= $btn2 ?>">Regenerate Secret Token</button>
    </form>
  </section>

  <section class="<?= $card ?>">
    <h2 class="mb-3 font-semibold">2. Settings</h2>
    <form method="post" class="grid gap-4 sm:grid-cols-2" autocomplete="off">
      <?= $hidden ?><input type="hidden" name="action" value="save">
      <label class="block text-sm font-medium sm:col-span-2">Project name
        <input class="<?= $input ?>" name="name" maxlength="60" required value="<?= e($current['name']) ?>">
      </label>
      <label class="block text-sm font-medium">Meta Pixel ID
        <input class="<?= $input ?>" name="pixel_id" inputmode="numeric" value="<?= e($current['pixel_id']) ?>">
      </label>
      <label class="block text-sm font-medium">Default Currency
        <input class="<?= $input ?>" name="currency" maxlength="3" value="<?= e($current['currency']) ?>">
      </label>
      <?php foreach (['access_token' => 'Conversions API Access Token', 'cashfree_secret' => 'Cashfree Secret Key (optional)'] as $key => $label): $saved = $current[$key] !== ''; ?>
        <div class="text-sm">
          <label class="block font-medium"><?= e($label) ?>
            <input class="<?= $input ?>" type="password" name="<?= $key ?>" autocomplete="new-password"
                   placeholder="<?= $saved ? 'Saved ✓ (leave empty to keep)' : 'Not set' ?>">
          </label>
          <?php if ($saved): ?>
            <label class="mt-1 flex items-center gap-2 text-xs text-slate-500"><input type="checkbox" name="clear_<?= $key ?>"> Remove saved value</label>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <label class="block text-sm font-medium">Meta Test Event Code (optional)
        <input class="<?= $input ?>" name="test_event_code" placeholder="TEST12345" value="<?= e($current['test_event_code']) ?>">
      </label>
      <label class="block text-sm font-medium">Action Source
        <select class="<?= $input ?>" name="action_source">
          <?php foreach (['website', 'system_generated', 'other'] as $option): ?>
            <option <?= $current['action_source'] === $option ? 'selected' : '' ?>><?= $option ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="sm:col-span-2"><button class="<?= $btn ?>">Save settings</button></div>
    </form>
  </section>

  <section class="<?= $card ?>">
    <h2 class="font-semibold">3. Test Webhook &amp; CAPI</h2>
    <p class="mb-3 text-sm text-slate-500">Sends a fake ₹499 Payment Form webhook to this project's webhook URL and shows Meta's reply. No money is involved.</p>
    <form method="post" class="space-y-2">
      <?= $hidden ?><input type="hidden" name="action" value="test">
      <?php if ($current['test_event_code'] === ''): ?>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="send_live"> No test code saved: send it as a real event to this project's Pixel</label>
      <?php endif; ?>
      <button class="<?= $btn ?>">Test Webhook &amp; CAPI</button>
    </form>
    <?php if ($testResult): ?>
      <pre class="<?= $pre ?> mt-3"><?= e(json_encode($testResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
    <?php endif; ?>
  </section>

  <section class="<?= $card ?>">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <h2 class="font-semibold">4. Webhook &amp; CAPI Logs <span class="text-sm font-normal text-slate-500">(last 50)</span></h2>
      <div class="flex items-center gap-3">
        <label class="flex items-center gap-1 text-sm"><input type="checkbox" id="auto-refresh"> Auto refresh</label>
        <a href="dashboard.php?p=<?= $pid ?>" class="<?= $btn2 ?>">Refresh</a>
        <form method="post" data-confirm="Delete all logs of this project?"><?= $hidden ?><input type="hidden" name="action" value="clear_logs"><button class="<?= $btn2 ?>">Clear</button></form>
      </div>
    </div>
    <?php if (!$logs): ?>
      <p class="py-6 text-center text-sm text-slate-500">No webhooks yet. Run the test above.</p>
    <?php endif; ?>
    <ul class="divide-y">
      <?php foreach ($logs as $log): ?>
        <li class="py-3 text-sm">
          <div class="grid gap-1 sm:grid-cols-[9rem_1fr_7rem_12rem_6rem] sm:items-center sm:gap-3">
            <span class="text-slate-500"><?= e(date('d M, H:i:s', (int) $log['received_at'])) ?></span>
            <span class="break-all font-mono text-xs"><?= e($log['order_id'] ?: '—') ?><br><span class="text-slate-500"><?= e($log['payment_id']) ?><?= $log['source'] === 'simulator' ? ' · test' : '' ?></span></span>
            <span class="font-medium"><?= $log['amount'] === null ? '—' : e($log['currency'] . ' ' . number_format((float) $log['amount'], 2)) ?></span>
            <span class="break-all text-xs"><?= e($log['email_masked']) ?><br><?= e($log['phone_masked']) ?></span>
            <span class="justify-self-start rounded-full px-2 py-1 text-xs font-semibold capitalize <?= $badge[$log['status']] ?? '' ?>"><?= e($log['status']) ?></span>
          </div>
          <details class="mt-1" data-log>
            <summary class="cursor-pointer text-xs text-indigo-600">View Raw Payload &amp; Response</summary>
            <p class="my-2 text-xs"><?= e($log['message']) ?><?= $log['http_code'] !== null ? ' (HTTP ' . e($log['http_code']) . ')' : '' ?></p>
            <div class="grid gap-2 md:grid-cols-3">
              <div><h3 class="mb-1 text-xs font-semibold">From Cashfree</h3><pre class="<?= $pre ?>"><?= e($pretty($log['raw_payload'])) ?></pre></div>
              <div><h3 class="mb-1 text-xs font-semibold">Sent to Meta</h3><pre class="<?= $pre ?>"><?= e($pretty($log['capi_request'])) ?></pre></div>
              <div><h3 class="mb-1 text-xs font-semibold">Meta response</h3><pre class="<?= $pre ?>"><?= e($pretty($log['capi_response'])) ?></pre></div>
            </div>
          </details>
          <?php if ($log['status'] === 'failed' || $log['status'] === 'received'): ?>
            <form method="post" class="mt-2"><?= $hidden ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int) $log['id'] ?>"><button class="<?= $btn2 ?>">Retry</button></form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>

  <?php if (count($allProjects) > 1): ?>
    <section class="rounded-2xl border border-red-200 bg-white p-6">
      <h2 class="font-semibold text-red-700">Delete this project</h2>
      <p class="mb-3 text-sm text-slate-500">Removes "<?= e($current['name']) ?>", its settings and its logs. Its webhook URL stops working. This cannot be undone.</p>
      <form method="post" data-confirm="Delete the project &quot;<?= e($current['name']) ?>&quot; and all its logs?">
        <?= $hidden ?><input type="hidden" name="action" value="delete_project">
        <button class="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">Delete project</button>
      </form>
    </section>
  <?php endif; ?>
</main>

<script nonce="<?= e(csp_nonce()) ?>">
document.getElementById('copy-btn').addEventListener('click', async (event) => {
  const field = document.getElementById('webhook-url');
  try {
    await navigator.clipboard.writeText(field.value);
  } catch (e) {
    field.select();
    document.execCommand('copy');
  }
  event.target.textContent = 'Copied ✓';
  setTimeout(() => { event.target.textContent = 'Copy URL'; }, 2000);
});
document.querySelectorAll('form[data-confirm]').forEach((form) => {
  form.addEventListener('submit', (event) => {
    if (!confirm(form.dataset.confirm)) event.preventDefault();
  });
});
const auto = document.getElementById('auto-refresh');
auto.checked = sessionStorage.getItem('autoRefresh') === '1';
auto.addEventListener('change', () => sessionStorage.setItem('autoRefresh', auto.checked ? '1' : '0'));
setInterval(() => {
  // Do not reload while the user is reading a log or typing a setting.
  const busy = document.querySelector('details[open]') || ['INPUT', 'SELECT'].includes(document.activeElement.tagName) && document.activeElement !== auto;
  if (auto.checked && !busy) location.replace(location.href);
}, 15000);
</script>
<?php
page_footer();
