<?php
/** Cashfree parsing, PII hashing and the Meta Conversions API call. */
declare(strict_types=1);

defined('APP') || exit;

require_once __DIR__ . '/db.php';

/** Cashfree signature = base64( HMAC-SHA256( timestamp + rawBody, secretKey ) ) */
function cashfree_signature(string $rawBody, string $timestamp, string $secret): string
{
    return base64_encode(hash_hmac('sha256', $timestamp . $rawBody, $secret, true));
}

function str_value(mixed $value): string
{
    return is_scalar($value) ? trim((string) $value) : '';
}

/**
 * Handles both webhook shapes:
 *  - Payment Forms:    type PAYMENT_FORM_ORDER_WEBHOOK, data.order.order_status = PAID
 *  - Payment Gateway:  type PAYMENT_SUCCESS_WEBHOOK,    data.payment.payment_status = SUCCESS
 */
function parse_cashfree_payload(array $payload): array
{
    $arr      = static fn (mixed $v): array => is_array($v) ? $v : [];
    $data     = $arr($payload['data'] ?? null);
    $order    = $arr($data['order'] ?? null);
    $payment  = $arr($data['payment'] ?? null);
    $form     = $arr($data['form'] ?? null);
    $customer = $arr($order['customer_details'] ?? ($data['customer_details'] ?? null));
    $type     = str_value($payload['type'] ?? '');

    $paid = false;
    if ($type === 'PAYMENT_FORM_ORDER_WEBHOOK') {
        $paid = strtoupper(str_value($order['order_status'] ?? '')) === 'PAID';
    } elseif ($type === 'PAYMENT_SUCCESS_WEBHOOK') {
        $paid = strtoupper(str_value($payment['payment_status'] ?? '')) === 'SUCCESS';
    }

    $amount = $order['order_amount'] ?? ($payment['payment_amount'] ?? null);
    $time   = strtotime(str_value($payment['payment_time'] ?? ($order['payment_time'] ?? ($payload['event_time'] ?? '')))) ?: time();

    return [
        'type'       => $type,
        'paid'       => $paid,
        'order_id'   => str_value($order['order_id'] ?? ''),
        'payment_id' => str_value($payment['cf_payment_id'] ?? ($order['transaction_id'] ?? '')),
        'amount'     => is_numeric($amount) ? round((float) $amount, 2) : null,
        'currency'   => strtoupper(str_value($order['order_currency'] ?? ($payment['payment_currency'] ?? ($form['form_currency'] ?? '')))
                        ?: setting('currency', 'INR')),
        'time'       => min($time, time()),
        'name'       => str_value($customer['customer_name'] ?? ''),
        'email'      => str_value($customer['customer_email'] ?? ''),
        'phone'      => str_value($customer['customer_phone'] ?? ''),
        'source_url' => str_value($form['form_url'] ?? ''),
    ];
}

