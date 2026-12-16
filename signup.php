<?php
/** New account: name, email, business category, password. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/ui.php';

start_app_session();

if (is_logged_in()) {
    header('Location: dashboard.php');
    exit;
}

const CATEGORIES = ['E-commerce', 'Education / Coaching', 'Digital products', 'NGO / Foundation', 'Health & Fitness',
    'Real estate', 'Agency / Marketing', 'Services', 'Other'];

$open     = signups_open();
$error    = '';
$name     = mb_substr(post('name'), 0, 80);
$email    = mb_strtolower(post('email'));
$category = post('category');

if ($open && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    // At most 5 new accounts per IP address per hour.
    $key   = 'signup:' . ($_SERVER['REMOTE_ADDR'] ?? '');
    $count = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $count->execute([$key]);

    if (post('website') !== '') {
        $error = 'Sign up failed. Please try again.'; // hidden field that only bots fill in
    } elseif ((int) $count->fetchColumn() >= 5) {
        $error = 'Too many new accounts from this connection. Try again later.';
    } elseif ($name === '') {
        $error = 'Enter your name.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $error = 'Enter a valid email address.';
    } elseif (!in_array($category, CATEGORIES, true)) {
        $error = 'Choose your business category.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif (find_user($email)) {
        $error = 'An account with this email already exists. Please log in.';
    } else {
        try {
            db()->prepare('INSERT INTO users (name, email, password_hash, category, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $category, time()]);
        } catch (PDOException $e) {
            $error = 'An account with this email already exists. Please log in.';
        }
        if ($error === '') {
            db()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$key, time()]);
            $user = find_user($email);
            create_project('My first project', (int) $user['id']);
            log_in($user);
            header('Location: dashboard.php');
            exit;
        }
    }
}

page_header('Sign up');
?>
<main class="flex min-h-screen items-center justify-center p-4">
  <form method="post" class="w-full max-w-md space-y-4 rounded-[2rem] border border-white/20 bg-white/[0.07] p-7 shadow-2xl shadow-black/40 backdrop-blur-2xl sm:p-9">
    <a href="index.php" class="inline-block"><?= brand() ?></a>
    <div>
      <h1 class="text-3xl font-bold text-white">Sign up</h1>
      <p class="mt-1 text-sm text-slate-300"><?= $open ? 'Create your account in one minute' : 'New sign ups are closed right now.' ?></p>
    </div>
    <?php if ($error !== ''): ?>
      <p class="rounded-xl bg-red-500/15 px-3 py-2 text-sm text-red-200"><?= e($error) ?></p>
    <?php endif; ?>
    <?php if ($open): ?>
      <?= csrf_field() ?>
      <input type="text" name="website" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true">
      <label class="block text-sm font-medium">Name
        <input class="<?= UI_INPUT ?>" name="name" required maxlength="80" autocomplete="name" value="<?= e($name) ?>"></label>
      <label class="block text-sm font-medium">Email
        <input class="<?= UI_INPUT ?>" type="email" name="email" required autocomplete="email" value="<?= e($email) ?>"></label>
      <label class="block text-sm font-medium">Business category
        <select class="<?= UI_INPUT ?>" name="category" required>
          <option value="">Choose…</option>
          <?php foreach (CATEGORIES as $option): ?>
            <option <?= $option === $category ? 'selected' : '' ?>><?= e($option) ?></option>
          <?php endforeach; ?>
        </select></label>
      <label class="block text-sm font-medium">Password
        <input class="<?= UI_INPUT ?>" type="password" name="password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters"></label>
      <button class="<?= UI_BTN ?> w-full py-3">Create account</button>
    <?php endif; ?>
    <p class="text-center text-sm text-slate-300">Already have an account? <a class="font-semibold text-emerald-300 hover:underline" href="login.php">Login</a></p>
  </form>
</main>
<?php
page_footer();
