<?php
require_once __DIR__ . '/paid-ads.php';

/** Capture the client-visible contents of one report. An older send is backfilled once during installation. */
function paid_ads_report_snapshot(PDO $pdo, int $clientId, DateTimeImmutable $month, ?string $sentAt = null): string
{
    return json_encode(paid_ads_report_data($pdo, $clientId, $month, $sentAt), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Build the monthly report. A staff preview includes the payments that will be included at send time. */
function paid_ads_report_data(PDO $pdo, int $clientId, DateTimeImmutable $month, ?string $sentAt = null, bool $preview = false): array
{
    $read = static function (string $sql, array $params) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $range = 'a.client_id=? AND a.deleted_at IS NULL AND a.ad_date>=? AND a.ad_date<?';
    $params = [$clientId, $month->format('Y-m-d'), $month->modify('+1 month')->format('Y-m-d')];
    if ($sentAt !== null) {
        $range .= ' AND a.created_at<=?';
        $params[] = $sentAt;
    }

    $ads = $read('SELECT a.id,a.ad_date,a.end_date,a.platform,a.creative_type,a.title,a.amount,a.paid_by,a.schedule_id,a.pay_by_date,
        a.reach,a.clicks,a.leads,a.views,a.notes,a.shared_creative_link,a.creative_path,a.creative_name,a.creative_mime,s.plan_id AS schedule_plan_id
        FROM client_paid_ads a LEFT JOIN client_ad_schedule s ON s.id=a.schedule_id WHERE ' . $range . ' ORDER BY a.ad_date,a.id', $params);
    $details = $payments = [];
    if ($ads) {
        $detailCutoff = $sentAt === null ? '' : ' AND d.created_at<=?';
        foreach ($read("SELECT d.id,d.owner_id,d.end_date,d.platform,d.creative_type,d.title,d.reach,d.clicks,d.leads,d.views,d.creative_link,d.notes,
            d.creative_path,d.creative_name,d.creative_mime FROM client_ad_details d JOIN client_paid_ads a ON a.id=d.owner_id AND a.client_id=d.client_id
            WHERE d.owner_type='ad' AND $range$detailCutoff ORDER BY d.id", $sentAt === null ? $params : [...$params, $sentAt]) as $detail) {
            $details[(int) $detail['owner_id']][] = $detail;
        }
        $paymentFilter = $preview ? '' : ' AND p.shared_at IS NOT NULL';
        if ($sentAt !== null) $paymentFilter .= ' AND p.shared_at<=?';
        foreach ($read("SELECT p.ad_id,p.pay_date,p.amount,p.payment_mode,p.note FROM client_ad_payments p JOIN client_paid_ads a ON a.id=p.ad_id AND a.client_id=p.client_id
            WHERE $range$paymentFilter ORDER BY p.pay_date,p.id", $sentAt === null ? $params : [...$params, $sentAt]) as $payment) {
            $payments[(int) $payment['ad_id']][] = $payment;
        }
    }
    $ads = paid_ads_apply_shared(paid_ads_attach_details($ads, $details), $payments);
    $totals = paid_ads_totals($ads, substr($sentAt ?? date('Y-m-d'), 0, 10));

    $cutoff = $sentAt === null ? '' : ' AND created_at<=?';
    $planParams = [$clientId, $month->format('Y-m-d')];
    if ($sentAt !== null) $planParams[] = $sentAt;
    $plan = $read('SELECT id,budget,schedule_version FROM client_ad_month_plans WHERE client_id=? AND plan_month=?' . $cutoff, $planParams)[0] ?? null;
    $installments = [];
    if ($plan) {
        $receiptCutoff = $sentAt === null ? '' : ' AND f.created_at<=?';
        $installments = $read("SELECT f.fund_date,f.amount,f.payment_mode FROM client_ad_dues d JOIN client_ad_funds f ON f.id=d.received_fund_id AND f.client_id=d.client_id
            WHERE d.client_id=? AND d.plan_id=? AND d.status='received' AND d.deleted_at IS NULL AND f.deleted_at IS NULL$receiptCutoff ORDER BY f.fund_date,f.id",
            $sentAt === null ? [$clientId, $plan['id']] : [$clientId, $plan['id'], $sentAt]);
    }
    $monthlyBudget = $plan ? money_cents((string) $plan['budget']) : 0;
    $legacyPlanId = $monthlyBudget > 0 && (int) $plan['schedule_version'] === 0 ? (int) $plan['id'] : 0;
    foreach ($ads as &$ad) {
        $planId = $ad['schedule_id'] ? (int) $ad['schedule_plan_id'] : $legacyPlanId;
        $ad['budget_key'] = $planId ? 'plan-' . $planId : ($ad['schedule_id'] ? null : 'ads-' . substr($ad['ad_date'], 0, 7));
        unset($ad['schedule_plan_id']);
    }
    unset($ad);
    $budget = $monthlyBudget ?: $totals['spent'];
    $paid = $totals['client_paid'] + array_sum(array_map(static fn(array $payment): int => money_cents($payment['amount']), $installments));

    return [
        'budget' => $budget, 'paid' => $paid, 'pending' => max(0, $budget - $paid),
        'leads' => $totals['leads'], 'clicks' => $totals['clicks'], 'views' => $totals['views'],
        'ads' => $ads, 'payments' => $payments, 'installments' => $installments,
    ];
}
