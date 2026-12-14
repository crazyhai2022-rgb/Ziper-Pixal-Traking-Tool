<?php
/** Admin panel. Each project (website / client) has a Dashboard, Settings and Logs page. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/capi.php';
require __DIR__ . '/ui.php';

start_app_session();

if (!is_logged_in()) {
    header('Location: index.php');
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = [$type, $message];
}

/** Each form on the Settings page posts only its own fields; the rest stay as they are. */
function save_settings(int $id): void
{
    $fields = [];
    if (isset($_POST['name'])) {
        $fields['name'] = mb_substr(post('name'), 0, 60);
        if ($fields['name'] === '') {
            flash('error', 'Project name cannot be empty. Nothing was saved.');

            return;
        }
    }
    if (isset($_POST['avatar']) && preg_match('/^[0-9]$/', post('avatar'))) {
        $fields['avatar'] = (int) post('avatar');
    }
    if (isset($_POST['pixel_id'])) {
        $fields['pixel_id'] = post('pixel_id');
        if ($fields['pixel_id'] !== '' && !ctype_digit($fields['pixel_id'])) {
            flash('error', 'Pixel ID must contain digits only. Nothing was saved.');

            return;
        }
    }
    if (isset($_POST['currency'])) {
        $fields['currency'] = strtoupper(post('currency'));
        if (!preg_match('/^[A-Z]{3}$/', $fields['currency'])) {
            flash('error', 'Currency must be a 3 letter code like INR. Nothing was saved.');

            return;
        }
    }
    if (isset($_POST['gateway']) && in_array(post('gateway'), ['cashfree', 'razorpay'], true)) {
        $fields['gateway'] = post('gateway');
    }
    if (isset($_POST['test_event_code'])) {
        $fields['test_event_code'] = post('test_event_code');
    }
    if (isset($_POST['action_source'])) {
        $source = post('action_source');
        $fields['action_source'] = in_array($source, ['website', 'system_generated', 'other'], true) ? $source : 'website';
    }
    // Secret fields are never printed back: empty means "keep the saved value".
    foreach (['access_token', 'cashfree_secret', 'razorpay_secret'] as $key) {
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

    $testId   = 'TEST_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
    $razorpay = $project['gateway'] === 'razorpay';
    $payload  = $razorpay ? [
        'entity'  => 'event',
        'event'   => 'payment.captured',
        'payload' => ['payment' => ['entity' => [
            'id'         => 'pay_' . $testId,
            'order_id'   => $testId,
            'amount'     => 49900,
            'currency'   => $project['currency'],
            'status'     => 'captured',
            'email'      => 'test.customer@example.com',
            'contact'    => '+919999999999',
            'notes'      => ['name' => 'Test Customer'],
            'created_at' => time(),
        ]]],
        'created_at' => time(),
    ] : [
        'data' => [
            'form'  => [
                'form_id'       => 'test-form',
                'form_url'      => 'https://payments.cashfree.com/forms/test-form',
                'form_currency' => $project['currency'],
            ],
            'order' => [
                'order_amount'     => 499.00,
                'order_id'         => $testId,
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
    ];
    $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

    $headers = [
        'Content-Type: application/json',
        'X-Simulator-Signature: ' . hash_hmac('sha256', $raw, setting('app_key')),
    ];
    if ($razorpay && $project['razorpay_secret'] !== '') {
        $headers[] = 'X-Razorpay-Signature: ' . razorpay_signature($raw, (string) $project['razorpay_secret']);
    } elseif (!$razorpay && $project['cashfree_secret'] !== '') {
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
    // Page to show after the action.
    $tab = ['save' => 'settings', 'test' => 'settings', 'regenerate' => 'settings', 'retry' => 'logs', 'clear_logs' => 'logs'][post('action')] ?? 'home';
    switch (post('action')) {
        case 'new_project':
            $name = mb_substr(post('name'), 0, 60);
            if ($name === '') {
                flash('error', 'Give the project a name, for example the website or client name.');
            } else {
                $goto = create_project($name);
                if (post('gateway') === 'razorpay') {
                    update_project($goto, ['gateway' => 'razorpay']);
                }
                $tab = 'settings';
                flash('ok', 'Project created. Copy its webhook URL into your payment gateway, then add its Pixel ID and token.');
            }
            break;
        case 'save':
            save_settings($pid);
            break;
        case 'regenerate':
            regenerate_token($pid);
            flash('ok', 'New token created. Update the webhook URL in your payment gateway now; the old URL no longer works.');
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
    header('Location: dashboard.php?p=' . $goto . '&tab=' . $tab);
    exit;
}

$flash      = $_SESSION['flash'] ?? null;
$testResult = $_SESSION['test_result'] ?? null;
unset($_SESSION['flash'], $_SESSION['test_result']);

backfill_payments();

$tab         = in_array($_GET['tab'] ?? '', ['settings', 'logs'], true) ? $_GET['tab'] : 'home';
$allProjects = projects();
$gatewayName = ucfirst((string) $current['gateway']);
$hidden      = csrf_field() . '<input type="hidden" name="p" value="' . $pid . '">';

// Small numbers next to each project: purchases sent today, and failures in the last 7 days.
$stats = [];
$since = db()->prepare("SELECT project_id,
    SUM(CASE WHEN status = 'success' AND received_at >= ? AND source <> 'simulator' THEN 1 ELSE 0 END) AS ok_today,
    SUM(CASE WHEN status IN ('failed', 'rejected') AND received_at >= ? AND source <> 'simulator' THEN 1 ELSE 0 END) AS bad_week
    FROM webhook_logs GROUP BY project_id");
$since->execute([strtotime('today'), time() - 7 * 86400]);
foreach ($since->fetchAll() as $row) {
    $stats[(int) $row['project_id']] = $row;
}

$lastWebhook = db()->prepare("SELECT MAX(received_at) FROM webhook_logs WHERE project_id = ? AND source = ?");
$lastWebhook->execute([$pid, $current['gateway']]);
$lastWebhook = (int) $lastWebhook->fetchColumn();
$metaReady   = $current['pixel_id'] !== '' && $current['access_token'] !== '';

$nav = ['home' => ['📊', 'Dashboard'], 'settings' => ['⚙️', 'Settings'], 'logs' => ['🧾', 'Logs']];

page_header($current['name'] . ' · ' . $nav[$tab][1]);
?>
<div class="mx-auto flex max-w-7xl flex-col lg:flex-row">
  <aside class="border-b border-slate-200 bg-white p-4 lg:min-h-screen lg:w-64 lg:shrink-0 lg:border-b-0 lg:border-r">
    <div class="flex items-center justify-between">
      <p class="text-lg font-extrabold text-indigo-700">⚡ PayTrack <span class="text-xs font-semibold text-slate-400">→ Meta</span></p>
      <form method="post" action="logout.php" class="lg:hidden"><?= csrf_field() ?><button class="<?= UI_BTN2 ?>">Logout</button></form>
    </div>

    <p class="mb-1 mt-4 text-xs font-semibold uppercase tracking-widest text-slate-400">Projects</p>
    <nav class="flex flex-wrap gap-1 lg:flex-col" aria-label="Projects">
      <?php foreach ($allProjects as $item): $active = (int) $item['id'] === $pid; $st = $stats[(int) $item['id']] ?? null; ?>
        <a href="dashboard.php?p=<?= (int) $item['id'] ?>&tab=<?= $tab ?>"
           class="flex items-center gap-2 rounded-xl px-2 py-2 text-sm font-semibold <?= $active ? 'bg-indigo-50 text-indigo-800 ring-1 ring-indigo-200' : 'hover:bg-slate-50' ?>">
          <?= avatar_svg((int) $item['avatar'], 'h-8 w-8') ?>
          <span class="max-w-[9rem] truncate"><?= e($item['name']) ?></span>
          <?php if ($st && (int) $st['bad_week'] > 0): ?><span class="ml-auto rounded-full bg-red-100 px-2 text-xs text-red-700" title="Failed in the last 7 days"><?= (int) $st['bad_week'] ?></span>
          <?php elseif ($st && (int) $st['ok_today'] > 0): ?><span class="ml-auto rounded-full bg-green-100 px-2 text-xs text-green-700" title="Purchases sent today"><?= (int) $st['ok_today'] ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <details class="mt-2">
      <summary class="cursor-pointer rounded-xl border border-dashed border-indigo-300 px-3 py-2 text-center text-sm font-semibold text-indigo-700">+ New project</summary>
      <form method="post" class="mt-2 space-y-2 rounded-xl border border-slate-200 p-3">
        <?= $hidden ?><input type="hidden" name="action" value="new_project">
        <label class="block text-sm font-medium">Website or client name<input class="<?= UI_INPUT ?>" name="name" maxlength="60" required placeholder="e.g. Sharma Coaching"></label>
        <label class="block text-sm font-medium">Payment gateway<select class="<?= UI_INPUT ?>" name="gateway"><option value="cashfree">Cashfree</option><option value="razorpay">Razorpay</option></select></label>
        <button class="<?= UI_BTN ?> w-full">Create project</button>
      </form>
    </details>
    <form method="post" action="logout.php" class="mt-6 hidden lg:block"><?= csrf_field() ?><button class="<?= UI_BTN2 ?> w-full">Logout</button></form>
  </aside>

  <main class="min-w-0 flex-1 space-y-5 p-4 sm:p-6">
    <header class="flex flex-wrap items-center gap-4 rounded-3xl bg-gradient-to-r from-indigo-600 to-violet-600 p-5 text-white shadow">
      <?= avatar_svg((int) $current['avatar'], 'h-16 w-16 ring-4 ring-white/40') ?>
      <div class="min-w-0 flex-1">
        <h1 class="truncate text-2xl font-extrabold"><?= e($current['name']) ?></h1>
        <p class="mt-1 flex flex-wrap gap-2 text-xs font-semibold">
          <span class="rounded-full bg-white/20 px-2 py-1"><?= $gatewayName ?>: <?= $lastWebhook ? 'last webhook ' . e(date('d M, g:i A', $lastWebhook)) : 'no webhook yet' ?></span>
          <span class="rounded-full bg-white/20 px-2 py-1">Meta: <?= $metaReady ? 'connected ✓' : 'not set' ?></span>
        </p>
      </div>
      <a href="dashboard.php?p=<?= $pid ?>&tab=settings#profile" class="w-full rounded-xl bg-white/20 px-3 py-2 text-center text-sm font-semibold hover:bg-white/30 sm:w-auto">✏️ Edit name &amp; photo</a>
    </header>

    <nav class="flex gap-2" aria-label="Pages">
      <?php foreach ($nav as $key => [$icon, $label]): ?>
        <a href="dashboard.php?p=<?= $pid ?>&tab=<?= $key ?>" class="rounded-xl px-4 py-2 text-sm font-semibold <?= $tab === $key ? 'bg-indigo-600 text-white shadow' : 'border border-slate-200 bg-white hover:bg-slate-50' ?>"><?= $icon ?> <?= $label ?></a>
      <?php endforeach; ?>
    </nav>

    <?php if ($flash): ?>
      <p class="rounded-xl px-4 py-3 text-sm <?= $flash[0] === 'ok' ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800' ?>"><?= e($flash[1]) ?></p>
    <?php endif; ?>
    <?php if ($current['test_event_code'] !== ''): ?>
      <p class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900"><strong>Test mode is ON for this project.</strong> Real purchases are also sent with the Test Event Code. Remove it after testing.</p>
    <?php endif; ?>

    <?php require __DIR__ . '/view_' . $tab . '.php'; ?>
  </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
const copyButton = document.getElementById('copy-btn');
if (copyButton) copyButton.addEventListener('click', async () => {
  const field = document.getElementById('webhook-url');
  try {
    await navigator.clipboard.writeText(field.value);
  } catch (e) {
    field.select();
    document.execCommand('copy');
  }
  copyButton.textContent = 'Copied ✓';
  setTimeout(() => { copyButton.textContent = 'Copy URL'; }, 2000);
});
document.querySelectorAll('form[data-confirm]').forEach((form) => {
  form.addEventListener('submit', (event) => {
    if (!confirm(form.dataset.confirm)) event.preventDefault();
  });
});
const auto = document.getElementById('auto-refresh');
if (auto) {
  auto.checked = sessionStorage.getItem('autoRefresh') === '1';
  auto.addEventListener('change', () => sessionStorage.setItem('autoRefresh', auto.checked ? '1' : '0'));
  setInterval(() => {
    // Do not reload while the user is reading a log or typing.
    const busy = document.querySelector('details[open]') || ['INPUT', 'SELECT'].includes(document.activeElement.tagName) && document.activeElement !== auto;
    if (auto.checked && !busy) location.replace(location.href);
  }, 15000);
}
</script>
<?php
page_footer();
