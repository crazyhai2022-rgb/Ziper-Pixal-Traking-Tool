<?php
/** SQLite connection, schema, and per-project helpers. Everything is created/upgraded on first use. */
declare(strict_types=1);

defined('APP') || exit;

require_once __DIR__ . '/config.php';

/** Columns of a project that the dashboard is allowed to change. */
const PROJECT_FIELDS = ['name', 'pixel_id', 'access_token', 'cashfree_secret', 'test_event_code', 'currency', 'action_source',
    'gateway', 'razorpay_secret', 'avatar'];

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

    // Global settings: admin login and the key used by the dashboard test button.
    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    // One row per website / client.
    $pdo->exec("CREATE TABLE IF NOT EXISTS projects (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        webhook_token TEXT NOT NULL UNIQUE,
        pixel_id TEXT NOT NULL DEFAULT '',
        access_token TEXT NOT NULL DEFAULT '',
        cashfree_secret TEXT NOT NULL DEFAULT '',
        test_event_code TEXT NOT NULL DEFAULT '',
        currency TEXT NOT NULL DEFAULT 'INR',
        action_source TEXT NOT NULL DEFAULT 'website',
        created_at INTEGER NOT NULL
    )");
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
    // One row per Purchase already sent (or being sent). Key is "projectId|eventId", so a retry never double counts.
    $pdo->exec('CREATE TABLE IF NOT EXISTS sent_events (event_id TEXT PRIMARY KEY, state TEXT NOT NULL, updated_at INTEGER NOT NULL)');
    // Money received, one row per order. Never pruned, so reports stay correct.
    $pdo->exec('CREATE TABLE IF NOT EXISTS payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        order_key TEXT NOT NULL,
        order_id TEXT,
        payment_id TEXT,
        amount REAL NOT NULL,
        currency TEXT NOT NULL,
        paid_at INTEGER NOT NULL,
        name TEXT,
        email TEXT,
        phone TEXT,
        meta_sent INTEGER NOT NULL DEFAULT 0,
        UNIQUE (project_id, order_key)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_time ON payments (project_id, paid_at)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT UNIQUE,
        username TEXT UNIQUE,
        password_hash TEXT NOT NULL,
        category TEXT NOT NULL DEFAULT \'\',
        is_admin INTEGER NOT NULL DEFAULT 0,
        blocked INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');

    // Upgrade from the single-project version of this app.
    $columns = array_column($pdo->query('PRAGMA table_info(webhook_logs)')->fetchAll(), 'name');
    if (!in_array('project_id', $columns, true)) {
        $pdo->exec('ALTER TABLE webhook_logs ADD COLUMN project_id INTEGER');
    }
    add_column($pdo, 'webhook_logs', 'retry_count', 'INTEGER NOT NULL DEFAULT 0');
    add_column($pdo, 'webhook_logs', 'retried_at', 'INTEGER NOT NULL DEFAULT 0');
    add_column($pdo, 'projects', 'gateway', "TEXT NOT NULL DEFAULT 'cashfree'");
    add_column($pdo, 'projects', 'razorpay_secret', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'projects', 'avatar', 'INTEGER NOT NULL DEFAULT 0');
    add_column($pdo, 'payments', 'gateway', "TEXT NOT NULL DEFAULT 'cashfree'");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_logs_project ON webhook_logs (project_id, id)');

    $pdo->exec('INSERT OR IGNORE INTO settings (k, v) VALUES (\'app_key\', \'' . bin2hex(random_bytes(24)) . '\')');

    add_column($pdo, 'projects', 'user_id', 'INTEGER NOT NULL DEFAULT 0');
    migrate_to_projects($pdo);
    ensure_admin($pdo);

    @chmod(DB_FILE, 0600);

    return $pdo;
}

/**
 * Turns the admin created by setup (or by an older version of this app) into user #1
 * and gives that user every project that existed before accounts were added.
 */
