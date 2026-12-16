<?php
/** Sign in. On a fresh install this page first creates the admin account. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/ui.php';

start_app_session();

if (is_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$isSetup = setting('admin_hash') === '';
$keyFile = DATA_DIR . '/setup_key.txt';
$error   = '';
$login   = post('username');

// Only someone with file access to the hosting account can create the admin.
if ($isSetup && !is_file($keyFile)) {
    file_put_contents($keyFile, bin2hex(random_bytes(12)) . "\n");
    @chmod($keyFile, 0600);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (too_many_attempts()) {
        $error = 'Too many attempts. Wait 15 minutes.';
    } elseif ($isSetup) {
        if (!hash_equals(trim((string) file_get_contents($keyFile)), post('setup_key'))) {
            record_failed_attempt();
            $error = 'Wrong setup key. Copy it from data/setup_key.txt.';
        } elseif ($login === '' || strlen($password) < 10) {
            $error = 'Enter a username and a password of at least 10 characters.';
        } else {
            // INSERT OR IGNORE: the first admin wins if two setups race.
            db()->prepare("INSERT OR IGNORE INTO settings (k, v) VALUES ('admin_hash', ?)")
                ->execute([password_hash($password, PASSWORD_DEFAULT)]);
            set_setting('admin_user', $login);
            ensure_admin(db());
            @unlink($keyFile);
            log_in(find_user($login));
            header('Location: dashboard.php');
            exit;
        }
    } else {
        $user = find_user($login);
        if ($user && password_verify($password, $user['password_hash'])) {
            if ($user['blocked']) {
                $error = 'This account is blocked. Contact support.';
            } else {
                log_in($user);
                header('Location: dashboard.php');
                exit;
            }
        } else {
            record_failed_attempt();
            $error = 'Wrong email, username or password.';
        }
    }
}

page_header($isSetup ? 'Setup' : 'Login');
?>
<main class="flex min-h-screen items-center justify-center p-4">
  <form method="post" class="w-full max-w-md space-y-5 rounded-[2rem] border border-white/20 bg-white/[0.07] p-7 shadow-2xl shadow-black/40 backdrop-blur-2xl sm:p-9">
    <a href="index.php" class="inline-block"><?= brand() ?></a>
    <div>
      <h1 class="text-3xl font-bold text-white"><?= $isSetup ? 'Create admin' : 'Login' ?></h1>
      <p class="mt-1 text-sm text-slate-300"><?= $isSetup ? 'Create your admin account' : 'Welcome back. Sign in to your dashboard' ?></p>
    </div>
    <?php if ($error !== ''): ?>
      <p class="rounded-xl bg-red-500/15 px-3 py-2 text-sm text-red-200"><?= e($error) ?></p>
    <?php endif; ?>
    <?= csrf_field() ?>
    <?php if ($isSetup): ?>
      <label class="block text-sm font-medium">Setup key
        <input class="<?= UI_INPUT ?>" name="setup_key" required autocomplete="off">
        <span class="mt-1 block text-xs font-normal text-slate-400">Open <code>data/setup_key.txt</code> in Hostinger File Manager and paste it here.</span>
      </label>
    <?php endif; ?>
    <label class="block text-sm font-medium"><?= $isSetup ? 'Username' : 'Email or username' ?>
      <input class="<?= UI_INPUT ?>" name="username" required autocomplete="username" autocapitalize="none" value="<?= e($login) ?>">
    </label>
    <label class="block text-sm font-medium">Password
      <input class="<?= UI_INPUT ?>" type="password" name="password" required
             <?= $isSetup ? 'minlength="10" autocomplete="new-password"' : 'autocomplete="current-password"' ?>>
    </label>
    <button class="<?= UI_BTN ?> w-full py-3"><?= $isSetup ? 'Create account' : 'Login' ?></button>
    <?php if (!$isSetup && signups_open()): ?>
      <p class="text-center text-sm text-slate-300">Don't have an account? <a class="font-semibold text-emerald-300 hover:underline" href="signup.php">Sign up</a></p>
    <?php endif; ?>
  </form>
</main>
<?php
page_footer();