function normalize_email(string $email): string
{
    $email = strtolower(trim($email));

    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

/** Digits only, with country code and no leading zeros or "+". */
function normalize_phone(string $phone): string
{
    $hasPlus = str_starts_with(trim($phone), '+');
    $digits  = preg_replace('/\D+/', '', $phone) ?? '';

    if (str_starts_with($digits, '00')) {
        return substr($digits, 2);
    }
    if (!$hasPlus) {
        if (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            $digits = DEFAULT_COUNTRY_CODE . $digits;
        }
    }

    return strlen($digits) >= 8 ? $digits : '';
}

/** [first, last] in lowercase without punctuation. Works with Hindi and other scripts. */
function split_name(string $name): array
{
    $name  = mb_strtolower($name, 'UTF-8');
    $name  = preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', '', $name) ?? '';
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    return [$parts[0] ?? '', count($parts) > 1 ? $parts[count($parts) - 1] : ''];
}

function build_capi_event(array $p): array
{
    [$first, $last] = split_name($p['name']);

    $user = [];
    foreach (['em' => normalize_email($p['email']), 'ph' => normalize_phone($p['phone']), 'fn' => $first, 'ln' => $last] as $key => $value) {
        if ($value !== '') {
            $user[$key] = [hash('sha256', $value)];
        }
    }
    // client_ip_address is deliberately not set: the webhook caller is Cashfree's server, not the buyer.

    $event = [
        'event_name'    => 'Purchase',
        'event_time'    => $p['time'],
        'event_id'      => $p['order_id'] !== '' ? $p['order_id'] : $p['payment_id'],
        'action_source' => setting('action_source', 'website'),
        'user_data'     => $user,
        'custom_data'   => ['currency' => $p['currency'], 'value' => $p['amount']],
    ];
    if (str_starts_with($p['source_url'], 'https://')) {
        $event['event_source_url'] = $p['source_url'];
    }
    if ($p['order_id'] !== '') {
        $event['custom_data']['order_id'] = $p['order_id'];
    }

    return $event;
}

/** Returns [ok, httpCode, responseBody]. The access token is sent in the POST body, never in the URL. */
function send_to_meta(array $event): array
{
    $fields = [
        'data'         => json_encode([$event], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        'access_token' => setting('access_token'),
    ];
    if (setting('test_event_code') !== '') {
        $fields['test_event_code'] = setting('test_event_code');
    }

    $ch = curl_init(GRAPH_API_BASE . '/' . GRAPH_API_VERSION . '/' . rawurlencode(setting('pixel_id')) . '/events');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $body  = curl_exec($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);

    if ($body === false) {
        return [false, 0, 'cURL error: ' . $error];
    }
    $json = json_decode((string) $body, true);
    $ok   = $code === 200 && (int) ($json['events_received'] ?? 0) > 0;

    return [$ok, $code, (string) $body];
}

/** Reserve an event_id before sending. False means it was already sent or is being sent. */
function claim_event(string $eventId): bool
{
    // A "sending" claim older than 2 minutes belongs to a crashed request.
    db()->prepare("DELETE FROM sent_events WHERE event_id = ? AND state = 'sending' AND updated_at < ?")
        ->execute([$eventId, time() - 120]);
    $stmt = db()->prepare("INSERT OR IGNORE INTO sent_events (event_id, state, updated_at) VALUES (?, 'sending', ?)");
    $stmt->execute([$eventId, time()]);

    return $stmt->rowCount() === 1;
}

function finish_log(int $logId, string $status, string $message, ?string $request = null, ?string $response = null, ?int $code = null): array
{
    db()->prepare('UPDATE webhook_logs SET status = ?, message = ?, capi_request = ?, capi_response = ?, http_code = ? WHERE id = ?')
        ->execute([$status, $message, $request, $response, $code, $logId]);

    return [
        'status'         => $status,
        'message'        => $message,
        'meta_http_code' => $code,
        'sent_to_meta'   => $request === null ? null : json_decode($request, true),
        'meta_response'  => $response === null ? null : (json_decode($response, true) ?? $response),
    ];
}

/** Send the Purchase event for a stored webhook log (used by webhook.php and the Retry button). */
function process_log(int $logId): array
{
    $stmt = db()->prepare('SELECT raw_payload FROM webhook_logs WHERE id = ?');
    $stmt->execute([$logId]);
    $payload = json_decode((string) $stmt->fetchColumn(), true);
    if (!is_array($payload)) {
        return finish_log($logId, 'failed', 'Stored payload is not valid JSON.');
    }

    $p = parse_cashfree_payload($payload);
    if (!$p['paid']) {
        return finish_log($logId, 'ignored', 'Not a successful payment (type: ' . ($p['type'] ?: 'missing') . ').');
    }
    if (($p['order_id'] === '' && $p['payment_id'] === '') || $p['amount'] === null) {
        return finish_log($logId, 'failed', 'Order ID or amount is missing in the payload.');
    }
    if (setting('pixel_id') === '' || setting('access_token') === '') {
        return finish_log($logId, 'failed', 'Save Meta Pixel ID and Access Token, then press Retry.');
    }

    $event = build_capi_event($p);
    if (!array_intersect_key($event['user_data'], ['em' => 1, 'ph' => 1])) {
        return finish_log($logId, 'failed', 'No valid customer email or phone to match on.');
    }
    if (!claim_event($event['event_id'])) {
        return finish_log($logId, 'duplicate', 'This order was already sent to Meta, so it was skipped.');
    }

    [$ok, $code, $response] = send_to_meta($event);

    if ($ok) {
        db()->prepare("UPDATE sent_events SET state = 'sent', updated_at = ? WHERE event_id = ?")->execute([time(), $event['event_id']]);
    } else {
        db()->prepare('DELETE FROM sent_events WHERE event_id = ?')->execute([$event['event_id']]);
    }

    return finish_log(
        $logId,
        $ok ? 'success' : 'failed',
        $ok ? 'Meta received the Purchase event.' : 'Meta did not accept the event. Open the response for details.',
        json_encode($event, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        $response,
        $code
    );
}

function mask_email(string $email): string
{
    if (!str_contains($email, '@')) {
        return $email === '' ? '' : '***';
    }
    [$user, $domain] = explode('@', $email, 2);

    return mb_substr($user, 0, 2) . '***@' . $domain;
}

function mask_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';

    return $digits === '' ? '' : '******' . substr($digits, -4);
}

function insert_log(string $source, string $status, string $message, string $raw, array $payload = []): int
{
    $p = parse_cashfree_payload($payload);
    db()->prepare('INSERT INTO webhook_logs
        (received_at, source, event_type, order_id, payment_id, amount, currency, email_masked, phone_masked, status, message, raw_payload)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([
            time(), $source, $p['type'], $p['order_id'], $p['payment_id'], $p['amount'], $p['currency'],
            mask_email($p['email']), mask_phone($p['phone']), $status, $message, $raw,
        ]);
    $id = (int) db()->lastInsertId();
    db()->prepare('DELETE FROM webhook_logs WHERE id <= ?')->execute([$id - MAX_LOG_ROWS]);

    return $id;
}
