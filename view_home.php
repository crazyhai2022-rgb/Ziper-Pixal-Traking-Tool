<?php
/** Dashboard page: totals, day-wise chart, full payment history and downloads. */
declare(strict_types=1);

defined('APP') || exit;

$presets = period_presets();
$from    = clean_date($_GET['from'] ?? null, $presets['This month'][0]);
$to      = clean_date($_GET['to'] ?? null, $presets['This month'][1]);
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$search  = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 60) : '';
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;

$totals = payment_totals($pid, $from, $to);
$days   = daily_totals(payment_rows($pid, $from, $to));
[$history, $matches] = payment_history($pid, $from, $to, $search, $page, $perPage);
$pages  = max(1, (int) ceil($matches / $perPage));
$query  = 'p=' . $pid . '&from=' . $from . '&to=' . $to;
$link   = static fn (array $extra): string => 'dashboard.php?' . http_build_query($extra + ['p' => $pid, 'from' => $from, 'to' => $to, 'q' => $search]) . '#history';
$plural = static fn (int $n): string => number_format($n) . ' transaction' . ($n === 1 ? '' : 's');
?>
<div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
  <?php foreach (['Today' => ['Today’s sales', 'bg-[#19191b] border-white/10'], 'This week' => ['This week', 'bg-[#19191b] border-white/10'],
                  'This month' => ['This month', 'bg-[#19191b] border-white/10'], 'All time' => ['All time', 'bg-[#19191b] border-white/10']] as $key => [$label, $colour]):
      $t = payment_totals($pid, ...$presets[$key]); ?>
    <div class="rounded-xl border p-3 sm:p-4 <?= $colour ?>">
      <p class="text-[11px] text-slate-400"><?= $label ?></p>
      <p class="mt-1 break-words text-base font-semibold sm:text-xl"><?= e(money_list($t['amounts'], $current['currency'])) ?></p>
      <p class="text-[11px] text-slate-400"><?= $plural($t['count']) ?></p>
    </div>
  <?php endforeach; ?>
</div>

<?php require __DIR__ . '/view_chart.php'; ?>

<section class="<?= UI_CARD ?>" id="report">
  <div class="flex flex-wrap gap-2">
    <?php foreach ($presets as $label => [$pFrom, $pTo]): $on = $pFrom === $from && $pTo === $to; ?>
      <a href="dashboard.php?p=<?= $pid ?>&from=<?= $pFrom ?>&to=<?= $pTo ?>#report"
         class="rounded-full border px-3 py-1 text-xs <?= $on ? 'border-[#15803d] bg-[#15803d] text-white' : 'border-white/15 text-slate-300 hover:bg-white/5' ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <form method="get" action="dashboard.php#report" class="mt-3 grid grid-cols-2 items-end gap-3 sm:flex">
    <input type="hidden" name="p" value="<?= $pid ?>">
    <label class="min-w-0 text-sm font-medium">From<input type="date" name="from" value="<?= $from ?>" class="<?= UI_INPUT ?>"></label>
    <label class="min-w-0 text-sm font-medium">To<input type="date" name="to" value="<?= $to ?>" class="<?= UI_INPUT ?>"></label>
    <button class="<?= UI_BTN ?> col-span-2">Show</button>
  </form>

  <div class="mt-5 flex flex-wrap items-end justify-between gap-3">
    <div>
      <p class="text-xs font-semibold uppercase text-slate-400"><?= e(date('d M Y', strtotime($from))) ?> – <?= e(date('d M Y', strtotime($to))) ?></p>
      <p class="text-2xl font-semibold"><?= e(money_list($totals['amounts'], $current['currency'])) ?></p>
      <p class="text-sm text-slate-300"><?= $plural($totals['count']) ?></p>
    </div>
    <div class="flex flex-wrap gap-2">
      <a href="report.php?<?= e($query) ?>" class="<?= UI_BTN ?> !px-3 !py-1.5 !text-xs">Download report</a>
      <a href="report.php?<?= e($query) ?>&type=daily" class="<?= UI_BTN2 ?> !px-3 !py-1.5 !text-xs">Day-wise summary</a>
    </div>
  </div>

  <?php if ($days): ?>
    <details class="mt-3">
      <summary class="cursor-pointer text-sm font-semibold text-emerald-300">Day-wise table</summary>
      <table class="mt-2 w-full text-sm">
        <thead><tr class="text-left text-xs uppercase text-slate-400"><th class="py-1">Date</th><th>Transactions</th><th class="text-right">Amount</th></tr></thead>
        <tbody class="divide-y divide-white/10">
          <?php foreach (array_slice($days, 0, 62) as $d): ?>
            <tr><td class="py-2"><?= e(date('d M Y, D', strtotime($d['date']))) ?></td><td><?= (int) $d['count'] ?></td><td class="text-right font-medium"><?= e(money($d['total'], $d['currency'])) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </details>
  <?php endif; ?>
