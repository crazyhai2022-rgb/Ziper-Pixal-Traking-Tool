<?php
/**
 * Money received per project. Kept in its own table, so clearing or pruning webhook logs
 * never changes the report. One row per order.
 */
declare(strict_types=1);

defined('APP') || exit;

require_once __DIR__ . '/db.php';

/** Save a successful payment once. Dashboard tests and Cashfree sample webhooks are not money. */
function record_payment(int $projectId, array $p, bool $sentToMeta = false): void
{
    $key = $p['order_id'] !== '' ? $p['order_id'] : $p['payment_id'];
    if ($key === '' || $p['amount'] === null || str_starts_with($key, 'TEST_')
        || str_contains($p['source_url'], 'payments-test.cashfree.com')) {
        return;
    }
    db()->prepare('INSERT OR IGNORE INTO payments
        (project_id, order_key, order_id, payment_id, amount, currency, paid_at, name, email, phone, gateway)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$projectId, $key, $p['order_id'], $p['payment_id'], $p['amount'], $p['currency'], $p['time'], $p['name'], $p['email'], $p['phone'], $p['gateway'] ?? 'cashfree']);
    // A later event (for example payment_link.paid) can carry the name the first one did not have.
    if ($p['name'] !== '') {
        db()->prepare("UPDATE payments SET name = ? WHERE project_id = ? AND order_key = ? AND name = ''")->execute([$p['name'], $projectId, $key]);
    }
    if ($sentToMeta) {
        db()->prepare('UPDATE payments SET meta_sent = 1 WHERE project_id = ? AND order_key = ?')->execute([$projectId, $key]);
    }
}

/** One time only: fill the report from webhooks received before this feature existed. */
function backfill_payments(): void
{
    if (setting('payments_backfilled') === '1') {
        return;
    }
    // Rejected (bad signature) and ignored (unpaid) webhooks are not counted.
    $logs = db()->query("SELECT project_id, status, raw_payload, received_at FROM webhook_logs
        WHERE source <> 'simulator' AND status IN ('success', 'failed', 'duplicate', 'received') ORDER BY id");
    foreach ($logs->fetchAll() as $log) {
        $payload = json_decode((string) $log['raw_payload'], true);
        if (!is_array($payload)) {
            continue;
        }
        $p = parse_payload($payload);
        if ($p['paid']) {
            $p['time'] = min($p['time'], (int) $log['received_at']);
            record_payment((int) $log['project_id'], $p, in_array($log['status'], ['success', 'duplicate'], true));
        }
    }
    set_setting('payments_backfilled', '1');
}

/** A valid Y-m-d date from user input, or the fallback. */
function clean_date(mixed $value, string $fallback): string
{
    if (is_string($value)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date && $date->format('Y-m-d') === $value) {
            return $value;
        }
    }

    return $fallback;
}

/** Per-day figures for the sales graph: ['Y-m-d' => [amount, payments, sent to Meta]]. */
function chart_days(int $projectId, string $currency): array
{
    $stmt = db()->prepare('SELECT paid_at, amount, meta_sent FROM payments WHERE project_id = ? AND currency = ? AND paid_at >= ?');
    $stmt->execute([$projectId, $currency, time() - 800 * 86400]);
    $days = [];
    foreach ($stmt as $row) {
        $day = date('Y-m-d', (int) $row['paid_at']);
        $days[$day] ??= [0.0, 0, 0];
        $days[$day][0] = round($days[$day][0] + (float) $row['amount'], 2);
        $days[$day][1]++;
        $days[$day][2] += (int) $row['meta_sent'];
    }

    return $days;
}

/** Per-hour figures for today and yesterday: ['Y-m-d' => [hour => [amount, payments, sent to Meta]]]. */
function chart_hours(int $projectId, string $currency): array
{
    $days = [];
    foreach ([date('Y-m-d', strtotime('-1 day')), date('Y-m-d')] as $day) {
        $days[$day] = array_fill(0, 24, [0.0, 0, 0]);
    }
    $stmt = db()->prepare('SELECT paid_at, amount, meta_sent FROM payments WHERE project_id = ? AND currency = ? AND paid_at >= ?');
    $stmt->execute([$projectId, $currency, strtotime('yesterday')]);
    foreach ($stmt as $row) {
        $day = date('Y-m-d', (int) $row['paid_at']);
        if (isset($days[$day])) {
            $hour = (int) date('G', (int) $row['paid_at']);
            $days[$day][$hour][0] = round($days[$day][$hour][0] + (float) $row['amount'], 2);
            $days[$day][$hour][1]++;
            $days[$day][$hour][2] += (int) $row['meta_sent'];
        }
    }

    return $days;
}

