<?php
/** Settings page: profile, payment gateway, Meta, test and delete. */
declare(strict_types=1);

defined('APP') || exit;

$isRazorpay = $current['gateway'] === 'razorpay';
$secretKey  = $isRazorpay ? 'razorpay_secret' : 'cashfree_secret';

$secretField = static function (string $key, string $label) use ($current): void {
    $saved = $current[$key] !== ''; ?>
    <div class="text-sm">
      <label class="block font-medium"><?= e($label) ?>
        <input class="<?= UI_INPUT ?>" type="password" name="<?= $key ?>" autocomplete="new-password" placeholder="<?= $saved ? 'Saved ✓ (leave empty to keep)' : 'Not set' ?>">
      </label>
      <?php if ($saved): ?>
        <label class="mt-1 flex items-center gap-2 text-xs text-slate-400"><input type="checkbox" name="clear_<?= $key ?>"> Remove saved value</label>
      <?php endif; ?>
    </div>
<?php };
?>
<section class="<?= UI_CARD ?>">
  <h2 class="text-sm font-semibold sm:text-base">Graph</h2>
  <label class="mt-3 flex min-h-[44px] cursor-pointer items-center justify-between gap-3">
    <span>
      <span class="block text-sm font-medium">Compare line</span>
      <span class="block text-xs text-slate-400">Show yesterday or the previous period as a second line. When it is off, only the current line is shown.</span>
    </span>
    <input type="checkbox" id="compare-toggle" class="peer sr-only" checked>
    <span class="relative h-7 w-12 shrink-0 rounded-full bg-white/15 transition-colors after:absolute after:left-1 after:top-1 after:h-5 after:w-5 after:rounded-full after:bg-white after:transition-transform peer-checked:bg-[#15803d] peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-emerald-300"></span>
  </label>
</section>
<script nonce="<?= csp_nonce() ?>">
(() => {
  const box = document.getElementById('compare-toggle');
  try {
    box.checked = localStorage.getItem('spt-compare') !== '0';
    box.addEventListener('change', () => localStorage.setItem('spt-compare', box.checked ? '1' : '0'));
  } catch (e) { box.disabled = true; }
})();
</script>

<section class="<?= UI_CARD ?>" id="profile">
  <h2 class="mb-3 text-sm font-semibold sm:text-base">Project profile</h2>
  <form method="post" class="space-y-4">
    <?= $hidden ?><input type="hidden" name="action" value="save">
    <label class="block max-w-md text-sm font-medium">Project name<input class="<?= UI_INPUT ?>" name="name" maxlength="60" required value="<?= e($current['name']) ?>"></label>
    <fieldset>
      <legend class="mb-2 text-sm font-medium">Choose a photo (DP)</legend>
      <?php $i = 0; foreach (avatar_groups() as $group => $names): ?>
        <p class="mb-2 mt-4 text-xs font-medium text-slate-400"><?= e($group) ?></p>
        <div class="grid grid-cols-5 gap-x-1 gap-y-3 sm:flex sm:flex-wrap sm:gap-3">
          <?php foreach ($names as $avatarName): ?>
            <label class="min-w-0 cursor-pointer text-center text-[10px] sm:w-[4.5rem] sm:text-xs">
              <input type="radio" name="avatar" value="<?= $i ?>" class="peer sr-only" <?= (int) $current['avatar'] === $i ? 'checked' : '' ?>>
              <span class="mx-auto block w-fit rounded-full p-0.5 ring-2 ring-transparent peer-checked:ring-emerald-400 peer-focus-visible:ring-emerald-200"><?= avatar_svg($i++, 'h-12 w-12 sm:h-14 sm:w-14') ?></span>
              <?= e($avatarName) ?>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </fieldset>
    <button class="<?= UI_BTN ?>">Save profile</button>
  </form>
</section>