</section>

<section class="<?= UI_CARD ?>" id="history">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="text-sm font-semibold sm:text-base">Payment history <span class="text-sm font-normal text-slate-400">(<?= number_format($matches) ?>)</span></h2>
    <label class="flex items-center gap-1 text-sm"><input type="checkbox" id="auto-refresh"> Auto refresh</label>
  </div>
  <form method="get" action="dashboard.php#history" class="mt-3 flex gap-2">
    <input type="hidden" name="p" value="<?= $pid ?>"><input type="hidden" name="from" value="<?= $from ?>"><input type="hidden" name="to" value="<?= $to ?>">
    <input class="<?= UI_INPUT ?> mt-0" type="search" name="q" value="<?= e($search) ?>" placeholder="Search name, email, phone or order ID">
    <button class="<?= UI_BTN ?>">Search</button>
  </form>

  <?php if (!$history): ?>
    <p class="py-8 text-center text-sm text-slate-400"><?= $search !== '' ? 'Nothing matches your search in these dates.' : 'No payments in these dates.' ?></p>
  <?php else: ?>
    <ul class="mt-2 divide-y divide-white/10">
      <?php foreach ($history as $r): $name = $r['name'] !== '' ? $r['name'] : 'Customer'; ?>
        <li class="flex items-center gap-3 py-3">
          <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-400/15 font-bold text-emerald-200"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
          <span class="min-w-0 flex-1">
            <span class="block truncate font-semibold"><?= e($name) ?></span>
            <span class="block truncate text-xs text-slate-400"><?= e($r['phone'] !== '' ? $r['phone'] : $r['email']) ?> · <?= e($r['order_id']) ?></span>
            <span class="text-xs text-slate-400"><?= e(date('g:i A, d M y', (int) $r['paid_at'])) ?> · <?= e(ucfirst((string) $r['gateway'])) ?></span>
          </span>
          <span class="shrink-0 text-right">
            <span class="block font-bold"><?= e(money((float) $r['amount'], $r['currency'])) ?></span>
            <span class="block text-xs font-semibold text-emerald-300">✓ Successful</span>
            <span class="text-xs <?= $r['meta_sent'] ? 'text-emerald-300' : 'text-amber-300' ?>"><?= $r['meta_sent'] ? 'Sent to Meta' : 'Not sent to Meta' ?></span>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($pages > 1): ?>
      <div class="mt-3 flex items-center justify-between text-sm">
        <?php if ($page > 1): ?><a class="<?= UI_BTN2 ?>" href="<?= e($link(['page' => $page - 1])) ?>">← Newer</a><?php else: ?><span></span><?php endif; ?>
        <span class="text-slate-400">Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="<?= UI_BTN2 ?>" href="<?= e($link(['page' => $page + 1])) ?>">Older →</a><?php else: ?><span></span><?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
  <p class="mt-3 text-xs text-slate-400">Successful payments this app received. Test events are not counted, and refunds or gateway fees are not subtracted.</p>
</section>
