<?php
/** Public endpoint for Cashfree. URL: webhook.php?token=SECRET */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/capi.php';

function reply(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

/** Send 200 to Cashfree now and keep running, so a slow Meta API never causes a webhook timeout. */
function reply_and_continue(array $body): void
{
    ignore_user_abort(true);
    $json = (string) json_encode($body);
    http_response_code(200);
    header('Content-Type: application/json');
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}

header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reply(405, ['ok' => false, 'error' => 'Only POST is allowed.']);
}

$token = $_GET['token'] ?? '';
if (!is_string($token) || !hash_equals(setting('webhook_token'), $token)) {
    reply(401, ['ok' => false, 'error' => 'Invalid token.']);
}

$raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
if (strlen($raw) > MAX_BODY_BYTES) {
    reply(413, ['ok' => false, 'error' => 'Payload too large.']);
}

// The dashboard test button proves itself with a header only this server can compute.
$simHeader   = (string) ($_SERVER['HTTP_X_SIMULATOR_SIGNATURE'] ?? '');
$isSimulator = $simHeader !== '' && hash_equals(hash_hmac('sha256', $raw, setting('app_key')), $simHeader);
$source      = $isSimulator ? 'simulator' : 'cashfree';

$secret = setting('cashfree_secret');
if ($secret !== '') {
    $signature = (string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');
    $timestamp = (string) ($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '');
    if ($signature === '' || !hash_equals(cashfree_signature($raw, $timestamp, $secret), $signature)) {
        $decoded = json_decode($raw, true);
        insert_log($source, 'rejected', 'Signature check failed. Check the Cashfree Secret Key.', $raw, is_array($decoded) ? $decoded : []);
        reply(401, ['ok' => false, 'error' => 'Invalid signature.']);
    }
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    insert_log($source, 'rejected', 'Body is not valid JSON.', $raw);
    reply(400, ['ok' => false, 'error' => 'Invalid JSON.']);
}

// Save first, so nothing is lost even if the Meta call crashes.
$logId = insert_log($source, 'received', 'Waiting to be sent.', $raw, $payload);

if ($isSimulator) {
    reply(200, ['ok' => true] + process_log($logId));
}

reply_and_continue(['ok' => true]);
process_log($logId);
