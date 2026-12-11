<?php
/** Admin dashboard: webhook URL, settings, test simulator and logs. */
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

function save_settings(): void
{
    $pixel    = post('pixel_id');
    $currency = strtoupper(post('currency'));
    $testCode = post('test_event_code');
    $source   = post('action_source');

    if ($pixel !== '' && !ctype_digit($pixel)) {
        flash('error', 'Pixel ID must contain digits only. Nothing was saved.');

        return;
    }
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        flash('error', 'Currency must be a 3 letter code like INR. Nothing was saved.');

        return;
    }
    set_setting('pixel_id', $pixel);
    set_setting('currency', $currency);
    set_setting('test_event_code', $testCode);
    set_setting('action_source', in_array($source, ['website', 'system_generated', 'other'], true) ? $source : 'website');

    // Secret fields are never printed back: empty means "keep the saved value".
    foreach (['access_token', 'cashfree_secret'] as $key) {
        if (isset($_POST['clear_' . $key])) {
            set_setting($key, '');
        } elseif (post($key) !== '') {
            set_setting($key, post($key));
        }
    }
    flash('ok', 'Settings saved.');
}

/** Send a realistic Payment Form webhook to our own webhook.php over HTTP. */
function run_simulator(): void
{
    if (setting('test_event_code') === '' && !isset($_POST['send_live'])) {
        flash('error', 'Add a Meta Test Event Code first, or tick the box to send a real (live) test purchase.');

        return;
    }

    $raw = (string) json_encode([
        'data' => [
            'form'  => [
                'form_id'       => 'test-form',
                'form_url'      => 'https://payments.cashfree.com/forms/test-form',
                'form_currency' => setting('currency', 'INR'),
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
    if (setting('cashfree_secret') !== '') {
        $timestamp = (string) (time() * 1000);
        $headers[] = 'x-webhook-timestamp: ' . $timestamp;
        $headers[] = 'x-webhook-signature: ' . cashfree_signature($raw, $timestamp, setting('cashfree_secret'));
    }

    session_write_close(); // do not hold the session lock during the HTTP call
    $ch = curl_init(webhook_url());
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

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    switch (post('action')) {
        case 'save':
            save_settings();
            break;
        case 'regenerate':
            set_setting('webhook_token', bin2hex(random_bytes(24)));
            flash('ok', 'New token created. Update the webhook URL in Cashfree now; the old URL no longer works.');
            break;
        case 'test':
            run_simulator();
            break;
        case 'retry':
            $stmt = db()->prepare("SELECT id FROM webhook_logs WHERE id = ? AND status IN ('failed', 'received')");
            $stmt->execute([(int) post('id')]);
            if ($id = $stmt->fetchColumn()) {
                $result = process_log((int) $id);
                flash($result['status'] === 'success' ? 'ok' : 'error', $result['message']);
            }
            break;
        case 'clear_logs':
            db()->exec('DELETE FROM webhook_logs');
            flash('ok', 'Logs cleared.');
            break;
    }
    header('Location: dashboard.php');
    exit;
}

$flash      = $_SESSION['flash'] ?? null;
$testResult = $_SESSION['test_result'] ?? null;
unset($_SESSION['flash'], $_SESSION['test_result']);

$logs = db()->query('SELECT * FROM webhook_logs ORDER BY id DESC LIMIT 50')->fetchAll();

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

page_header('Dashboard');
?>
<header class="border-b bg-white">
  <div class="mx-auto flex max-w-5xl items-center justify-between px-4 py-3">
    <h1 class="font-bold">Cashfree → Meta CAPI</h1>
    <form method="post" action="logout.php"><?= csrf_field() ?><button class="<?= $btn2 ?>">Logout</button></form>
  </div>
</header>

<main class="mx-auto max-w-5xl space-y-6 px-4 py-6">
  <?php if ($flash): ?>
    <p class="rounded-lg px-4 py-3 text-sm <?= $flash[0] === 'ok' ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800' ?>"><?= e($flash[1]) ?></p>
  <?php endif; ?>
  <?php if (setting('test_event_code') !== ''): ?>
    <p class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900"><strong>Test mode is ON.</strong> Real purchases are also sent with the Test Event Code. Remove it after testing.</p>
  <?php endif; ?>

  <section class="<?= $card ?>">
    <h2 class="font-semibold">1. Webhook URL</h2>
    <p class="mb-3 text-sm text-slate-500">Paste this in your Cashfree Payment Form webhook settings. Keep it private.</p>
    <div class="flex flex-col gap-2 sm:flex-row">
      <input id="webhook-url" class="<?= $input ?> mt-0 font-mono" readonly value="<?= e(webhook_url()) ?>">
      <button type="button" id="copy-btn" class="<?= $btn ?> whitespace-nowrap">Copy URL</button>
    </div>
    <form method="post" class="mt-3" data-confirm="Create a new token? The current webhook URL will stop working.">
      <?= csrf_field() ?><input type="hidden" name="action" value="regenerate">
      <button class="<?= $btn2 ?>">Regenerate Secret Token</button>
    </form>
  </section>

  <section class="<?= $card ?>">
    <h2 class="mb-3 font-semibold">2. Settings</h2>
    <form method="post" class="grid gap-4 sm:grid-cols-2" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <label class="block text-sm font-medium">Meta Pixel ID
        <input class="<?= $input ?>" name="pixel_id" inputmode="numeric" value="<?= e(setting('pixel_id')) ?>">
      </label>
      <label class="block text-sm font-medium">Default Currency
        <input class="<?= $input ?>" name="currency" maxlength="3" value="<?= e(setting('currency', 'INR')) ?>">
      </label>
      <?php foreach (['access_token' => 'Conversions API Access Token', 'cashfree_secret' => 'Cashfree Secret Key (optional)'] as $key => $label): $saved = setting($key) !== ''; ?>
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
        <input class="<?= $input ?>" name="test_event_code" placeholder="TEST12345" value="<?= e(setting('test_event_code')) ?>">
      </label>
      <label class="block text-sm font-medium">Action Source
        <select class="<?= $input ?>" name="action_source">
          <?php foreach (['website', 'system_generated', 'other'] as $option): ?>
            <option <?= setting('action_source', 'website') === $option ? 'selected' : '' ?>><?= $option ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="sm:col-span-2"><button class="<?= $btn ?>">Save settings</button></div>
    </form>
  </section>

  <section class="<?= $card ?>">
    <h2 class="font-semibold">3. Test Webhook &amp; CAPI</h2>
    <p class="mb-3 text-sm text-slate-500">Sends a fake ₹499 Payment Form webhook to your own webhook.php and shows Meta's reply. No money is involved.</p>
    <form method="post" class="space-y-2">
      <?= csrf_field() ?><input type="hidden" name="action" value="test">
      <?php if (setting('test_event_code') === ''): ?>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="send_live"> No test code saved: send it as a real event to my Pixel</label>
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
        <a href="dashboard.php" class="<?= $btn2 ?>">Refresh</a>
        <form method="post" data-confirm="Delete all logs?"><?= csrf_field() ?><input type="hidden" name="action" value="clear_logs"><button class="<?= $btn2 ?>">Clear</button></form>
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
            <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int) $log['id'] ?>"><button class="<?= $btn2 ?>">Retry</button></form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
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
  const busy = document.querySelector('details[data-log][open]') || ['INPUT', 'SELECT'].includes(document.activeElement.tagName) && document.activeElement !== auto;
  if (auto.checked && !busy) location.replace('dashboard.php');
}, 15000);
</script>
<?php
page_footer();