<section class="<?= UI_CARD ?>" id="gateway">
  <h2 class="text-sm font-semibold sm:text-base">1. Connect payment gateway</h2>
  <p class="mb-3 text-sm text-slate-400">One project uses one gateway. To use both, make a separate project for each.</p>
  <form method="post" class="space-y-4" autocomplete="off" <?= $lastWebhook ? 'data-confirm="Payments are already coming in. If you change the gateway, webhooks from the old one will be rejected. Save?"' : '' ?>>
    <?= $hidden ?><input type="hidden" name="action" value="save">
    <div class="grid gap-3 sm:grid-cols-2">
      <?php foreach (['cashfree' => ['Cashfree', 'Payment Forms and Payment Gateway'], 'razorpay' => ['Razorpay', 'Checkout, Payment Links and Pages']] as $key => [$title, $note]): ?>
        <label class="cursor-pointer">
          <input type="radio" name="gateway" value="<?= $key ?>" class="peer sr-only" <?= $current['gateway'] === $key ? 'checked' : '' ?>>
          <span class="block rounded-2xl border-2 border-white/10 p-4 peer-checked:border-emerald-400 peer-checked:bg-emerald-400/10 peer-focus-visible:ring-2">
            <span class="block font-bold"><?= $title ?></span><span class="text-xs text-slate-400"><?= $note ?></span>
          </span>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
      <?php $secretField($secretKey, $isRazorpay ? 'Razorpay Webhook Secret (recommended)' : 'Cashfree Secret Key (optional)'); ?>
      <label class="block text-sm font-medium">Default currency<input class="<?= UI_INPUT ?>" name="currency" maxlength="3" value="<?= e($current['currency']) ?>"></label>
    </div>
    <button class="<?= UI_BTN ?>">Save gateway</button>
  </form>

  <div class="mt-5 rounded-2xl bg-white/[0.04] p-4">
    <p class="text-sm font-bold">Your <?= $gatewayName ?> Webhook URL</p>
    <div class="mt-1 flex flex-col gap-2 sm:flex-row">
      <input id="webhook-url" class="<?= UI_INPUT ?> mt-0 font-mono" readonly value="<?= e(webhook_url($current)) ?>">
      <button type="button" id="copy-btn" class="<?= UI_BTN ?> whitespace-nowrap">Copy URL</button>
    </div>
    <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm text-slate-300">
      <?php if ($isRazorpay): ?>
        <li>Razorpay Dashboard → <b>Accounts &amp; Settings</b> → <b>Webhooks</b> → <b>+ Add New Webhook</b></li>
        <li>Paste the URL above. Type a <b>Secret</b> of your own, and save the same secret here.</li>
        <li>Active Events: tick <b>payment.captured</b> (for Payment Links also <b>payment_link.paid</b>).</li>
        <li>Create Webhook. Use Live mode: test-mode payments would be counted as money.</li>
      <?php else: ?>
        <li>Cashfree → your Payment Form → <b>Settings</b> → <b>Webhooks</b> (or Developers → Webhooks for Payment Gateway)</li>
        <li>Paste the URL above and choose version <b>2023-08-01</b> if asked.</li>
        <li>Save, then press the test button there.</li>
      <?php endif; ?>
    </ol>
    <form method="post" class="mt-3" data-confirm="Create a new token? The current webhook URL will stop working.">
      <?= $hidden ?><input type="hidden" name="action" value="regenerate">
      <button class="<?= UI_BTN2 ?>">Regenerate Secret Token</button>
    </form>
  </div>
</section>

<section class="<?= UI_CARD ?>">
  <h2 class="mb-3 text-sm font-semibold sm:text-base">2. Connect Meta (Facebook) <?= $metaReady ? '<span class="rounded-full bg-green-100 px-2 text-xs text-emerald-300">Connected</span>' : '' ?></h2>
  <form method="post" class="grid gap-4 sm:grid-cols-2" autocomplete="off">
    <?= $hidden ?><input type="hidden" name="action" value="save">
    <label class="block text-sm font-medium">Meta Pixel ID<input class="<?= UI_INPUT ?>" name="pixel_id" inputmode="numeric" value="<?= e($current['pixel_id']) ?>"></label>
    <?php $secretField('access_token', 'Conversions API Access Token'); ?>
    <label class="block text-sm font-medium">Meta Test Event Code (optional)<input class="<?= UI_INPUT ?>" name="test_event_code" placeholder="TEST12345" value="<?= e($current['test_event_code']) ?>"></label>
    <label class="block text-sm font-medium">Action Source
      <select class="<?= UI_INPUT ?>" name="action_source">
        <?php foreach (['website', 'system_generated', 'other'] as $option): ?>
          <option <?= $current['action_source'] === $option ? 'selected' : '' ?>><?= $option ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="sm:col-span-2"><button class="<?= UI_BTN ?>">Save Meta settings</button></div>
  </form>
</section>

<section class="<?= UI_CARD ?>">
  <h2 class="text-sm font-semibold sm:text-base">3. Test connection</h2>
  <p class="mb-3 text-sm text-slate-400">Sends a fake ₹499 <?= $gatewayName ?> webhook to this project and shows Meta's reply. No money is involved.</p>
  <form method="post" class="space-y-2">
    <?= $hidden ?><input type="hidden" name="action" value="test">
    <?php if ($current['test_event_code'] === ''): ?>
      <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="send_live"> No test code saved: send it as a real event to this project's Pixel</label>
    <?php endif; ?>
    <button class="<?= UI_BTN ?>">Test Webhook &amp; CAPI</button>
  </form>
  <?php if ($testResult): ?>
    <pre class="<?= UI_PRE ?> mt-3"><?= e(json_encode($testResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
  <?php endif; ?>
</section>

<?php if (count($allProjects) > 1): ?>
  <section class="rounded-2xl border border-red-500/30 bg-red-500/5 p-6">
    <h2 class="font-semibold text-red-300">Delete this project</h2>
    <p class="mb-3 text-sm text-slate-400">Removes "<?= e($current['name']) ?>", its settings, payment history and logs. Its webhook URL stops working. This cannot be undone.</p>
    <form method="post" data-confirm="Delete the project &quot;<?= e($current['name']) ?>&quot; with its payment history and logs?">
      <?= $hidden ?><input type="hidden" name="action" value="delete_project">
      <button class="rounded-xl border border-red-500/40 bg-red-500/10 px-4 py-2 text-sm font-semibold text-red-300 hover:bg-red-500/20">Delete project</button>
    </form>
  </section>
<?php endif; ?>