function ensure_admin(PDO $pdo): void
{
    if ($pdo->query('SELECT 1 FROM users WHERE is_admin = 1 LIMIT 1')->fetchColumn()) {
        return;
    }
    $get = static fn (string $k): string => (string) $pdo->query("SELECT v FROM settings WHERE k = '$k'")->fetchColumn();
    if ($get('admin_hash') === '' || $get('admin_user') === '') {
        return;
    }

    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if (!$pdo->query('SELECT 1 FROM users WHERE is_admin = 1 LIMIT 1')->fetchColumn()) {
            $pdo->prepare('INSERT INTO users (name, username, password_hash, is_admin, created_at) VALUES (?, ?, ?, 1, ?)')
                ->execute([$get('admin_user'), strtolower($get('admin_user')), $get('admin_hash'), time()]);
            $pdo->exec('UPDATE projects SET user_id = ' . (int) $pdo->lastInsertId() . ' WHERE user_id = 0');
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/** Adds a column to an existing database. Safe to call on every request. */
function add_column(PDO $pdo, string $table, string $column, string $type): void
{
    if (in_array($column, array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name'), true)) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE $table ADD COLUMN $column $type");
    } catch (PDOException $e) {
        // Another request added it at the same moment.
        if (!str_contains($e->getMessage(), 'duplicate column')) {
            throw $e;
        }
    }
}

/**
 * Creates the first project. If the old single-project settings exist they are moved into it,
 * and the old webhook token is kept so the URL already saved in Cashfree keeps working.
 */
function migrate_to_projects(PDO $pdo): void
{
    if ((int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn() > 0) {
        return;
    }

    $pdo->exec('BEGIN IMMEDIATE'); // only one request may create the first project
    try {
        if ((int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn() === 0) {
            $old = [];
            foreach ($pdo->query('SELECT k, v FROM settings')->fetchAll() as $row) {
                $old[$row['k']] = $row['v'];
            }
            $pdo->prepare('INSERT INTO projects
                (id, name, webhook_token, pixel_id, access_token, cashfree_secret, test_event_code, currency, action_source, created_at)
                VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    'My first project',
                    ($old['webhook_token'] ?? '') !== '' ? $old['webhook_token'] : bin2hex(random_bytes(24)),
                    $old['pixel_id'] ?? '', $old['access_token'] ?? '', $old['cashfree_secret'] ?? '',
                    $old['test_event_code'] ?? '', ($old['currency'] ?? '') ?: 'INR', ($old['action_source'] ?? '') ?: 'website',
                    time(),
                ]);
            $pdo->exec('UPDATE webhook_logs SET project_id = 1 WHERE project_id IS NULL');
            $pdo->exec("UPDATE sent_events SET event_id = '1|' || event_id WHERE event_id NOT LIKE '%|%'");
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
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

/** The projects that belong to one user. @return array<int, array<string, mixed>> */
function projects(int $userId): array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE user_id = ? ORDER BY id');
    $stmt->execute([$userId]);

    return $stmt->fetchAll();
}

function project(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch() ?: null;
}

function project_by_token(string $token): ?array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE webhook_token = ?');
    $stmt->execute([$token]);
    $project = $stmt->fetch();

    return $project && hash_equals((string) $project['webhook_token'], $token) ? $project : null;
}

function create_project(string $name, int $userId): int
{
    $avatar = (int) db()->query('SELECT COUNT(*) FROM projects')->fetchColumn() % 10;
    db()->prepare('INSERT INTO projects (name, user_id, webhook_token, avatar, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$name, $userId, bin2hex(random_bytes(24)), $avatar, time()]);

    return (int) db()->lastInsertId();
}

/** Only whitelisted columns can be written. */
function update_project(int $id, array $fields): void
{
    $fields = array_intersect_key($fields, array_flip(PROJECT_FIELDS));
    if (!$fields) {
        return;
    }
    $set = implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($fields)));
    db()->prepare("UPDATE projects SET $set WHERE id = ?")->execute([...array_values($fields), $id]);
}

function regenerate_token(int $id): void
{
    db()->prepare('UPDATE projects SET webhook_token = ? WHERE id = ?')->execute([bin2hex(random_bytes(24)), $id]);
}

function delete_project(int $id): void
{
    db()->prepare('DELETE FROM webhook_logs WHERE project_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM payments WHERE project_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM sent_events WHERE event_id LIKE ?')->execute([$id . '|%']);
    db()->prepare('DELETE FROM projects WHERE id = ?')->execute([$id]);
}
