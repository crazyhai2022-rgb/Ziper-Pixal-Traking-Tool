<?php
/** Public endpoint for Cashfree and Razorpay. URL: webhook.php?token=SECRET */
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

// The token in the URL tells us which project (website / client) this payment belongs to.
$token   = $_GET['token'] ?? '';
$project = is_string($token) && $token !== '' ? project_by_token($token) : null;
if ($project === null) {
    reply(401, ['ok' => false, 'error' => 'Invalid token.']);
}

$raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
if (strlen($raw) > MAX_BODY_BYTES) {
    reply(413, ['ok' => false, 'error' => 'Payload too large.']);
}

// The dashboard test button proves itself with a header only this server can compute.
$simHeader   = (string) ($_SERVER['HTTP_X_SIMULATOR_SIGNATURE'] ?? '');
$isSimulator = $simHeader !== '' && hash_equals(hash_hmac('sha256', $raw, setting('app_key')), $simHeader);
$gateway     = $project['gateway'] === 'razorpay' ? 'razorpay' : 'cashfree';
$source      = $isSimulator ? 'simulator' : $gateway;

$payload = json_decode($raw, true);
// Checked first, so the log says what is really wrong when the URL is pasted into the other gateway.
if (is_array($payload) && !in_array(payload_gateway($payload), ['', $gateway], true)) {
    insert_log((int) $project['id'], $source, 'rejected', 'This project is set to ' . ucfirst($gateway) . ', but the webhook came from ' . ucfirst(payload_gateway($payload)) . '.', $raw, $payload);
    reply(400, ['ok' => false, 'error' => 'Wrong payment gateway for this project.']);
}

$secret = (string) $project[$gateway . '_secret'];
if ($secret !== '') {
    if ($gateway === 'razorpay') {
        $signature = (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
        $expected  = razorpay_signature($raw, $secret);
    } else {
        $signature = (string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');
        $expected  = cashfree_signature($raw, (string) ($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''), $secret);
    }
    if ($signature === '' || !hash_equals($expected, $signature)) {
        insert_log((int) $project['id'], $source, 'rejected', 'Signature check failed. Check the ' . ucfirst($gateway) . ' secret in Settings.', $raw, is_array($payload) ? $payload : []);
        reply(401, ['ok' => false, 'error' => 'Invalid signature.']);
    }
}

if (!is_array($payload)) {
    insert_log((int) $project['id'], $source, 'rejected', 'Body is not valid JSON.', $raw);
    reply(400, ['ok' => false, 'error' => 'Invalid JSON.']);
}
// Save first, so nothing is lost even if the Meta call crashes.
$logId = insert_log((int) $project['id'], $source, 'received', 'Waiting to be sent.', $raw, $payload);

if ($isSimulator) {
    reply(200, ['ok' => true] + process_log($logId));
}

reply_and_continue(['ok' => true]);
process_log($logId);
retry_stuck();
