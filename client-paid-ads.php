<?php
// Client: monthly paid ads report — This month (only the chosen month), Advance (ads and plans for next months)
// and the package amount. Payments show with their dates once the Managing Director sends them.
require_once __DIR__ . '/includes/client-portal.php';
require_once __DIR__ . '/includes/paid-ads.php';
$client = own_client(true);
$clientId = (int) $client['id'];
$month = paid_ads_month(is_string($_POST['month'] ?? null) ? $_POST['month'] : null);
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        if (($_POST['action'] ?? '') !== 'report_feedback') throw new InvalidArgumentException('Unknown action.');
        report_feedback_answer($client, $month, 'paid_ads');
        flash('Thank you! Your feedback was sent to the Managing Director.');
        redirect('client-paid-ads.php?month=' . $month->format('Y-m') . '#feedback');
    } catch (Throwable $e) { $error = mutation_error($e); }
}
$nextMonthFirst = date('Y-m-01', strtotime('first day of next month'));
// Paid / balance only from payments the Managing Director has sent.
$monthAds = paid_ads_rows($clientId, $month);
$monthPays = paid_ads_payments($monthAds, true);
$ads = paid_ads_apply_shared($monthAds, $monthPays);
$totals = paid_ads_totals($ads);
$advanceRaw = paid_ads_advance_rows($clientId);
$advancePays = paid_ads_payments($advanceRaw, true);
$advanceAds = paid_ads_apply_shared($advanceRaw, $advancePays);
$plan = paid_ads_plan($clientId, $month);
$plansAhead = array_values(array_filter(paid_ads_plans_ahead($clientId), static fn($p) => $p['plan_month'] >= $nextMonthFirst));
$summary = ad_account_summary($clientId); $funds = ad_funds_rows($clientId); $dues = array_values(array_filter(ad_dues_rows($clientId), static fn($d) => $d['status'] === 'upcoming'));
$hasAmount = $summary['total'] || $funds || $dues;
$tab = is_string($_GET['tab'] ?? null) && in_array($_GET['tab'], ['month', 'advance', 'amount'], true) ? $_GET['tab'] : 'month';
if ($tab === 'amount' && !$hasAmount) $tab = 'month';
$pending = array_values(array_filter($ads, static fn($a) => paid_ad_balance($a) > 0));
$pendingTotal = array_sum(array_map('paid_ad_balance', $pending));
$prev = $month->modify('-1 month'); $next = $month->modify('+1 month');
$tabUrl = static fn(string $t) => 'client-paid-ads.php?month=' . $month->format('Y-m') . '&tab=' . $t;
page_start('Monthly paid ads report', 'client-paid-ads.php');
error_message($error);
?>
<div class="pa-page pa-client">
    <header class="wr-head">
        <div>
            <p class="wr-crumb">Dashboard / Paid ads</p>
            <h1 class="wr-title">Monthly paid ads report</h1>
            <p class="wr-sub">Every ad we ran for you — date, amount, who paid, your payments with dates, your balance, the reel or poster and its results.</p>
        </div>
        <nav class="wr-month" aria-label="Choose month">
            <a href="?month=<?= $prev->format('Y-m') ?>" aria-label="Previous month">‹</a>
            <strong><?= h($month->format('F Y')) ?></strong>
            <a href="?month=<?= $next->format('Y-m') ?>" aria-label="Next month">›</a>
        </nav>
    </header>

    <nav class="pa-tabs" aria-label="Paid ads view">
        <a class="pa-tab<?= $tab === 'month' ? ' is-active' : '' ?>" href="<?= h($tabUrl('month')) ?>"<?= $tab === 'month' ? ' aria-current="page"' : '' ?>>📆 <?= $month->format('Y-m') === date('Y-m') ? 'This month' : 'Month' ?> <small><?= h($month->format('F Y')) ?></small></a>
        <a class="pa-tab<?= $tab === 'advance' ? ' is-active' : '' ?>" href="<?= h($tabUrl('advance')) ?>"<?= $tab === 'advance' ? ' aria-current="page"' : '' ?>>⏩ Advance <small>next months</small><?php if (count($advanceAds) + count($plansAhead)): ?><span class="pa-tab-count"><?= count($advanceAds) + count($plansAhead) ?></span><?php endif; ?></a>
        <?php if ($hasAmount): ?><a class="pa-tab<?= $tab === 'amount' ? ' is-active' : '' ?>" href="<?= h($tabUrl('amount')) ?>"<?= $tab === 'amount' ? ' aria-current="page"' : '' ?>>💰 Package amount</a><?php endif; ?>
    </nav>

