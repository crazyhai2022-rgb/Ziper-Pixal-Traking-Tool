<?php
/** Admin panel. Each project (website / client) has a Dashboard, Settings and Logs page. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/capi.php';
require __DIR__ . '/ui.php';

start_app_session();

$me = current_user();
if ($me === null) {
    header('Location: login.php');
    exit;
}
$uid  = (int) $me['id'];
$mine = projects($uid);
if (!$mine) {
    create_project('My first project', $uid);
    $mine = projects($uid);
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
    if (isset($_POST['avatar']) && preg_match('/^([0-9]|[12][0-9])$/', post('avatar'))) {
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
$owned     = array_column($mine, null, 'id');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $requested !== 0 && !isset($owned[$requested])) {
    http_response_code(403);
    exit('This project does not belong to your account.');
}
$current   = $owned[$requested] ?? $mine[0];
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
            } elseif (count($mine) >= 25 && !$me['is_admin']) {
                flash('error', 'You can have up to 25 projects.');
            } else {
                $goto = create_project($name, $uid);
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
            if (count($mine) > 1) {
                delete_project($pid);
                $goto = (int) projects($uid)[0]['id'];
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
$allProjects = projects($uid);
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

$nav = ['home' => ['home', 'Dashboard'], 'settings' => ['settings', 'Settings'], 'logs' => ['logs', 'Logs']];

$myName = explode('@', (string) $me['name'])[0];
page_header($current['name'] . ' · ' . $nav[$tab][1] . ' · SkyPayTrack');
?>
<div class="mx-auto flex max-w-7xl flex-col lg:flex-row lg:gap-2 lg:p-3">
  <aside class="p-4 pb-3 lg:sticky lg:top-3 lg:flex lg:min-h-[calc(100vh-1.5rem)] lg:w-64 lg:shrink-0 lg:flex-col lg:self-start lg:rounded-3xl lg:border lg:border-white/10 lg:bg-white/[0.04]">
    <div class="flex items-center justify-between">
      <a href="index.php"><?= brand() ?></a>
      <?php $row = 'flex min-h-[42px] w-full items-center gap-3 rounded-xl px-3 text-[13px] font-medium text-slate-200 hover:bg-white/5'; ?>
      <details id="profile-menu" data-popup class="relative z-30 lg:hidden">
        <summary class="block cursor-pointer list-none rounded-full [&::-webkit-details-marker]:hidden" aria-label="Profile menu"><?= avatar_svg((int) $current['avatar'], 'h-10 w-10 ring-2 ring-white/15') ?></summary>
        <div class="absolute right-0 top-12 max-h-[65vh] w-[min(16rem,calc(100vw-2rem))] overflow-y-auto overscroll-contain rounded-2xl border border-white/10 bg-[#1f1f22] p-1.5 shadow-xl shadow-black/50">
          <div class="flex items-center gap-3 border-b border-white/10 px-3 pb-3 pt-2">
            <?= avatar_svg((int) $current['avatar'], 'h-9 w-9') ?>
            <p class="min-w-0 truncate text-sm font-semibold text-white"><?= e($myName) ?></p>
          </div>
          <p class="px-3 pb-1 pt-3 text-[10px] font-semibold uppercase tracking-wider text-slate-500">Projects</p>
          <?php foreach ($allProjects as $item): $active = (int) $item['id'] === $pid; ?>
            <a href="dashboard.php?p=<?= (int) $item['id'] ?>&tab=<?= $tab ?>" class="<?= $row ?> <?= $active ? 'bg-white/[0.07]' : '' ?>">
              <?= avatar_svg((int) $item['avatar'], 'h-7 w-7') ?><span class="min-w-0 flex-1 truncate"><?= e($item['name']) ?></span><?= $active ? '<span class="text-[#4ade80]">✓</span>' : '' ?>
            </a>
          <?php endforeach; ?>
          <div class="my-1.5 border-t border-white/10"></div>
          <a class="<?= $row ?>" href="dashboard.php?p=<?= $pid ?>&tab=settings#profile">Edit name &amp; photo</a>
          <form method="post" action="logout.php"><?= csrf_field() ?><button class="<?= $row ?> !text-red-300"><?= icon('logout', 'h-4 w-4') ?> Logout</button></form>
        </div>
      </details>
    </div>
    <div class="hidden lg:block">

    <nav class="mt-6 hidden space-y-1 lg:block" aria-label="Pages">
      <?php foreach ($nav as $key => [$iconName, $label]): ?>
        <a href="dashboard.php?p=<?= $pid ?>&tab=<?= $key ?>" class="flex items-center gap-3 rounded-full border px-4 py-2.5 text-sm font-semibold <?= $tab === $key ? 'border-transparent bg-[#15803d] text-white' : 'border-transparent text-slate-300 hover:bg-white/5' ?>"><?= icon($iconName) ?> <?= $label ?></a>
      <?php endforeach; ?>
      <?php if ($me['is_admin']): ?>
        <a href="admin.php" class="flex items-center gap-3 rounded-full border border-transparent px-4 py-2.5 text-sm font-semibold text-slate-300 hover:bg-white/5"><?= icon('admin') ?> Admin</a>
      <?php endif; ?>
    </nav>

    <p class="mb-2 mt-5 text-xs font-semibold uppercase tracking-widest text-slate-500 lg:mt-7">Projects</p>
    <nav class="flex gap-2 overflow-x-auto pb-1 lg:flex-col lg:gap-1 lg:overflow-visible" aria-label="Projects">
      <?php foreach ($allProjects as $item): $active = (int) $item['id'] === $pid; $st = $stats[(int) $item['id']] ?? null; ?>
        <a href="dashboard.php?p=<?= (int) $item['id'] ?>&tab=<?= $tab ?>"
           class="flex shrink-0 items-center gap-2 rounded-2xl px-2 py-2 text-sm font-semibold <?= $active ? 'bg-white/10 text-white ring-1 ring-white/15' : 'text-slate-300 hover:bg-white/5' ?>">
          <?= avatar_svg((int) $item['avatar'], 'h-8 w-8') ?>
          <span class="max-w-[9rem] truncate"><?= e($item['name']) ?></span>
          <?php if ($st && (int) $st['bad_week'] > 0): ?><span class="ml-auto rounded-full bg-red-500/20 px-2 text-xs text-red-200" title="Failed in the last 7 days"><?= (int) $st['bad_week'] ?></span>
          <?php elseif ($st && (int) $st['ok_today'] > 0): ?><span class="ml-auto rounded-full bg-emerald-500/20 px-2 text-xs text-emerald-200" title="Purchases sent today"><?= (int) $st['ok_today'] ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <details class="mt-2">
      <summary class="cursor-pointer rounded-2xl border border-dashed border-emerald-400/30 px-3 py-2 text-center text-sm font-semibold text-emerald-300">+ New project</summary>
      <form method="post" class="mt-2 space-y-2 rounded-2xl border border-white/10 bg-white/[0.04] p-3">
        <?= $hidden ?><input type="hidden" name="action" value="new_project">
        <label class="block text-sm font-medium">Website or client name<input class="<?= UI_INPUT ?>" name="name" maxlength="60" required placeholder="e.g. Sharma Coaching"></label>
        <label class="block text-sm font-medium">Payment gateway<select class="<?= UI_INPUT ?>" name="gateway"><option value="cashfree">Cashfree</option><option value="razorpay">Razorpay</option></select></label>
        <button class="<?= UI_BTN ?> w-full">Create project</button>
      </form>
    </details>
    </div>

    <div class="mt-auto hidden items-center gap-3 rounded-2xl border border-white/10 bg-white/[0.04] p-3 lg:flex">
      <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[#15803d] font-bold text-white"><?= e(mb_strtoupper(mb_substr($myName, 0, 1))) ?></span>
      <span class="min-w-0 flex-1"><span class="block truncate text-sm font-semibold text-white"><?= e($myName) ?></span></span>
      <form method="post" action="logout.php"><?= csrf_field() ?><button class="rounded-xl p-2 text-slate-300 hover:bg-white/10" aria-label="Logout" title="Logout"><?= icon('logout') ?></button></form>
    </div>
  </aside>

  <main class="min-w-0 flex-1 space-y-5 px-4 pb-28 lg:px-3 lg:pb-8 lg:pt-1">
    <header class="flex items-center gap-3 rounded-2xl border border-white/10 bg-[#1c1c1e] p-3 text-white sm:p-4">
      <?= avatar_svg((int) $current['avatar'], 'h-10 w-10 sm:h-12 sm:w-12') ?>
      <div class="min-w-0 flex-1">
        <h1 class="truncate text-[15px] font-semibold sm:text-lg"><?= e($current['name']) ?></h1>
        <p class="mt-1 flex flex-wrap gap-1.5 text-[10px] font-medium text-slate-300 sm:text-[11px]">
          <span class="rounded-md bg-white/[0.06] px-1.5 py-0.5"><?= $gatewayName ?>: <?= $lastWebhook ? 'last webhook ' . e(date('d M, g:i A', $lastWebhook)) : 'no webhook yet' ?></span>
          <span class="rounded-md bg-white/[0.06] px-1.5 py-0.5">Meta: <?= $metaReady ? 'connected ✓' : 'not set' ?></span>
        </p>
      </div>
      <a href="dashboard.php?p=<?= $pid ?>&tab=settings#profile" class="hidden rounded-lg bg-white/[0.07] px-3 py-2 text-center text-xs font-medium hover:bg-white/10 lg:block">Edit name &amp; photo</a>
    </header>

    <?php
      $barItem = static function (string $href, string $iconName, string $label, bool $on): string {
          // The open page sits under a curved notch with a red outline.
          $notch = $on ? '<svg class="pointer-events-none absolute -left-[10%] top-0 h-full w-[120%] [view-transition-name:tab-notch]" viewBox="0 0 100 62" preserveAspectRatio="none" aria-hidden="true">'
              . '<path d="M0 60C17 60 11 5 33 5H67C89 5 83 60 100 60" fill="#1b1b1d" stroke="#22c55e" stroke-width="1.6" vector-effect="non-scaling-stroke"/></svg>' : '';

          return '<a href="' . e($href) . '" class="relative flex h-full min-w-0 flex-1 flex-col items-center justify-center text-[10px] font-medium transition-colors duration-200 [-webkit-tap-highlight-color:transparent] '
              . ($on ? 'text-white' : 'text-slate-400') . '"' . ($on ? ' aria-current="page"' : '') . '>' . $notch
              . '<span class="relative flex w-full flex-col items-center gap-0.5 ' . ($on ? 'pt-1' : '') . '">'
              . '<span class="' . ($on ? 'text-[#22c55e]' : '') . '">' . icon($iconName, 'h-[21px] w-[21px]') . '</span>'
              . '<span class="h-1 w-1 rounded-full ' . ($on ? 'bg-[#22c55e]' : '') . '"></span>'
              . '<span class="max-w-full truncate">' . $label . '</span></span></a>';
      };
      $tabUrl = 'dashboard.php?p=' . $pid . '&tab=';
    ?>
    <nav class="fixed inset-x-3 bottom-[calc(0.6rem+env(safe-area-inset-bottom))] z-20 mx-auto flex h-[62px] max-w-md items-stretch rounded-[24px] border border-white/[0.06] bg-[#2a2a2c] px-5 shadow-lg shadow-black/60 lg:hidden" aria-label="Pages">
      <?= $barItem($tabUrl . 'home', 'home', 'Home', $tab === 'home') ?>
      <?= $barItem($tabUrl . 'logs', 'logs', 'Logs', $tab === 'logs') ?>
      <details data-popup class="min-w-0 flex-1 [&>summary]:h-[60px]">
        <summary class="flex h-full cursor-pointer list-none flex-col items-center justify-center gap-0.5 text-[10px] font-medium text-slate-400 [&::-webkit-details-marker]:hidden"><?= icon('plus', 'h-[23px] w-[23px]') ?><span class="h-1 w-1"></span><span>Create</span></summary>
        <div class="absolute inset-x-0 bottom-[calc(100%+0.6rem)] rounded-2xl border border-white/10 bg-[#1f1f22] p-4 shadow-xl shadow-black/50">
          <p class="text-sm font-semibold text-white">New project</p>
          <form method="post" class="mt-3 space-y-3">
            <?= $hidden ?><input type="hidden" name="action" value="new_project">
            <label class="block text-xs font-medium text-slate-300">Website or client name<input class="<?= UI_INPUT ?>" name="name" maxlength="60" required placeholder="e.g. Sharma Coaching"></label>
            <label class="block text-xs font-medium text-slate-300">Payment gateway<select class="<?= UI_INPUT ?>" name="gateway"><option value="cashfree">Cashfree</option><option value="razorpay">Razorpay</option></select></label>
            <button class="<?= UI_BTN ?> w-full">Create project</button>
          </form>
        </div>
      </details>
      <?= $barItem($tabUrl . 'settings', 'settings', 'Settings', $tab === 'settings') ?>
      <?php if ($me['is_admin']): ?><?= $barItem('admin.php', 'admin', 'Admin', false) ?><?php endif; ?>
    </nav>

    <?php if ($flash): ?>
      <p class="rounded-xl px-4 py-3 text-sm <?= $flash[0] === 'ok' ? 'bg-emerald-500/15 text-emerald-200' : 'bg-red-500/15 text-red-200' ?>"><?= e($flash[1]) ?></p>
    <?php endif; ?>
    <?php if ($current['test_event_code'] !== ''): ?>
      <p class="rounded-xl bg-amber-500/15 px-4 py-3 text-sm text-amber-200"><strong>Test mode is ON for this project.</strong> Real purchases are also sent with the Test Event Code. Remove it after testing.</p>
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
document.addEventListener('click', (event) => {
  document.querySelectorAll('details[data-popup][open]').forEach((menu) => {
    if (!menu.contains(event.target)) menu.open = false;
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
