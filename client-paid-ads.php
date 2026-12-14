<?php
// Client Paid Ads contains the monthly reports published for this account.
require_once __DIR__ . '/includes/client-portal.php';
require_once __DIR__ . '/includes/paid-ads.php';
$client = own_client(true);
$clientId = (int) $client['id'];
$report = null;
$snapshot = null;
$error = null;
$requestedMonth = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['month'] ?? '') : ($_GET['month'] ?? null);

if ($requestedMonth !== null) {
    if (!is_string($requestedMonth) || !preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $requestedMonth)) fail(404, 'Paid ads report unavailable.');
    $month = paid_ads_month($requestedMonth);
    $report = report_feedback_row($clientId, $month, 'paid_ads');
    if (!$report || empty($report['paid_ads_snapshot'])) fail(404, 'Paid ads report unavailable.');
    $snapshot = json_decode($report['paid_ads_snapshot'], true, 512, JSON_THROW_ON_ERROR);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        if (($_POST['action'] ?? '') !== 'report_feedback') throw new InvalidArgumentException('Unknown action.');
        report_feedback_answer($client, $month, 'paid_ads');
        flash('Thank you! Your feedback was sent to the Managing Director.');
        redirect('client-paid-ads.php?month=' . $requestedMonth . '#feedback');
    } catch (Throwable $e) { $error = mutation_error($e); }
}

$reports = $report ? [] : rows("SELECT report_month,sent_at FROM client_report_feedback WHERE client_id=? AND report_kind='paid_ads' AND paid_ads_snapshot IS NOT NULL ORDER BY report_month DESC", [$clientId]);
$title = $report ? $month->format('F Y') . ' Paid Ads Report' : 'Paid Ads Reports';
page_start($title, 'client-paid-ads.php', false);
error_message($error);
?>
<div class="pa-page pa-client">
    <header class="wr-head">
        <div>
            <?php if ($report): ?><a class="pa-report-back" href="client-paid-ads.php">‹ All Paid Ads Reports</a><?php endif; ?>
            <h1 class="wr-title"><?= h($title) ?></h1>
            <?php if ($report): ?><p class="wr-sub">Sent <?= h(date('j F Y', strtotime($report['sent_at']))) ?></p><?php endif; ?>
        </div>
    </header>

    <?php if (!$report): ?>
        <?php if (!$reports): ?><section class="panel"><p class="muted">Your monthly reports will appear here when the Managing Director sends them.</p></section>
        <?php else: ?>
            <ul class="pa-published-reports">
                <?php foreach ($reports as $sent): ?>
                    <li><a class="pa-strip" href="client-paid-ads.php?month=<?= h(substr($sent['report_month'], 0, 7)) ?>">
                        <span class="pa-strip-icon"><?= icon('document') ?></span>
                        <span><strong><?= h(date('F Y', strtotime($sent['report_month']))) ?> Paid Ads Report</strong><small>Sent <?= h(date('j F Y', strtotime($sent['sent_at']))) ?></small></span>
                        <em>Open report →</em>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php else:
        $metrics = [
            ['Total budget', rupees_label($snapshot['budget'] / 100), 'is-main'],
            ['Paid amount', rupees_label($snapshot['paid'] / 100), 'is-clear'],
            ['Pending amount', rupees_label($snapshot['pending'] / 100), $snapshot['pending'] ? 'is-pending' : 'is-clear'],
            ['Leads', number_format($snapshot['leads']), 'is-leads'],
            ['Clicks', number_format($snapshot['clicks']), ''],
            ['Views', $snapshot['views'] === null ? '—' : number_format($snapshot['views']), ''],
        ];
    ?>
        <dl class="pa-report-metrics">
            <?php foreach ($metrics as [$label, $value, $class]): ?>
                <div class="pa-card <?= $class ?>"><dt><?= h($label) ?></dt><dd><strong><?= h($value) ?></strong></dd></div>
            <?php endforeach; ?>
        </dl>

        <?php if ($snapshot['installments']): ?>
            <section class="panel" id="payments">
                <h2>Payments received</h2>
                <ul class="pa-paylist">
                    <?php foreach ($snapshot['installments'] as $payment): ?>
                        <li><span><?= h(date('j M Y', strtotime($payment['fund_date']))) ?></span><b><?= h(rupees_label($payment['amount'])) ?></b><?php if ($payment['payment_mode']): ?> <span><?= h(AD_FUND_MODES[$payment['payment_mode']] ?? '') ?></span><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($snapshot['ads']): ?>
            <section class="panel" id="ads">
                <h2>Ads by date</h2>
                <div class="pa-list">
                    <?php foreach ($snapshot['ads'] as $ad) paid_ads_client_card($ad, $snapshot['payments'][(int) $ad['id']] ?? [], $requestedMonth, substr($report['sent_at'], 0, 10)); ?>
                </div>
            </section>
        <?php endif; ?>
        <?php report_feedback_client_box($client, $month, 'paid_ads', $report); ?>
    <?php endif; ?>
</div>
<?php page_end(); ?>
