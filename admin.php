<?php
/** Owner's panel: all accounts, block / unblock, reset a password, open or close sign ups. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/ui.php';

start_app_session();

$me = current_user();
if ($me === null) {
    header('Location: login.php');
    exit;
}
if (!$me['is_admin']) {
    http_response_code(403);
    exit('Admins only.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $id   = (int) post('id');
    $self = $id === (int) $me['id'];
    switch (post('action')) {
        case 'signups':
            set_setting('signups_open', post('open') === '1' ? '1' : '0');
            $_SESSION['flash'] = ['ok', post('open') === '1' ? 'Sign ups are open.' : 'Sign ups are closed.'];
            break;
        case 'block':
            if ($self) {
                $_SESSION['flash'] = ['error', 'You cannot block yourself.'];
            } else {
                db()->prepare('UPDATE users SET blocked = 1 - blocked WHERE id = ? AND is_admin = 0')->execute([$id]);
                $_SESSION['flash'] = ['ok', 'Account updated.'];
            }
            break;
        case 'password':
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            if (strlen($password) < 8) {
                $_SESSION['flash'] = ['error', 'Password must be at least 8 characters.'];
                break;
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $id]);
            if ($self) {
                set_setting('admin_hash', $hash);
                $me['password_hash'] = $hash;
                log_in($me);
            }
            $_SESSION['flash'] = ['ok', 'Password changed.'];
            break;
    }
    header('Location: admin.php');
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$users = db()->query("SELECT u.*,
        (SELECT COUNT(*) FROM projects p WHERE p.user_id = u.id) AS projects,
        (SELECT COUNT(*) FROM payments y JOIN projects p ON p.id = y.project_id WHERE p.user_id = u.id) AS payments
    FROM users u ORDER BY u.is_admin DESC, u.id DESC")->fetchAll();
$open = setting('signups_open', '1') === '1';

page_header('Admin · SkyPayTrack');
?>
<div class="mx-auto max-w-4xl space-y-5 p-4 pb-16 sm:p-6">
  <header class="flex flex-wrap items-center justify-between gap-3">
    <?= brand() ?>
    <a class="<?= UI_BTN2 ?>" href="dashboard.php">← Dashboard</a>
  </header>
  <?php if ($flash): ?>
    <p class="rounded-xl px-4 py-3 text-sm <?= $flash[0] === 'ok' ? 'bg-emerald-500/15 text-emerald-200' : 'bg-red-500/15 text-red-200' ?>"><?= e($flash[1]) ?></p>
  <?php endif; ?>

  <div class="grid grid-cols-3 gap-3">
    <?php foreach (['Accounts' => count($users), 'Projects' => array_sum(array_column($users, 'projects')), 'Payments tracked' => array_sum(array_column($users, 'payments'))] as $label => $n): ?>
      <div class="<?= UI_CARD ?> !p-4"><p class="text-xs uppercase text-slate-400"><?= $label ?></p><p class="mt-1 text-2xl font-extrabold text-white"><?= number_format($n) ?></p></div>
    <?php endforeach; ?>
  </div>

  <section class="<?= UI_CARD ?> flex flex-wrap items-center justify-between gap-3">
    <div><h2 class="font-bold text-white">New sign ups</h2><p class="text-sm text-slate-400"><?= $open ? 'Open: anyone can create an account.' : 'Closed: nobody can create an account.' ?></p></div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="signups"><input type="hidden" name="open" value="<?= $open ? '0' : '1' ?>">
      <button class="<?= $open ? UI_BTN2 : UI_BTN ?>"><?= $open ? 'Close sign ups' : 'Open sign ups' ?></button></form>
  </section>

  <section class="<?= UI_CARD ?>">
    <h2 class="mb-2 font-bold text-white">Accounts</h2>
    <ul class="divide-y divide-white/10">
      <?php foreach ($users as $u): ?>
        <li class="py-4">
          <div class="flex flex-wrap items-center gap-3">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-blue-600 to-violet-500 font-bold text-white"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span>
            <div class="min-w-0 flex-1">
              <p class="truncate font-semibold text-white"><?= e($u['name']) ?>
                <?php if ($u['is_admin']): ?><span class="ml-1 rounded-full bg-violet-500/20 px-2 text-xs text-violet-200">Admin</span><?php endif; ?>
                <?php if ($u['blocked']): ?><span class="ml-1 rounded-full bg-red-500/20 px-2 text-xs text-red-200">Blocked</span><?php endif; ?></p>
              <p class="break-all text-xs text-slate-400"><?= e($u['email'] ?: $u['username']) ?><?= $u['category'] !== '' ? ' · ' . e($u['category']) : '' ?></p>
              <p class="text-xs text-slate-400">Joined <?= e(date('d M Y', (int) $u['created_at'])) ?> · <?= (int) $u['projects'] ?> projects · <?= number_format((int) $u['payments']) ?> payments</p>
            </div>
            <?php if (!$u['is_admin']): ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="block"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                <button class="<?= UI_BTN2 ?>"><?= $u['blocked'] ? 'Unblock' : 'Block' ?></button></form>
            <?php endif; ?>
          </div>
          <details class="mt-2">
            <summary class="cursor-pointer text-xs text-cyan-300">Change password</summary>
            <form method="post" class="mt-2 flex gap-2" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
              <input class="<?= UI_INPUT ?> !mt-0" type="password" name="password" minlength="8" required autocomplete="new-password" placeholder="New password">
              <button class="<?= UI_BTN ?>">Save</button></form>
          </details>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>
<?php
page_footer();
