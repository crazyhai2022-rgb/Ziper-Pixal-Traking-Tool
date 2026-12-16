<?php
/** CSV download of one project's payments. Opens directly in Excel / Google Sheets. */
declare(strict_types=1);

define('APP', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/capi.php';

start_app_session();

$me = current_user();
if ($me === null) {
    header('Location: login.php');
    exit;
}

$project = project((int) ($_GET['p'] ?? 0));
if ($project === null || (int) $project['user_id'] !== (int) $me['id']) {
    http_response_code(404);
    exit('Project not found.');
}
backfill_payments();

$today = date('Y-m-d');
$from  = clean_date($_GET['from'] ?? null, $today);
$to    = clean_date($_GET['to'] ?? null, $today);
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$daily = ($_GET['type'] ?? '') === 'daily';
$rows  = payment_rows((int) $project['id'], $from, $to);

$slug = trim(preg_replace('/[^a-z0-9]+/i', '-', (string) $project['name']) ?? '', '-') ?: 'project-' . $project['id'];
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $slug . ($daily ? '-daywise' : '-payments') . "_{$from}_to_{$to}.csv\"");

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // so Excel reads Hindi names and ₹ correctly

// Customer text could start with = + - @ and be run as a formula by Excel; a leading quote stops that.
$row = static function (array $cells) use ($out): void {
    $safe = array_map(static fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, $cells);
    fputcsv($out, $safe, ',', '"', '');
};

if ($daily) {
    $row(['Date', 'Payments', 'Amount', 'Currency']);
    foreach (daily_totals($rows) as $d) {
        $row([$d['date'], $d['count'], number_format($d['total'], 2, '.', ''), $d['currency']]);
    }
} else {
    $row(['Date', 'Time', 'Order ID', 'Payment ID', 'Customer Name', 'Email', 'Phone', 'Amount', 'Currency', 'Sent to Meta', 'Gateway']);
    foreach ($rows as $r) {
        $row([
            date('Y-m-d', (int) $r['paid_at']), date('H:i:s', (int) $r['paid_at']), $r['order_id'], $r['payment_id'],
            $r['name'], $r['email'], $r['phone'], number_format((float) $r['amount'], 2, '.', ''), $r['currency'],
            $r['meta_sent'] ? 'Yes' : 'No', ucfirst((string) $r['gateway']),
        ]);
    }
}

$totals = [];
foreach ($rows as $r) {
    $totals[$r['currency']] = ($totals[$r['currency']] ?? 0) + (float) $r['amount'];
}
$row([]);
$row(['Total payments', count($rows)]);
foreach ($totals as $currency => $total) {
    $row(['Total amount', number_format($total, 2, '.', ''), $currency]);
}