/** Ready-made periods as [label => [from, to]]. Weeks start on Sunday, like the sales graph. */
function period_presets(): array
{
    $today = new DateTimeImmutable('today');
    $day   = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d');
    $week  = $today->modify('-' . (int) $today->format('w') . ' days');
    $month = $today->modify('first day of this month');

    return [
        'Today'      => [$day($today), $day($today)],
        'Yesterday'  => [$day($today->modify('-1 day')), $day($today->modify('-1 day'))],
        'This week'  => [$day($week), $day($today)],
        'This month' => [$day($month), $day($today)],
        'Last month' => [$day($month->modify('-1 month')), $day($month->modify('-1 day'))],
        'All time'   => ['2000-01-01', $day($today)],
    ];
}

/** @return array{0:int,1:int} first and last second of the date range */
function range_timestamps(string $from, string $to): array
{
    return [(int) strtotime($from . ' 00:00:00'), (int) strtotime($to . ' 23:59:59')];
}

/** Count and total amount per currency. */
function payment_totals(int $projectId, string $from, string $to): array
{
    $stmt = db()->prepare('SELECT currency, COUNT(*) AS n, SUM(amount) AS total FROM payments
        WHERE project_id = ? AND paid_at BETWEEN ? AND ? GROUP BY currency ORDER BY total DESC');
    $stmt->execute([$projectId, ...range_timestamps($from, $to)]);
    $rows = $stmt->fetchAll();

    return [
        'count'   => (int) array_sum(array_column($rows, 'n')),
        'amounts' => array_column($rows, 'total', 'currency'),
    ];
}

/** @return array<int, array<string, mixed>> payments in the range, newest first */
function payment_rows(int $projectId, string $from, string $to): array
{
    $stmt = db()->prepare('SELECT * FROM payments WHERE project_id = ? AND paid_at BETWEEN ? AND ? ORDER BY paid_at DESC, id DESC');
    $stmt->execute([$projectId, ...range_timestamps($from, $to)]);

    return $stmt->fetchAll();
}

/** @return array<int, array<string, mixed>> the latest payments of a project, newest first */
function recent_payments(int $projectId, int $limit = 10): array
{
    $stmt = db()->prepare('SELECT * FROM payments WHERE project_id = ? ORDER BY paid_at DESC, id DESC LIMIT ' . $limit);
    $stmt->execute([$projectId]);

    return $stmt->fetchAll();
}

/** One page of the payment history, newest first. @return array{0: array, 1: int} rows and total matches */
function payment_history(int $projectId, string $from, string $to, string $search, int $page, int $perPage = 25): array
{
    $where  = 'project_id = ? AND paid_at BETWEEN ? AND ?';
    $params = [$projectId, ...range_timestamps($from, $to)];
    if ($search !== '') {
        $like   = '%' . addcslashes($search, '%_\\') . '%';
        $where .= " AND (name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\'
            OR order_id LIKE ? ESCAPE '\\' OR payment_id LIKE ? ESCAPE '\\')";
        array_push($params, $like, $like, $like, $like, $like);
    }
    $count = db()->prepare("SELECT COUNT(*) FROM payments WHERE $where");
    $count->execute($params);
    $stmt = db()->prepare("SELECT * FROM payments WHERE $where ORDER BY paid_at DESC, id DESC LIMIT $perPage OFFSET " . (max(1, $page) - 1) * $perPage);
    $stmt->execute($params);

    return [$stmt->fetchAll(), (int) $count->fetchColumn()];
}

/** One row per day and currency (only days that had payments), newest first. */
function daily_totals(array $rows): array
{
    $days = [];
    foreach ($rows as $row) {
        $key = date('Y-m-d', (int) $row['paid_at']) . '|' . $row['currency'];
        $days[$key] ??= ['date' => date('Y-m-d', (int) $row['paid_at']), 'currency' => $row['currency'], 'count' => 0, 'total' => 0.0];
        $days[$key]['count']++;
        $days[$key]['total'] += (float) $row['amount'];
    }

    return array_values($days);
}

function money(float $amount, string $currency): string
{
    return ($currency === 'INR' ? '₹' : $currency . ' ') . number_format($amount, 2);
}

/** "₹1,200.00" or, with several currencies, "₹1,200.00 + USD 5.00". */
function money_list(array $amounts, string $defaultCurrency): string
{
    if (!$amounts) {
        return money(0, $defaultCurrency);
    }
    $parts = [];
    foreach ($amounts as $currency => $total) {
        $parts[] = money((float) $total, (string) $currency);
    }

    return implode(' + ', $parts);
}
