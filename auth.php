<?php
/** Sessions, CSRF, security headers and small view helpers. */
declare(strict_types=1);

defined('APP') || exit;

require_once __DIR__ . '/db.php';

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/** Public URL of the folder this app is installed in, without a trailing slash. */
function base_url(): string
{
    if (APP_URL !== '') {
        return rtrim(APP_URL, '/');
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    // The Host header comes from the visitor, so only known names are trusted.
    if (!preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host) || !in_array(strtolower(explode(':', $host)[0]), ALLOWED_HOSTS, true)) {
        $host = ALLOWED_HOSTS[0];
    }
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

    return (is_https() ? 'https' : 'http') . '://' . $host . $dir;
}

function webhook_url(array $project): string
{
    return base_url() . '/webhook.php?token=' . $project['webhook_token'];
}

function csp_nonce(): string
{
    static $nonce = null;

    return $nonce ??= base64_encode(random_bytes(16));
}

function start_app_session(): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; script-src https://cdn.tailwindcss.com 'nonce-" . csp_nonce()
        . "'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

    ini_set('session.use_strict_mode', '1');
    session_name('capi_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);
        exit('Invalid or expired form. Go back, reload the page and try again.');
    }
}

/** A POST field as a trimmed string (arrays sent by attackers become ''). */
function post(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

/** The signed-in user's row, or null. Blocking a user or changing their password ends their sessions. */
function current_user(): ?array
{
    if (!isset($_SESSION['uid'], $_SESSION['auth'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? AND blocked = 0');
    $stmt->execute([(int) $_SESSION['uid']]);
    $user = $stmt->fetch();

    return $user && hash_equals(hash('sha256', $user['password_hash']), (string) $_SESSION['auth']) ? $user : null;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function log_in(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['uid']  = (int) $user['id'];
    $_SESSION['auth'] = hash('sha256', $user['password_hash']);
    unset($_SESSION['csrf']);
}

/** Find a user by email address or username. */
function find_user(string $login): ?array
{
    $login = mb_strtolower(trim($login));
    if ($login === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE email = ? OR username = ? LIMIT 1');
    $stmt->execute([$login, $login]);

    return $stmt->fetch() ?: null;
}

function signups_open(): bool
{
    return setting('admin_hash') !== '' && setting('signups_open', '1') === '1';
}

/** Max 5 failed attempts per IP in 15 minutes. */
function too_many_attempts(): bool
{
    db()->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $stmt->execute([$_SERVER['REMOTE_ADDR'] ?? '']);

    return (int) $stmt->fetchColumn() >= 5;
}

function record_failed_attempt(): void
{
    db()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$_SERVER['REMOTE_ADDR'] ?? '', time()]);
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page_header(string $title): void
{
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="theme-color" content="#0e0e10">'
        . '<title>' . e($title) . '</title>'
        . '<link rel="icon" type="image/png" href="logo.png"><link rel="apple-touch-icon" href="logo.png">'
        . '<script src="https://cdn.tailwindcss.com"></script>'
        . '<style>:root{color-scheme:dark}html{scroll-behavior:smooth}@view-transition{navigation:auto}::view-transition-group(*){animation-duration:.28s;animation-timing-function:cubic-bezier(.3,.7,.2,1)}body{background-color:#0e0e10}'
        . '@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}}'
        . 'select option{background:#1f1f22}input[type=date]{-webkit-appearance:none;appearance:none;display:block;width:100%;min-width:0;min-height:2.75rem}input[type=date]::-webkit-date-and-time-value{text-align:left}@media(max-width:640px){input,select{font-size:16px!important}}</style>'
        . '</head><body class="min-h-screen text-slate-200 antialiased">';
}

function page_footer(): void
{
    // Show / hide button for every password box.
    echo '<script nonce="' . csp_nonce() . '">'
        . <<<'JS'
document.querySelectorAll('input[type=password]').forEach((input) => {
  const svg = (inner) => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.8"/>' + inner + '</svg>';
  const box = document.createElement('span');
  box.style.cssText = 'position:relative;display:block;flex:1;min-width:0';
  input.parentNode.insertBefore(box, input);
  box.appendChild(input);
  input.style.paddingRight = '2.75rem';
  const button = document.createElement('button');
  button.type = 'button';
  button.style.cssText = 'position:absolute;right:0;bottom:0;top:' + getComputedStyle(input).marginTop + ';width:2.75rem;display:flex;align-items:center;justify-content:center;color:#94a3b8';
  const paint = () => {
    const hidden = input.type === 'password';
    button.innerHTML = svg(hidden ? '' : '<path d="M4 4l16 16"/>');
    button.setAttribute('aria-label', hidden ? 'Show password' : 'Hide password');
  };
  button.addEventListener('click', () => { input.type = input.type === 'password' ? 'text' : 'password'; paint(); });
  paint();
  box.appendChild(button);
});
JS
        . '</script></body></html>';
}
