<?php
/** First-run setup and login. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';

start_app_session();

if (is_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

$isSetup = setting('admin_hash') === '';
$keyFile = DATA_DIR . '/setup_key.txt';
$error   = '';

// Only someone with file access to the hosting account can create the admin.
if ($isSetup && !is_file($keyFile)) {
    file_put_contents($keyFile, bin2hex(random_bytes(12)) . "\n");
    @chmod($keyFile, 0600);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $username = post('username');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (too_many_attempts()) {
        $error = 'Too many attempts. Wait 15 minutes.';
    } elseif ($isSetup) {
        if (!hash_equals(trim((string) file_get_contents($keyFile)), post('setup_key'))) {
            record_failed_attempt();
            $error = 'Wrong setup key. Copy it from data/setup_key.txt.';
        } elseif ($username === '' || strlen($password) < 10) {
            $error = 'Enter a username and a password of at least 10 characters.';
        } else {
            // INSERT OR IGNORE: the first admin wins if two setups race.
            db()->prepare("INSERT OR IGNORE INTO settings (k, v) VALUES ('admin_hash', ?)")
                ->execute([password_hash($password, PASSWORD_DEFAULT)]);
            set_setting('admin_user', $username);
            @unlink($keyFile);
            log_in();
            header('Location: dashboard.php');
            exit;
        }
    } elseif (hash_equals(setting('admin_user'), $username) && password_verify($password, setting('admin_hash'))) {
        log_in();
        header('Location: dashboard.php');
        exit;
    } else {
        record_failed_attempt();
        $error = 'Wrong username or password.';
    }
}

$input = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200';

page_header($isSetup ? 'Setup' : 'Login');
?>
<main class="flex min-h-screen items-center justify-center p-4">
  <form method="post" class="w-full max-w-sm space-y-4 rounded-2xl bg-white p-8 shadow-lg">
    <div>
      <h1 class="text-xl font-bold">Cashfree → Meta CAPI</h1>
      <p class="text-sm text-slate-500"><?= $isSetup ? 'Create your admin account' : 'Sign in to your dashboard' ?></p>
    </div>
    <?php if ($error !== ''): ?>
      <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"><?= e($error) ?></p>
    <?php endif; ?>
    <?= csrf_field() ?>
    <?php if ($isSetup): ?>
      <label class="block text-sm font-medium">Setup key
        <input class="<?= $input ?>" name="setup_key" required autocomplete="off">
        <span class="mt-1 block text-xs font-normal text-slate-500">Open <code>data/setup_key.txt</code> in Hostinger File Manager and paste it here.</span>
      </label>
    <?php endif; ?>
    <label class="block text-sm font-medium">Username
      <input class="<?= $input ?>" name="username" required autocomplete="username">
    </label>
    <label class="block text-sm font-medium">Password
      <input class="<?= $input ?>" type="password" name="password" required
             <?= $isSetup ? 'minlength="10" autocomplete="new-password"' : 'autocomplete="current-password"' ?>>
    </label>
    <button class="w-full rounded-lg bg-indigo-600 py-2 font-semibold text-white hover:bg-indigo-700">
      <?= $isSetup ? 'Create account' : 'Sign in' ?>
    </button>
  </form>
</main>
<?php
page_footer();
