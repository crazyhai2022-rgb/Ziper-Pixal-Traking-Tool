<?php
/**
 * App configuration. Everything else (Pixel ID, tokens, secrets) is saved from the dashboard.
 * The getenv() overrides exist for local testing; on Hostinger just edit the values here.
 */
declare(strict_types=1);

defined('APP') || exit;

// Folder that holds the SQLite database. It is blocked from the web by .htaccess.
// For extra safety you can point it outside public_html, e.g. dirname(__DIR__) . '/capi_data'
define('DATA_DIR', getenv('APP_DATA_DIR') ?: __DIR__ . '/data');
define('DB_FILE', DATA_DIR . '/app.sqlite');

// Leave empty to auto-detect. Example: 'https://pay.yourdomain.com'
define('APP_URL', getenv('APP_URL') ?: '');

// Host names this app answers to. Links and the test button never use any other name.
define('ALLOWED_HOSTS', ['skypaytrack.site', 'www.skypaytrack.site', 'dainty-mediumorchid-turkey-47.hostingersite.com', 'localhost', '127.0.0.1']);

// Meta Graph API version. Meta retires old versions, so bump this about once a year.
define('GRAPH_API_VERSION', 'v25.0');
define('GRAPH_API_BASE', getenv('GRAPH_API_BASE') ?: 'https://graph.facebook.com');

define('DEFAULT_COUNTRY_CODE', '91');   // added to 10-digit phone numbers
define('SESSION_IDLE_SECONDS', 7200);   // auto logout after 2 hours idle
define('MAX_LOG_ROWS', 1000);           // older webhook logs are deleted
define('MAX_BODY_BYTES', 262144);       // 256 KB webhook size limit

date_default_timezone_set('Asia/Kolkata');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
