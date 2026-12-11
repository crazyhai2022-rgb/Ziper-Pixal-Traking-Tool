<?php
/** SQLite connection. The database, tables and secrets are created on first use. */
declare(strict_types=1);

defined('APP') || exit;

require_once __DIR__ . '/config.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    if (!is_dir(DATA_DIR) && !mkdir(DATA_DIR, 0700, true) && !is_dir(DATA_DIR)) {
        http_response_code(500);
        exit('Cannot create the data folder. Check folder permissions.');
    }
    // Second layer of protection in case the root .htaccess is not uploaded.
    if (!is_file(DATA_DIR . '/.htaccess')) {
        file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
    }

    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS webhook_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        received_at INTEGER NOT NULL,
        source TEXT NOT NULL,
        event_type TEXT,
        order_id TEXT,
        payment_id TEXT,
        amount REAL,
        currency TEXT,
        email_masked TEXT,
        phone_masked TEXT,
        status TEXT NOT NULL,
        message TEXT,
        raw_payload TEXT,
        capi_request TEXT,
        capi_response TEXT,
        http_code INTEGER
    )');
    // One row per Purchase already sent (or being sent) to Meta, so retries never double count.
    $pdo->exec('CREATE TABLE IF NOT EXISTS sent_events (event_id TEXT PRIMARY KEY, state TEXT NOT NULL, updated_at INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');

    $seed = $pdo->prepare('INSERT OR IGNORE INTO settings (k, v) VALUES (?, ?)');
    foreach (['webhook_token', 'app_key'] as $key) {
        $exists = $pdo->query("SELECT 1 FROM settings WHERE k = '$key'")->fetchColumn();
        if (!$exists) {
            $seed->execute([$key, bin2hex(random_bytes(24))]);
        }
    }

    @chmod(DB_FILE, 0600);

    return $pdo;
}

function setting(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();

    return $value === false ? $default : (string) $value;
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)')->execute([$key, $value]);
}
