<?php
// Profit & loss for one month: money that came in (client payments, printing received) against
// money that went out (employee salaries, vendor payments, office expenses, printing paid).
// All amounts are in paise.
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/client-services.php';

function finance_month_bounds(string $month): array
{
    $first = new DateTimeImmutable($month . '-01');
    return [$first->format('Y-m-d'), $first->modify('last day of this month')->format('Y-m-d')];
}

/** Printing money received / paid in a month, per client: [received rows, paid rows]. */
function finance_printing_rows(string $from, string $to): array
{
    $lists = ['received' => [], 'paid' => []];
    foreach (rows("SELECT id,client_name,printing_details FROM clients WHERE deleted_at IS NULL AND printing_details IS NOT NULL AND printing_details<>''") as $client) {
        $printing = client_printing($client);
        foreach (array_keys($lists) as $list) {
            $sum = 0;
            foreach ($printing[$list] as $entry) {
                $date = (string) ($entry['date'] ?? '');
                if ($date >= $from && $date <= $to) $sum += money_cents((string) ($entry['amount'] ?? '0'));
            }
            if ($sum) $lists[$list][] = ['name' => $client['client_name'], 'sub' => 'Printing', 'amount' => $sum];
        }
    }
    return [$lists['received'], $lists['paid']];
}

/** Every employee's salary for the month (net pay, as on the Salary page). */
function finance_salary_rows(string $month): array
{
    [$from, $to] = finance_month_bounds($month);
    $list = [];
    $employees = rows("SELECT u.id,u.full_name,ep.joining_date,ep.relieving_date,ep.department_id,ep.employee_code,ep.monthly_hours,d.name AS department_name
        FROM users u JOIN employee_profiles ep ON ep.user_id=u.id JOIN departments d ON d.id=ep.department_id
        WHERE u.role='employee' AND u.deleted_at IS NULL AND ep.joining_date<=? AND (ep.relieving_date IS NULL OR ep.relieving_date>=?) ORDER BY u.full_name", [$to, $from]);
    foreach ($employees as $employee) {
        try {
            $net = (int) salary_month($employee, $month)['net'];
        } catch (Throwable $e) {
            error_log($e->getMessage());
            $net = 0;
        }
        if ($net > 0) $list[] = ['name' => $employee['full_name'], 'sub' => $employee['department_name'], 'amount' => $net];
    }
    return $list;
}

/** Full profit & loss for a month. With $detail false only the totals are worked out (for the trend). */
function finance_month(string $month, bool $detail = true): array
{
    [$from, $to] = finance_month_bounds($month);
    $cents = static fn($value): int => money_cents((string) ($value ?? '0'));
    $clientRows = array_map(static fn($r) => ['name' => $r['client_name'], 'sub' => $r['payments'] . ' payment' . ((int) $r['payments'] === 1 ? '' : 's'), 'amount' => $cents($r['total'])],
        rows('SELECT c.client_name,COUNT(*) AS payments,SUM(p.amount) AS total FROM client_payments p JOIN clients c ON c.id=p.client_id
            WHERE p.deleted_at IS NULL AND p.payment_date BETWEEN ? AND ? GROUP BY c.id,c.client_name ORDER BY total DESC', [$from, $to]));
    [$printIn, $printOut] = finance_printing_rows($from, $to);
    $vendorRows = array_map(static fn($r) => ['name' => $r['vendor_name'], 'sub' => $r['service_type'], 'amount' => $cents($r['total'])],
        rows('SELECT v.vendor_name,v.service_type,SUM(vp.amount) AS total FROM vendor_payments vp JOIN vendors v ON v.id=vp.vendor_id
            WHERE vp.payment_date BETWEEN ? AND ? GROUP BY v.id,v.vendor_name,v.service_type ORDER BY total DESC', [$from, $to]));
    // Office expenses marked paid on My desk (salary entries are left out: salaries are counted from the Salary page).
    $officeRows = array_map(static fn($r) => ['name' => $r['title'], 'sub' => ucfirst($r['category']), 'amount' => $cents($r['amount'])],
        rows("SELECT title,category,amount FROM office_payments WHERE paid_at IS NOT NULL AND category<>'salary' AND DATE(paid_at) BETWEEN ? AND ? ORDER BY paid_at", [$from, $to]));
    $salaryRows = finance_salary_rows($month);
    $sum = static fn(array $list): int => array_sum(array_column($list, 'amount'));
    $income = ['clients' => $sum($clientRows), 'printing' => $sum($printIn)];
    $expense = ['salaries' => $sum($salaryRows), 'vendors' => $sum($vendorRows), 'office' => $sum($officeRows), 'printing' => $sum($printOut)];
    $result = ['month' => $month, 'income' => array_sum($income), 'expense' => array_sum($expense), 'income_parts' => $income, 'expense_parts' => $expense];
    $result['profit'] = $result['income'] - $result['expense'];
    if ($detail) $result['rows'] = ['clients' => $clientRows, 'printing_in' => $printIn, 'salaries' => $salaryRows, 'vendors' => $vendorRows, 'office' => $officeRows, 'printing_out' => $printOut];
    return $result;
}

function finance_rupees(int $paise): string
{
    return rupees_label($paise / 100);
}

/** Plain sentence comparing this month with last month. */
function finance_compare_sentence(array $now, array $before): string
{
    $label = static fn(array $m): string => date('F', strtotime($m['month'] . '-01'));
    $state = static fn(int $p): string => $p >= 0 ? 'profit of ' . finance_rupees($p) : 'loss of ' . finance_rupees(-$p);
    $diff = $now['profit'] - $before['profit'];
    $line = $label($now) . ': ' . $state($now['profit']) . '. ' . $label($before) . ': ' . $state($before['profit']) . '. ';
    if ($diff === 0) return $line . 'Same as last month.';
    if ($now['profit'] >= 0 && $before['profit'] >= 0) {
        return $line . ($diff > 0 ? 'Profit is ' . finance_rupees($diff) . ' more than last month.' : 'Profit is ' . finance_rupees(-$diff) . ' less than last month.');
    }
    if ($now['profit'] < 0 && $before['profit'] >= 0) return $line . 'Last month was a profit, this month is a loss — ' . finance_rupees(-$diff) . ' lower.';
    if ($now['profit'] >= 0 && $before['profit'] < 0) return $line . 'Last month was a loss, this month is a profit — ' . finance_rupees($diff) . ' better.';
    return $line . ($diff > 0 ? 'Loss is ' . finance_rupees($diff) . ' smaller than last month.' : 'Loss is ' . finance_rupees(-$diff) . ' bigger than last month.');
}
