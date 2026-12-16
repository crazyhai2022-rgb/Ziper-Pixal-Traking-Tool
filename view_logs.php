<?php
/** Logs page: the last 50 webhooks of this project. */
declare(strict_types=1);

defined('APP') || exit;

$logs = db()->prepare('SELECT * FROM webhook_logs WHERE project_id = ? ORDER BY id DESC LIMIT 50');
$logs->execute([$pid]);
$logs = $logs->fetchAll();

$pretty = static function (?string $json): string {
    if ($json === null || $json === '') {
        return '—';
    }
    $data = json_decode($json);

    return $data === null ? $json : (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};

$badge = [
    'success'   => 'bg-emerald-500/20 text-emerald-200',
    'failed'    => 'bg-red-500/20 text-red-200',
    'rejected'  => 'bg-red-500/20 text-red-200',
    'received'  => 'bg-amber-500/20 text-amber-200',
    'duplicate' => 'bg-white/10 text-slate-300',
    'ignored'   => 'bg-white/10 text-slate-300',
];

?>
  <section class="<?= UI_CARD ?>">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <h2 class="font-semibold">Webhook &amp; CAPI Logs <span class="text-sm font-normal text-slate-400">(last 50)</span></h2>
      <div class="flex items-center gap-3">
        <label class="flex items-center gap-1 text-sm"><input type="checkbox" id="auto-refresh"> Auto refresh</label>
        <a href="dashboard.php?p=<?= $pid ?>&tab=logs" class="<?= UI_BTN2 ?>">Refresh</a>
        <form method="post" data-confirm="Delete all logs of this project?"><?= $hidden ?><input type="hidden" name="action" value="clear_logs"><button class="<?= UI_BTN2 ?>">Clear</button></form>
      </div>
    </div>
    <?php if (!$logs): ?>
      <p class="py-6 text-center text-sm text-slate-400">No webhooks yet. Run the test on the Settings page.</p>
    <?php endif; ?>
    <ul class="divide-y divide-white/10">
      <?php foreach ($logs as $log): ?>
        <li class="py-3 text-sm">
          <div class="grid gap-1 sm:grid-cols-[9rem_1fr_7rem_12rem_6rem] sm:items-center sm:gap-3">
            <span class="text-slate-400"><?= e(date('d M, H:i:s', (int) $log['received_at'])) ?></span>
            <span class="break-all font-mono text-xs"><?= e($log['order_id'] ?: '—') ?><br><span class="text-slate-400"><?= e($log['payment_id']) ?><?= $log['source'] === 'simulator' ? ' · test' : '' ?></span></span>
            <span class="font-medium"><?= $log['amount'] === null ? '—' : e($log['currency'] . ' ' . number_format((float) $log['amount'], 2)) ?></span>
            <span class="break-all text-xs"><?= e($log['email_masked']) ?><br><?= e($log['phone_masked']) ?></span>
            <span class="justify-self-start rounded-full px-2 py-1 text-xs font-semibold capitalize <?= $badge[$log['status']] ?? '' ?>"><?= e($log['status']) ?></span>
          </div>
          <details class="mt-1" data-log>
            <summary class="cursor-pointer text-xs text-emerald-300">View Raw Payload &amp; Response</summary>
            <p class="my-2 text-xs"><?= e($log['message']) ?><?= $log['http_code'] !== null ? ' (HTTP ' . e($log['http_code']) . ')' : '' ?></p>
            <div class="grid gap-2 md:grid-cols-3">
              <div><h3 class="mb-1 text-xs font-semibold">From <?= e($log['source'] === 'simulator' ? $gatewayName : ucfirst($log['source'])) ?></h3><pre class="<?= UI_PRE ?>"><?= e($pretty($log['raw_payload'])) ?></pre></div>
              <div><h3 class="mb-1 text-xs font-semibold">Sent to Meta</h3><pre class="<?= UI_PRE ?>"><?= e($pretty($log['capi_request'])) ?></pre></div>
              <div><h3 class="mb-1 text-xs font-semibold">Meta response</h3><pre class="<?= UI_PRE ?>"><?= e($pretty($log['capi_response'])) ?></pre></div>
            </div>
          </details>
          <?php if ($log['status'] === 'failed' || $log['status'] === 'received'): ?>
            <form method="post" class="mt-2"><?= $hidden ?><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= (int) $log['id'] ?>"><button class="<?= UI_BTN2 ?>">Retry</button></form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>

