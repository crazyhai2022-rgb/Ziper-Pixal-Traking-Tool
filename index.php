<?php
/** Public home page of SkyPayTrack. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/ui.php';

start_app_session();

if (setting('admin_hash') === '') {
    header('Location: login.php');
    exit;
}

$signedIn = is_logged_in();
$signup   = signups_open();
[$ctaLink, $ctaText] = $signedIn ? ['dashboard.php', 'Open dashboard'] : ($signup ? ['signup.php', 'Create free account'] : ['login.php', 'Login']);

page_header('SkyPayTrack · Payment tracking and Meta Conversions API');
?>
<header class="mx-auto flex max-w-6xl items-center justify-between px-4 py-5">
  <?= brand('text-base sm:text-lg') ?>
  <nav class="flex items-center gap-2">
    <?php if (!$signedIn): ?><a class="<?= UI_BTN2 ?>" href="login.php">Login</a><?php endif; ?>
    <a class="<?= UI_BTN ?> <?= $signedIn ? '' : 'hidden sm:inline-block' ?>" href="<?= $ctaLink ?>"><?= $signedIn ? 'Dashboard' : $ctaText ?></a>
  </nav>
</header>

<main class="mx-auto max-w-6xl px-4">
  <section class="grid items-center gap-10 py-12 lg:grid-cols-2 lg:py-20">
    <div>
      <p class="inline-block rounded-full border border-cyan-400/30 bg-cyan-400/10 px-3 py-1 text-xs font-semibold text-cyan-200">Cashfree · Razorpay · Meta Conversions API</p>
      <h1 class="mt-5 text-4xl font-extrabold leading-tight text-white sm:text-5xl">Every payment tracked. <span class="bg-gradient-to-r from-cyan-300 to-violet-400 bg-clip-text text-transparent">Every sale sent to Meta.</span></h1>
      <p class="mt-5 max-w-xl text-lg text-slate-300">Connect your payment gateway once. SkyPayTrack sends each successful payment to your Meta Pixel as a Purchase, server to server, and shows your sales in one clean dashboard.</p>
      <div class="mt-8 flex flex-wrap gap-3">
        <a class="<?= UI_BTN ?> px-6 py-3" href="<?= $ctaLink ?>"><?= $ctaText ?> →</a>
        <a class="<?= UI_BTN2 ?> px-6 py-3" href="#how">How it works</a>
      </div>
    </div>
    <div class="rounded-[2rem] border border-white/10 bg-white/[0.05] p-5 shadow-2xl shadow-cyan-500/10 backdrop-blur-xl sm:p-7" aria-hidden="true">
      <p class="text-xs font-semibold uppercase tracking-widest text-slate-400">Example dashboard</p>
      <div class="mt-4 grid grid-cols-2 gap-3">
        <div class="rounded-2xl border border-emerald-400/20 bg-emerald-400/10 p-4"><p class="text-xs text-slate-300">Today's sales</p><p class="mt-1 text-2xl font-extrabold text-white">₹12,450</p><p class="text-xs text-emerald-300">38 transactions</p></div>
        <div class="rounded-2xl border border-violet-400/20 bg-violet-400/10 p-4"><p class="text-xs text-slate-300">Sent to Meta</p><p class="mt-1 text-2xl font-extrabold text-white">38 / 38</p><p class="text-xs text-violet-300">Purchase events</p></div>
      </div>
      <div class="mt-5 flex h-32 items-end gap-2">
        <?php foreach ([35, 52, 44, 68, 58, 80, 72, 100] as $h): ?>
          <div class="flex-1 rounded-t-lg bg-gradient-to-t from-blue-600 to-cyan-300" style="height: <?= $h ?>%"></div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="py-10">
    <h2 class="text-center text-2xl font-bold text-white sm:text-3xl">Everything in one place</h2>
    <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
      <?php foreach ([
          ['⚡', 'Server-side tracking', 'Purchases reach Meta from the server, so ad blockers and closed tabs do not lose them.'],
          ['💳', 'Cashfree and Razorpay', 'Pick your gateway, paste one webhook URL and you are connected.'],
          ['📊', 'Sales dashboard', 'Today, week, month or any dates, with full payment history and search.'],
          ['🗂️', 'Multiple projects', 'A separate Pixel, webhook and report for each website or client.'],
          ['🔁', 'Automatic retry', 'If an event does not reach Meta, it is tried again when new payments arrive.'],
          ['⬇️', 'CSV reports', 'Download payment lists and day-wise totals for Excel or Google Sheets.'],
      ] as [$emoji, $title, $text]): ?>
        <div class="<?= UI_CARD ?>"><p class="text-2xl"><?= $emoji ?></p><h3 class="mt-3 font-bold text-white"><?= $title ?></h3><p class="mt-1 text-sm text-slate-300"><?= $text ?></p></div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="py-10" id="how">
    <h2 class="text-center text-2xl font-bold text-white sm:text-3xl">Live in 3 steps</h2>
    <ol class="mt-8 grid gap-4 md:grid-cols-3">
      <?php foreach ([['Create a project', 'Sign up and name your website or business.'], ['Connect', 'Paste your webhook URL into Cashfree or Razorpay, and add your Meta Pixel ID and token.'], ['Track', 'Payments appear on your dashboard and go to Meta as Purchase events.']] as $i => [$title, $text]): ?>
        <li class="<?= UI_CARD ?>"><span class="flex h-10 w-10 items-center justify-center rounded-full bg-gradient-to-br from-blue-600 to-cyan-400 font-bold text-white"><?= $i + 1 ?></span><h3 class="mt-3 font-bold text-white"><?= $title ?></h3><p class="mt-1 text-sm text-slate-300"><?= $text ?></p></li>
      <?php endforeach; ?>
    </ol>
  </section>

  <section class="my-10 rounded-[2rem] border border-white/10 bg-gradient-to-r from-blue-600/30 to-violet-600/30 p-8 text-center backdrop-blur-xl sm:p-12">
    <h2 class="text-2xl font-bold text-white sm:text-3xl">Start tracking your payments today</h2>
    <a class="<?= UI_BTN ?> mt-6 px-6 py-3" href="<?= $ctaLink ?>"><?= $ctaText ?> →</a>
  </section>
</main>

<footer class="mx-auto max-w-6xl px-4 py-8 text-center text-xs text-slate-500">
  <p>© <?= date('Y') ?> SkyPayTrack. Not affiliated with or endorsed by Meta, Cashfree or Razorpay.</p>
</footer>
<?php
page_footer();