<?php if ($tab === 'month'): ?>
    <?php report_feedback_client_box($client, $month, 'paid_ads'); ?>

    <?php if ($pending): ?>
    <section class="pa-due" role="status">
        <div><strong>⏳ Balance to pay · <?= h(rupees_label($pendingTotal / 100)) ?></strong>
        <p>Balance for <?= count($pending) === 1 ? 'this ad' : 'these ' . count($pending) . ' ads' ?> in <?= h($month->format('F Y')) ?>. It will show <b>Payment done</b> once we receive your payment.</p></div>
        <ul><?php foreach ($pending as $p): ?><li><span><?= h(date('d M Y', strtotime($p['ad_date']))) ?> · <?= $p['paid_by'] === 'company' ? 'Paid by Bhavi Creations' : h(PAID_AD_CREATIVES[$p['creative_type']] ?? 'Ad') ?> · ad <?= h(rupees_label($p['amount'])) ?><?= (float) $p['client_paid_amount'] > 0 ? ' · you paid ' . h(rupees_label($p['client_paid_amount'])) : '' ?><?= $p['pay_by_date'] ? ' · pay by ' . h(date('d M Y', strtotime($p['pay_by_date']))) : '' ?></span><strong><?= h(rupees_label(paid_ad_balance($p) / 100)) ?></strong></li><?php endforeach; ?></ul>
        <a class="button secondary" href="client-payments.php">Go to Payments</a>
    </section>
    <?php endif; ?>

    <h2 class="pa-client-name"><?= h($month->format('F Y')) ?> · summary</h2>
    <?php paid_ads_summary($totals, $plan); ?>
    <?php if ($plan): ?><p class="pa-plan-note">📅 Planned for <?= h($month->format('F Y')) ?>: <strong><?= h(rupees_label($plan['budget_rupees'])) ?></strong><?= $plan['ad_count'] ? ' · ' . $plan['ad_count'] . ' ads' : '' ?> · paid by <?= $plan['paid_by'] === 'company' ? 'Bhavi Creations' : 'you' ?><?= $plan['pay_by_date'] ? ' · you pay on ' . h(date('d M Y', strtotime($plan['pay_by_date']))) : '' ?><?= $plan['note'] !== '' ? ' · ' . h($plan['note']) : '' ?></p><?php endif; ?>

    <section class="panel" id="ads">
        <h2>Date-wise ads · <?= h($month->format('F Y')) ?></h2>
        <?php if (!$ads): ?>
            <div class="wr-empty"><span><?= icon('megaphone') ?></span><strong>No paid ads in <?= h($month->format('F Y')) ?></strong><small>Each ad appears here with its reel or poster, the amount and its results as soon as our team adds it.</small></div>
        <?php else: ?>
        <div class="pa-list"><?php foreach ($ads as $ad) paid_ads_client_card($ad, $monthPays[(int) $ad['id']] ?? []); ?></div>
        <?php endif; ?>
    </section>

<?php elseif ($tab === 'advance'): ?>
    <section class="panel" id="ads">
        <h2>⏩ Paid ads planned in advance</h2>
        <?php if (!$advanceAds): ?>
            <div class="wr-empty"><span><?= icon('megaphone') ?></span><strong>Nothing added for next months yet</strong><small>Ads our team adds for <?= h(date('F Y', strtotime($nextMonthFirst))) ?> and later appear here.</small></div>
        <?php else: ?>
        <div class="pa-list"><?php foreach ($advanceAds as $ad) paid_ads_client_card($ad, $advancePays[(int) $ad['id']] ?? []); ?></div>
        <?php endif; ?>
    </section>
    <?php if ($plansAhead): ?>
    <section class="panel" id="plans">
        <h2>📅 Monthly plans · next months</h2>
        <?php paid_ads_plans_list($plansAhead, false, 'You', 'client-paid-ads.php?month=%s#ads'); ?>
    </section>
    <?php endif; ?>

<?php else: ?>
    <section class="panel af-panel" id="money">
        <h2>💰 Paid ads amount</h2>
        <?php ad_account_cards($summary, true); ?>
        <?php if ($dues): ?><h3 class="af-list-title">Next payment</h3><?php ad_dues_list($dues, false); ?><?php endif; ?>
        <h3 class="af-list-title">Your payments</h3>
        <?php ad_funds_list($funds, false); ?>
    </section>
<?php endif; ?>
</div>
<?php page_end(); ?>
