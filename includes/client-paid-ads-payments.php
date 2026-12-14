<?php
require_once __DIR__ . '/paid-ads.php';

/** Group confirmed client payments by the budget they were recorded against. Amounts are in paise. */
function client_paid_ads_payment_history(int $clientId): array
{
    $account = one('SELECT total_amount FROM client_ad_accounts WHERE client_id=?', [$clientId]);
    $packageBudget = money_cents((string) ($account['total_amount'] ?? '0.00'));
    $newBudget = static fn(string $label, ?int $amount) => ['label' => $label, 'budget' => $amount, 'paid' => 0, 'pending' => 0, 'history' => [], 'upcoming' => []];
    $budgets = ['package' => $newBudget('Paid ads package', $packageBudget ?: null)];
    $history = $upcoming = $adBudgets = $adPayments = [];

    foreach (rows('SELECT id,plan_month,budget,schedule_version,created_at FROM client_ad_month_plans WHERE client_id=? ORDER BY plan_month DESC', [$clientId]) as $plan) {
        $amount = money_cents((string) $plan['budget']);
        $budgets['plan-' . $plan['id']] = $newBudget(date('F Y', strtotime($plan['plan_month'])) . ' monthly budget', $amount ?: null) + ['plan' => $plan];
    }

    // A legacy monthly budget covers its month's per-ad entries. Dated schedules have their own installments.
    $ads = rows("SELECT a.id,a.ad_date,a.amount,a.pay_by_date,p.id AS month_plan_id FROM client_paid_ads a
        LEFT JOIN client_ad_month_plans p ON p.client_id=a.client_id AND p.plan_month=DATE_FORMAT(a.ad_date,'%Y-%m-01')
            AND p.schedule_version=0 AND p.budget>0
        WHERE a.client_id=? AND a.deleted_at IS NULL AND a.schedule_id IS NULL ORDER BY a.ad_date DESC,a.id DESC", [$clientId]);
    foreach ($ads as $ad) {
        $amount = money_cents((string) $ad['amount']);
        $adId = (int) $ad['id'];
        if ($ad['month_plan_id']) {
            $key = 'plan-' . $ad['month_plan_id'];
        } else {
            $key = 'ads-' . substr($ad['ad_date'], 0, 7);
            $budgets[$key] ??= $newBudget(date('F Y', strtotime($ad['ad_date'])) . ' individual ads', 0);
            $budgets[$key]['budget'] += $amount;
        }
        $adBudgets[$adId] = $key;
        $adPayments[$adId] = 0;
    }

    foreach (rows("SELECT f.id,f.fund_date,f.amount,f.payment_mode,d.plan_id FROM client_ad_funds f
        LEFT JOIN client_ad_dues d ON d.received_fund_id=f.id AND d.client_id=f.client_id
        WHERE f.client_id=? AND f.given_by='client' AND f.deleted_at IS NULL", [$clientId]) as $payment) {
        $key = $payment['plan_id'] ? 'plan-' . $payment['plan_id'] : 'package';
        $amount = money_cents((string) $payment['amount']);
        $budgets[$key]['paid'] += $amount;
        $history[] = ['date' => $payment['fund_date'], 'amount' => $amount, 'method' => $payment['payment_mode'], 'budget' => $budgets[$key]['label'], 'budget_key' => $key];
    }

    foreach (rows('SELECT p.ad_id,p.pay_date,p.amount,p.payment_mode FROM client_ad_payments p
        JOIN client_paid_ads a ON a.id=p.ad_id AND a.client_id=p.client_id
        WHERE p.client_id=? AND a.deleted_at IS NULL AND a.schedule_id IS NULL', [$clientId]) as $payment) {
        $adId = (int) $payment['ad_id'];
        $key = $adBudgets[$adId];
        $amount = money_cents((string) $payment['amount']);
        $adPayments[$adId] += $amount;
        $budgets[$key]['paid'] += $amount;
        $history[] = ['date' => $payment['pay_date'], 'amount' => $amount, 'method' => $payment['payment_mode'], 'budget' => $budgets[$key]['label'], 'budget_key' => $key];
    }

    foreach ($ads as $ad) {
        $adId = (int) $ad['id'];
        $key = $adBudgets[$adId];
        $pending = max(0, money_cents((string) $ad['amount']) - $adPayments[$adId]);
        if (!$ad['month_plan_id']) $budgets[$key]['pending'] += $pending;
        if ($ad['pay_by_date'] && $pending > 0) $upcoming[] = ['date' => $ad['pay_by_date'], 'amount' => $pending, 'budget' => $budgets[$key]['label'], 'budget_key' => $key];
    }

    foreach (rows("SELECT plan_id,due_date,amount FROM client_ad_dues WHERE client_id=? AND status='upcoming' AND deleted_at IS NULL ORDER BY due_date,id", [$clientId]) as $due) {
        $key = $due['plan_id'] ? 'plan-' . $due['plan_id'] : 'package';
        $amount = money_cents((string) $due['amount']);
        if ($budgets[$key]['budget'] === null) $budgets[$key]['pending'] += $amount;
        $upcoming[] = ['date' => $due['due_date'], 'amount' => $amount, 'budget' => $budgets[$key]['label'], 'budget_key' => $key];
    }

    foreach ($budgets as $key => &$budget) {
        if (!str_starts_with($key, 'ads-') && $budget['budget'] !== null) $budget['pending'] = max(0, $budget['budget'] - $budget['paid']);
        if ($budget['budget'] === null && $budget['pending'] === 0) $budget['pending'] = null;
    }
    unset($budget);
    usort($history, static fn(array $a, array $b) => $b['date'] <=> $a['date']);
    usort($upcoming, static fn(array $a, array $b) => $a['date'] <=> $b['date']);
    foreach ($history as $payment) $budgets[$payment['budget_key']]['history'][] = $payment;
    foreach ($upcoming as $due) $budgets[$due['budget_key']]['upcoming'][] = $due;
    $budgets = array_filter($budgets, static fn(array $budget) => $budget['budget'] !== null || $budget['history'] || $budget['upcoming']);

    $knownBalances = array_filter(array_column($budgets, 'pending'), static fn(?int $amount): bool => $amount !== null);
    $pending = $knownBalances || !$budgets ? array_sum($knownBalances) : null;

    return [
        'budgets' => $budgets, 'paid' => array_sum(array_column($history, 'amount')), 'pending' => $pending,
        'pending_partial' => count($knownBalances) < count($budgets), 'history' => $history, 'upcoming' => $upcoming,
    ];
}

/** Read ad results from the reports sent to this client, using each ad's published budget assignment. */
function client_paid_ads_budget_results(int $clientId, array $budgets): array
{
    $monthlyPlans = [];
    foreach ($budgets as $key => $budget) {
        if (isset($budget['plan'])) $monthlyPlans[$budget['plan']['plan_month']] = $budget['plan'] + ['key' => $key];
    }

    $byBudget = $all = $seen = [];
    $reports = rows("SELECT report_month,sent_at,paid_ads_snapshot FROM client_report_feedback
        WHERE client_id=? AND report_kind='paid_ads' AND paid_ads_snapshot IS NOT NULL ORDER BY sent_at DESC,report_month DESC", [$clientId]);
    foreach ($reports as $report) {
        $snapshot = json_decode($report['paid_ads_snapshot'], true);
        $plan = $monthlyPlans[$report['report_month']] ?? null;
        if ($plan && $plan['created_at'] > $report['sent_at']) $plan = null;
        foreach ($snapshot['ads'] ?? [] as $ad) {
            $id = (int) $ad['id'];
            // An ad can be rescheduled to another month. Use its latest published entry once.
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            $key = $ad['budget_key'] ?? null;
            if (!array_key_exists('budget_key', $ad)) {
                // Reports saved before budget assignments were captured still have the plan month and schedule ID.
                if (!empty($ad['schedule_id'])) $key = $plan['key'] ?? null;
                elseif ($plan && (int) $plan['schedule_version'] === 0 && (float) $plan['budget'] > 0) $key = $plan['key'];
                else $key = 'ads-' . substr($report['report_month'], 0, 7);
            }
            if ($key === null || !isset($budgets[$key])) continue;
            $result = $ad + ['reported_on' => substr($report['sent_at'], 0, 10)];
            $byBudget[$key][] = $result;
            $all[] = $result;
        }
    }

    foreach ($byBudget as &$ads) {
        usort($ads, static fn(array $a, array $b): int => [$a['ad_date'], $a['id']] <=> [$b['ad_date'], $b['id']]);
    }
    unset($ads);
    return ['ads' => $byBudget, 'total' => $all ? paid_ads_totals($all) : null];
}
