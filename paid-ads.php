<?php
// Managing Director: paid ads of each client — add every ad (date, reel / poster, amount, who paid, results),
// mark client payments done, and send the month's paid ads report to the client for their feedback.
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/paid-ads.php';
$user = require_roles(['admin', 'manager']);
$clientId = (int) ($_GET['client_id'] ?? $_POST['client_id'] ?? 0);
$client = $clientId ? one('SELECT * FROM clients WHERE id=? AND deleted_at IS NULL', [$clientId]) : null;
if ($clientId && !$client) fail(404, 'Client not found.');
$month = paid_ads_month(is_string($_POST['month'] ?? null) ? $_POST['month'] : null);
$editId = (int) ($_GET['edit'] ?? 0);
$record = $editId && $client ? one('SELECT * FROM client_paid_ads WHERE id=? AND client_id=? AND deleted_at IS NULL', [$editId, $clientId]) : null;
if ($editId && !$record) fail(404, 'Paid ad not found.');
// Tabs: This month (only the chosen month) · Advance (ads and plans for next months) · Package amount.
$tab = is_string($_GET['tab'] ?? $_POST['tab'] ?? null) && in_array($_GET['tab'] ?? $_POST['tab'], ['month', 'advance', 'amount'], true) ? ($_GET['tab'] ?? $_POST['tab']) : 'month';
$nextMonthFirst = date('Y-m-01', strtotime('first day of next month'));
$back = static fn(string $hash = '') => 'paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=' . $tab . $hash;
// The tab and month an ad belongs to.
$adUrl = static fn(string $date, string $hash = '') => 'paid-ads.php?client_id=' . $clientId . '&month=' . substr($date, 0, 7) . '&tab=' . ($date >= $nextMonthFirst ? 'advance' : 'month') . $hash;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $newFile = null;
    try {
        if (!$client) throw new InvalidArgumentException('Select a client.');
        $adId = (int) ($_POST['id'] ?? 0);
        $ad = $adId ? one('SELECT * FROM client_paid_ads WHERE id=? AND client_id=? AND deleted_at IS NULL', [$adId, $clientId]) : null;
        if ($adId && !$ad) throw new InvalidArgumentException('This paid ad is no longer available.');
        if ($action === 'save_ad') {
            $data = paid_ad_input();
            $hasPayments = $ad && count_value('SELECT COUNT(*) FROM client_ad_payments WHERE ad_id=?', [$adId]) > 0;
            if ($hasPayments) {
                // Paid so far comes from the dated payments, not from this form.
                if (money_cents($data['amount']) < money_cents($ad['client_paid_amount'])) throw new InvalidArgumentException('The amount cannot be less than what the client already paid (' . rupees_label($ad['client_paid_amount']) . ').');
                $data['client_paid_amount'] = $ad['client_paid_amount'];
            }
            $newFile = paid_ad_store_creative();
            $oldFile = null;
            db()->beginTransaction();
            if ($ad) {
                $sets = implode(',', array_map(static fn($k) => "$k=?", array_keys($data)));
                $values = array_values($data);
                if ($newFile || !empty($_POST['remove_creative'])) {
                    $oldFile = $ad['creative_path'];
                    $sets .= ',creative_path=?,creative_name=?,creative_mime=?,creative_size=?';
                    array_push($values, ...($newFile ?? [null, null, null, null]));
                }
                query("UPDATE client_paid_ads SET $sets WHERE id=? AND client_id=?", [...$values, $adId, $clientId]);
                $savedId = $adId;
            } else {
                [$data['creative_path'], $data['creative_name'], $data['creative_mime'], $data['creative_size']] = $newFile ?? [null, null, null, null];
                $data['client_id'] = $clientId; $data['created_by'] = $user['id'];
                query('INSERT INTO client_paid_ads (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')', array_values($data));
                $savedId = (int) db()->lastInsertId();
            }
            // What the client paid in this form becomes the first dated payment (on the ad date, or today for a future ad).
            if (!$hasPayments && money_cents($data['client_paid_amount']) > 0) {
                query('INSERT INTO client_ad_payments (ad_id,client_id,pay_date,amount,note,created_by) VALUES (?,?,?,?,?,?)', [$savedId, $clientId, min($data['ad_date'], today()), $data['client_paid_amount'], '', $user['id']]);
            }
            paid_ad_refresh($savedId);
            db()->commit();
            paid_ad_delete_file($oldFile);
            $newFile = null;
            $saved = one('SELECT * FROM client_paid_ads WHERE id=?', [$savedId]);
            $when = date('d M Y', strtotime($data['ad_date']));
            flash(($ad ? 'Paid ad updated' : 'Paid ad added') . ' for ' . $when . ($data['ad_date'] >= $nextMonthFirst ? ' (Advance tab)' : '') . '. ' . (paid_ad_balance($saved) > 0 ? rupees_label(paid_ad_balance($saved) / 100) . ' is pending with ' . $client['client_name'] . '.' : 'Payment done.') . ' Click "Send to client" so the client sees it.');
            redirect($adUrl($data['ad_date'], '#ads'));
        } elseif ($action === 'delete_ad' && $ad) {
            query('UPDATE client_paid_ads SET deleted_at=NOW() WHERE id=? AND client_id=?', [$adId, $clientId]);
            paid_ad_delete_file($ad['creative_path']);
            flash('Paid ad deleted.');
            redirect($back('#ads'));
        } elseif ($action === 'mark_paid' && $ad) {
            // The whole balance came today: saved as one payment (the client sees it after Send).
            $balance = paid_ad_balance($ad);
            if ($balance <= 0) throw new InvalidArgumentException('Nothing is pending for this ad.');
            db()->beginTransaction();
            paid_ad_add_payment($ad, today(), decimal_money($balance), 'Full balance');
            db()->commit();
            flash(rupees_label($balance / 100) . ' saved as paid today — payment done. Click "Send to client" so the client sees it.');
            redirect($back('#ads'));
        } elseif ($action === 'mark_pending' && $ad) {
            db()->beginTransaction();
            query('DELETE FROM client_ad_payments WHERE ad_id=? AND client_id=?', [$adId, $clientId]);
            paid_ad_refresh($adId);
            db()->commit();
            flash('Payments removed — this ad is Payment pending again.');
            redirect($back('#ads'));
        } elseif ($action === 'receive_part' && $ad) {
            // One payment from the client (part or all of the balance) on any date. Add as many as needed.
            $got = ad_money_input('received_amount', 'the amount received');
            $date = date_input('received_date');
            $balance = paid_ad_balance($ad);
            if ($balance <= 0) throw new InvalidArgumentException('Nothing is pending for this ad.');
            if (money_cents($got) > $balance) throw new InvalidArgumentException('Only ' . rupees_label($balance / 100) . ' is pending for this ad.');
            db()->beginTransaction();
            paid_ad_add_payment($ad, $date, $got, client_text_value($_POST['received_note'] ?? '', 500, 'Note'));
            db()->commit();
            $left = $balance - money_cents($got);
            flash(rupees_label($got) . ' paid on ' . date('d M Y', strtotime($date)) . ' saved. ' . ($left > 0 ? 'Balance ' . rupees_label($left / 100) . ' still pending.' : 'Payment done.') . ' Click "Send to client" so the client sees it.');
            redirect($back('#ads'));
        } elseif ($action === 'delete_payment' && $ad) {
            db()->beginTransaction();
            $deleted = query('DELETE FROM client_ad_payments WHERE id=? AND ad_id=? AND client_id=?', [(int) ($_POST['payment_id'] ?? 0), $adId, $clientId])->rowCount();
            paid_ad_refresh($adId);
            db()->commit();
            if (!$deleted) throw new InvalidArgumentException('This payment is no longer available.');
            flash('Payment deleted.');
            redirect($back('#ads'));
        } elseif ($action === 'send_payments') {
            if (empty($client['user_id'])) throw new InvalidArgumentException('This client has no login yet, so payments cannot be sent.');
            $sent = paid_ads_share_payments($client);
            if (!$sent) throw new InvalidArgumentException('There are no new payments to send.');
            flash($sent . ' ' . ($sent === 1 ? 'payment' : 'payments') . ' sent — the client can see ' . ($sent === 1 ? 'it' : 'them') . ' now.');
            redirect($back('#ads'));
        } elseif ($action === 'remind_payment') {
            $pending = rows("SELECT * FROM client_paid_ads WHERE client_id=? AND deleted_at IS NULL AND payment_status='pending' ORDER BY ad_date", [$clientId]);
            if (!$pending) throw new InvalidArgumentException('Nothing is pending for this client.');
            if (empty($client['user_id'])) throw new InvalidArgumentException('This client has no login yet, so the reminder cannot be sent.');
            $total = array_sum(array_map('paid_ad_balance', $pending));
            $lines = array_map(static fn($a) => '• ' . date('d M Y', strtotime($a['ad_date'])) . ' · ' . (PAID_AD_CREATIVES[$a['creative_type']] ?? 'Ad') . ($a['title'] !== '' ? ' · ' . $a['title'] : '') . ' · ' . rupees_label(paid_ad_balance($a) / 100) . ($a['pay_by_date'] ? ' · pay by ' . date('d M Y', strtotime($a['pay_by_date'])) : ''), array_slice($pending, 0, 15));
            paid_ads_notify_client($client, 'Payment pending · Paid ads', 'Balance for your paid ads: please pay ' . rupees_label($total / 100) . ' (' . $pending[0]['ad_date'] . ").\n" . implode("\n", $lines));
            query("UPDATE client_paid_ads SET payment_reminded_at=NOW() WHERE client_id=? AND deleted_at IS NULL AND payment_status='pending'", [$clientId]);
            flash('Payment reminder sent to the client.');
            redirect($back('#pending'));
        } elseif ($action === 'save_fund') {
            $fund = ad_fund_input();
            query('INSERT INTO client_ad_funds (client_id,fund_date,given_by,amount,payment_mode,note,created_by) VALUES (?,?,?,?,?,?,?)',
                [$clientId, $fund['fund_date'], $fund['given_by'], $fund['amount'], $fund['payment_mode'], $fund['note'], $user['id']]);
            if ($fund['given_by'] === 'client') paid_ads_notify_client($client, 'Payment received · Paid ads', 'We received ' . rupees_label($fund['amount']) . ' from you for ads on ' . date('d M Y', strtotime($fund['fund_date'])) . ' (' . substr($fund['fund_date'], 0, 7) . '). Thank you!');
            flash(($fund['given_by'] === 'client' ? 'Client payment' : 'Amount from Bhavi Creations') . ' saved: ' . rupees_label($fund['amount']) . '.');
            redirect($back('#payments'));
        } elseif ($action === 'delete_fund') {
            query('UPDATE client_ad_funds SET deleted_at=NOW() WHERE id=? AND client_id=? AND deleted_at IS NULL', [(int) ($_POST['fund_id'] ?? 0), $clientId]);
            flash('Payment deleted.');
            redirect($back('#payments'));
        } elseif ($action === 'save_total') {
            // Paid ads amount agreed with the client (0 allowed to clear it).
            $total = client_amount_input($_POST['total_amount'] ?? '', 'the paid ads amount') ?? '0.00';
            query('INSERT INTO client_ad_accounts (client_id,total_amount,note,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE total_amount=VALUES(total_amount),note=VALUES(note),updated_by=VALUES(updated_by)',
                [$clientId, $total, client_text_value($_POST['total_note'] ?? '', 500, 'Note'), $user['id']]);
            flash('Paid ads amount saved: ' . rupees_label($total) . '.');
            redirect($back('#amount'));
        } elseif ($action === 'save_due') {
            $dueAmount = ad_money_input('due_amount', 'the next payment amount');
            $dueDate = date_input('due_date');
            query('INSERT INTO client_ad_dues (client_id,due_date,amount,note,created_by) VALUES (?,?,?,?,?)', [$clientId, $dueDate, $dueAmount, client_text_value($_POST['due_note'] ?? '', 500, 'Note'), $user['id']]);
            paid_ads_notify_client($client, 'Next payment · Paid ads', 'Next payment for your ads: ' . rupees_label($dueAmount) . ' on ' . date('d M Y', strtotime($dueDate)) . ' (' . substr($dueDate, 0, 7) . ').');
            flash('Next payment added: ' . rupees_label($dueAmount) . ' on ' . date('d M Y', strtotime($dueDate)) . '.');
            redirect($back('#next-payment'));
        } elseif ($action === 'receive_due') {
            db()->beginTransaction();
            $due = one("SELECT * FROM client_ad_dues WHERE id=? AND client_id=? AND deleted_at IS NULL AND status='upcoming' FOR UPDATE", [(int) ($_POST['due_id'] ?? 0), $clientId]);
            if (!$due) throw new InvalidArgumentException('This next payment is no longer pending.');
            query("INSERT INTO client_ad_funds (client_id,fund_date,given_by,amount,payment_mode,note,created_by) VALUES (?,?,'client',?,'',?,?)", [$clientId, today(), $due['amount'], mb_substr('Next payment of ' . date('d M Y', strtotime($due['due_date'])) . ($due['note'] !== '' ? ' · ' . $due['note'] : ''), 0, 500), $user['id']]);
            query("UPDATE client_ad_dues SET status='received',received_at=NOW() WHERE id=?", [$due['id']]);
            db()->commit();
            paid_ads_notify_client($client, 'Payment received · Paid ads', 'We received ' . rupees_label($due['amount']) . ' from you for ads (' . date('Y-m') . '). Thank you!');
            flash(rupees_label($due['amount']) . ' received — added to Client paid.');
            redirect($back('#amount'));
        } elseif ($action === 'delete_due') {
            query('UPDATE client_ad_dues SET deleted_at=NOW() WHERE id=? AND client_id=? AND deleted_at IS NULL', [(int) ($_POST['due_id'] ?? 0), $clientId]);
            flash('Next payment deleted.');
            redirect($back('#next-payment'));
        } elseif ($action === 'save_plan') {
            // Plan the month(s) in advance: one row per month (saving again updates that month).
            $plan = paid_ad_plan_input();
            db()->beginTransaction();
            foreach ($plan['months'] as $m) {
                query('INSERT INTO client_ad_month_plans (client_id,plan_month,budget,ad_count,paid_by,pay_by_date,note,created_by) VALUES (?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE budget=VALUES(budget),ad_count=VALUES(ad_count),paid_by=VALUES(paid_by),pay_by_date=VALUES(pay_by_date),note=VALUES(note)',
                    [$clientId, $m, $plan['budget'], $plan['ad_count'], $plan['paid_by'], $plan['pay_by_date'], $plan['note'], $user['id']]);
            }
            db()->commit();
            $firstLabel = date('F Y', strtotime($plan['months'][0]));
            $range = count($plan['months']) > 1 ? $firstLabel . ' – ' . date('F Y', strtotime(end($plan['months']))) : $firstLabel;
            paid_ads_notify_client($client, 'Paid ads plan · ' . $range, 'Paid ads planned for ' . $range . ' (' . substr($plan['months'][0], 0, 7) . '): ' . rupees_label($plan['budget']) . ' a month'
                . ($plan['ad_count'] ? ', ' . $plan['ad_count'] . ' ads' : '') . '. Paid by ' . ($plan['paid_by'] === 'company' ? 'Bhavi Creations' : 'you') . '.'
                . ($plan['pay_by_date'] ? ' Payment date: ' . date('d M Y', strtotime($plan['pay_by_date'])) . '.' : '') . ($plan['note'] !== '' ? "\n" . $plan['note'] : ''));
            flash('Paid ads planned for ' . $range . ': ' . rupees_label($plan['budget']) . ' a month. The client can see it.');
            redirect('paid-ads.php?client_id=' . $clientId . '&month=' . substr($plan['months'][0], 0, 7) . ($plan['months'][0] >= $nextMonthFirst ? '&tab=advance#plans' : '&tab=month'));
        } elseif ($action === 'delete_plan') {
            query('DELETE FROM client_ad_month_plans WHERE id=? AND client_id=?', [(int) ($_POST['plan_id'] ?? 0), $clientId]);
            flash('Monthly plan deleted. Ads already added are kept.');
            redirect($back('#plans'));
        } elseif ($action === 'send_report') {
            report_feedback_send($client, $month, 'paid_ads', client_text_value($_POST['md_note'] ?? '', 1000, 'Message'));
            $sent = paid_ads_share_payments($client); // payments go with the report
            flash('Paid ads report for ' . $month->format('F Y') . ' sent to the client' . ($sent ? ' with ' . $sent . ' new ' . ($sent === 1 ? 'payment' : 'payments') : '') . '.');
            redirect($back('#send-report'));
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        if ($newFile) paid_ad_delete_file($newFile[0]);
        $error = mutation_error($e);
    }
}

$clients = rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL ORDER BY client_name');
$prev = $month->modify('-1 month'); $next = $month->modify('+1 month');
$adError = $error && ($_POST['action'] ?? '') === 'save_ad';
// Add / edit form values: after a failed save the posted values, else the ad being edited.
$v = static fn(string $key, string $fallback = '') => $adError && is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : (string) ($record[$key] ?? $fallback);
$paidBy = $v('paid_by', 'client');
$clientName = $client['client_name'] ?? '';
$monthUrl = static fn(int $id) => 'paid-ads.php?client_id=' . $id . '&month=%s#ads';
$plan = $client ? paid_ads_plan($clientId, $month) : null;
$planError = $error && ($_POST['action'] ?? '') === 'save_plan';
$planRecord = $client && !empty($_GET['plan_edit']) ? $plan : null;
// Plan form values: after a failed save the posted values, else the plan being edited.
$pv = static fn(string $key, string $fallback = '') => $planError && is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : $fallback;
// Which form is open: only that form's fields show (no lists). Editing or a failed save keeps it open.
$formMode = $record || $adError ? 'ad' : ($planRecord || $planError ? 'plan' : (in_array($_GET['form'] ?? '', ['ad', 'plan'], true) ? $_GET['form'] : ''));
$formUrl = static fn(string $form) => 'paid-ads.php?' . ($clientId ? 'client_id=' . $clientId . '&' : '') . 'month=' . $month->format('Y-m') . '&tab=' . ($form === 'plan' ? 'advance' : ($tab === 'amount' ? 'month' : $tab)) . '&form=' . $form . '#' . $form . '-form';
$closeUrl = ($clientId ? 'paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=' . $tab : 'paid-ads.php?month=' . $month->format('Y-m'));
$planMonthDefault = $planRecord ? $month->format('Y-m') : ($month->format('Y-m') <= date('Y-m') ? date('Y-m', strtotime('first day of next month')) : $month->format('Y-m'));
page_start('Paid ads', 'paid-ads.php');
error_message($error);
?>
<div class="pa-page">
<header class="pa-head">
    <div><h1>Paid ads</h1><p class="help"><strong>This month</strong> shows only the chosen month. <strong>Advance</strong> shows ads and plans added ahead for next months. Add each payment the client makes with its date — the client sees it after you click <strong>Send to client</strong>.</p>
        <div class="pa-head-actions"><a class="button <?= $formMode === 'ad' ? 'primary is-open' : ($formMode ? 'secondary' : 'primary') ?>" href="<?= h($formUrl('ad')) ?>"<?= $formMode === 'ad' ? ' aria-current="true"' : '' ?>><?= icon('plus') ?> Add paid ad</a><a class="button <?= $formMode === 'plan' ? 'primary is-open' : 'secondary' ?>" href="<?= h($formUrl('plan')) ?>"<?= $formMode === 'plan' ? ' aria-current="true"' : '' ?>>📅 Plan a month in advance</a><?php if ($client): ?><a class="button secondary" href="<?= h('paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=month') ?>#send-report"><?= icon('send') ?> Send report to client</a><?php endif; ?></div>
    </div>
    <form method="get" class="pa-pick">
        <label><span>Client</span><select name="client_id" onchange="this.form.submit()"><option value="">All clients (overview)</option><?= options($clients, 'client_name', $clientId) ?></select></label>
        <input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>">
        <nav class="pa-month" aria-label="Choose month">
            <a href="?client_id=<?= $clientId ?: '' ?>&month=<?= $prev->format('Y-m') ?>" aria-label="Previous month">‹</a>
            <strong><?= h($month->format('F Y')) ?></strong>
            <a href="?client_id=<?= $clientId ?: '' ?>&month=<?= $next->format('Y-m') ?>" aria-label="Next month">›</a>
        </nav>
        <noscript><button class="secondary">Open</button></noscript>
    </form>
</header>

<?php if ($client && !$formMode):
    $hidden = static fn(int $id = 0) => csrf_field() . '<input type="hidden" name="client_id" value="' . $clientId . '"><input type="hidden" name="month" value="' . h($month->format('Y-m')) . '"><input type="hidden" name="tab" value="' . h($tab) . '">' . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');
    $advanceAds = paid_ads_advance_rows($clientId);
    $plansAhead = array_values(array_filter(paid_ads_plans_ahead($clientId), static fn($p) => $p['plan_month'] >= $nextMonthFirst));
    [$unsentCount, $unsentTotal] = paid_ads_unsent($clientId);
    $tabUrl = static fn(string $t) => 'paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=' . $t;
    $isThisMonth = $month->format('Y-m') === date('Y-m');
?>
    <h2 class="pa-client-name pa-client-title"><?= h($clientName) ?></h2>
    <nav class="pa-tabs" aria-label="Paid ads view">
        <a class="pa-tab<?= $tab === 'month' ? ' is-active' : '' ?>" href="<?= h($tabUrl('month')) ?>"<?= $tab === 'month' ? ' aria-current="page"' : '' ?>>📆 <?= $isThisMonth ? 'This month' : 'Month' ?> <small><?= h($month->format('F Y')) ?></small></a>
        <a class="pa-tab<?= $tab === 'advance' ? ' is-active' : '' ?>" href="<?= h($tabUrl('advance')) ?>"<?= $tab === 'advance' ? ' aria-current="page"' : '' ?>>⏩ Advance <small>next months</small><?php if (count($advanceAds) + count($plansAhead)): ?><span class="pa-tab-count"><?= count($advanceAds) + count($plansAhead) ?></span><?php endif; ?></a>
        <a class="pa-tab<?= $tab === 'amount' ? ' is-active' : '' ?>" href="<?= h($tabUrl('amount')) ?>"<?= $tab === 'amount' ? ' aria-current="page"' : '' ?>>💰 Package amount <small>optional</small></a>
    </nav>
    <?php if ($tab !== 'amount' && $unsentCount): ?>
    <section class="pa-unsent" role="status">
        <span>📤 <strong><?= $unsentCount ?> <?= $unsentCount === 1 ? 'payment' : 'payments' ?> · <?= h(rupees_label($unsentTotal / 100)) ?></strong> not sent to <?= h($clientName) ?> yet. The client sees payments after you send.</span>
        <?php if (!empty($client['user_id'])): ?><form method="post"><?= $hidden() ?><input type="hidden" name="action" value="send_payments"><button type="submit" class="primary"><?= icon('send') ?> Send to client</button></form><?php else: ?><small class="muted">This client has no login yet.</small><?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($tab === 'month'):
        $ads = paid_ads_rows($clientId, $month);
        $totals = paid_ads_totals($ads);
    ?>
    <?php paid_ads_summary($totals, $plan); ?>
    <?php if ($plan): ?><p class="pa-plan-note">📅 Planned for <?= h($month->format('F Y')) ?>: <strong><?= h(rupees_label($plan['budget_rupees'])) ?></strong><?= $plan['ad_count'] ? ' · ' . $plan['ad_count'] . ' ads' : '' ?> · paid by <?= $plan['paid_by'] === 'company' ? 'Bhavi Creations' : h($clientName) ?><?= $plan['pay_by_date'] ? ' · client pays on ' . h(date('d M Y', strtotime($plan['pay_by_date']))) : '' ?><?= $plan['note'] !== '' ? ' · ' . h($plan['note']) : '' ?> <a href="<?= h($back('') . '&plan_edit=1#plan-form') ?>">Edit plan</a></p><?php endif; ?>
    <?php elseif ($tab === 'advance'): ?>
    <p class="help pa-tab-help">Paid ads and monthly plans added <strong>in advance</strong> — from <?= h(date('F Y', strtotime($nextMonthFirst))) ?> on. Add an ad with a next-month date, or plan a whole month below.</p>
    <?php endif; ?>
<?php endif; ?>

<?php if ($formMode === 'ad'):
    $recordPays = $record ? (paid_ads_payments([$record])[(int) $record['id']] ?? []) : [];
    $formDate = $tab === 'advance' && !$client ? today() : ($tab === 'advance' ? $nextMonthFirst : ($month->format('Y-m') === date('Y-m') ? today() : $month->format('Y-m-d')));
?>
<section class="panel pa-form-panel" id="ad-form">
    <h2 class="pa-form-title"><?= icon($record ? 'edit' : 'plus') ?> <?= $record ? 'Edit paid ad' : 'Add paid ad' ?></h2>
    <form method="post" enctype="multipart/form-data" data-upload-progress class="pa-form" data-pa-form><?= csrf_field() ?>
        <input type="hidden" name="action" value="save_ad"><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>"><input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="id" value="<?= (int) ($record['id'] ?? 0) ?>">
        <div class="pa-steps">
            <?php if ($record): ?>
                <input type="hidden" name="client_id" value="<?= $clientId ?>" data-pa-client data-name="<?= h($clientName) ?>">
                <div class="pa-step-fixed"><span><b>1</b> Client</span><strong><?= h($clientName) ?></strong></div>
            <?php else: ?>
                <label><span><b>1</b> Client *</span><select name="client_id" required data-pa-client><option value="">Choose client</option><?= options($clients, 'client_name', $clientId ?: null) ?></select></label>
            <?php endif; ?>
            <label><span><b>2</b> Date *</span><input type="date" name="ad_date" required value="<?= h($v('ad_date', $formDate)) ?>"><small><?= $tab === 'advance' && $client ? 'A date in next month or later — it shows in Advance.' : 'Any date — a next-month date goes to Advance.' ?></small></label>
            <label><span><b>3</b> Amount (₹) *</span><input type="number" name="amount" min="0.01" max="9999999999.99" step="0.01" required value="<?= h($v('amount')) ?>" placeholder="e.g. 5000" data-pa-amount></label>
        </div>
        <fieldset class="pa-payer">
            <legend><b>4</b> Paid by</legend>
            <label class="pa-radio"><input type="radio" name="paid_by" value="client"<?= $paidBy !== 'company' ? ' checked' : '' ?> data-pa-payer><span><strong data-pa-client-name><?= h($clientName ?: 'Client') ?></strong><small>The client pays the ad money</small></span></label>
            <label class="pa-radio"><input type="radio" name="paid_by" value="company"<?= $paidBy === 'company' ? ' checked' : '' ?> data-pa-payer><span><strong>Bhavi Creations</strong><small>We pay now · the client pays us back</small></span></label>
        </fieldset>
        <div class="pa-paybox">
            <?php if ($recordPays): ?>
            <div class="pa-paid-locked"><span data-pa-paid-label>Client paid so far</span><strong><?= h(rupees_label($record['client_paid_amount'])) ?></strong><input type="hidden" value="<?= h($record['client_paid_amount']) ?>" data-pa-paid><small data-pa-paid-hint><?= count($recordPays) ?> dated <?= count($recordPays) === 1 ? 'payment' : 'payments' ?> — use <b>Add payment</b> in the list to add more.</small></div>
            <?php else: ?>
            <label><span data-pa-paid-label>How much has the client paid? (₹)</span><input type="number" name="client_paid_amount" min="0" max="9999999999.99" step="0.01" value="<?= h($record || $adError ? $v('client_paid_amount') : '') ?>" data-pa-paid><small data-pa-paid-hint>Leave empty if the client paid the full amount.</small></label>
            <?php endif; ?>
            <label data-pa-payby><span>Client will pay the balance on</span><input type="date" name="pay_by_date" value="<?= h($v('pay_by_date')) ?>"><small>The date the client told you · any date, future too.</small></label>
            <p class="pa-balance" data-pa-balance aria-live="polite"></p>
        </div>
        <label class="pa-link-field"><span><b>5</b> Reel / poster link <small>(Instagram, Facebook, YouTube, Drive…)</small></span><input type="url" name="creative_link" maxlength="2048" placeholder="https://www.instagram.com/reel/…" value="<?= h($v('creative_link')) ?>"></label>
        <?php $hasMore = $record && ($record['end_date'] || $record['title'] !== '' || $record['reach'] || $record['clicks'] || $record['leads'] || $record['creative_path'] || (string) $record['notes'] !== ''); ?>
        <details class="pa-more"<?= $hasMore || $adError ? ' open' : '' ?>>
            <summary>More details <small>(optional) — platform, reach / clicks / leads, upload, notes</small></summary>
            <div class="pa-form-grid">
                <label><span>Ran till</span><input type="date" name="end_date" value="<?= h($v('end_date')) ?>"></label>
                <label><span>Platform</span><select name="platform"><?php foreach (CLIENT_AD_PLATFORMS as $k => $l): ?><option value="<?= h($k) ?>"<?= $v('platform', 'meta') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                <label><span>Ad for</span><select name="creative_type"><?php foreach (PAID_AD_CREATIVES as $k => $l): ?><option value="<?= h($k) ?>"<?= $v('creative_type', 'reel') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                <label class="pa-wide"><span>Ad name</span><input name="title" maxlength="255" value="<?= h($v('title')) ?>" placeholder="e.g. Diwali offer reel"></label>
                <label><span>Reach</span><input type="number" name="reach" min="0" step="1" value="<?= h($v('reach') === '0' ? '' : $v('reach')) ?>" placeholder="0"></label>
                <label><span>Clicks</span><input type="number" name="clicks" min="0" step="1" value="<?= h($v('clicks') === '0' ? '' : $v('clicks')) ?>" placeholder="0"></label>
                <label><span>Leads</span><input type="number" name="leads" min="0" step="1" value="<?= h($v('leads') === '0' ? '' : $v('leads')) ?>" placeholder="0"></label>
                <label class="pa-wide"><span>Upload the reel / poster <small>(photo, video or PDF · up to 1 GB)</small></span><input type="file" name="creative" accept="image/*,video/*,.mkv,.pdf"></label>
                <?php if (!empty($record['creative_path'])): ?><div class="pa-wide pa-current"><?= paid_ad_preview($record) ?><span><?= h($record['creative_name']) ?><small>Choose a new file to replace it</small></span><label class="pa-check"><input type="checkbox" name="remove_creative" value="1"> Remove</label></div><?php endif; ?>
                <label class="pa-full"><span>Notes</span><textarea name="notes" rows="2" maxlength="2000" placeholder="e.g. Target: Hyderabad, 25–45 age, 5 days"><?= h($v('notes')) ?></textarea></label>
            </div>
        </details>
        <div class="pa-form-actions"><button class="primary" type="submit"><?= icon('check') ?> <?= $record ? 'Save changes' : 'Save paid ad' ?></button> <a class="button secondary" href="<?= h($closeUrl . ($client ? '#ads' : '')) ?>">Cancel</a></div>
    </form>
</section>
<?php endif; ?>

<?php if ($formMode === 'plan'): ?>
<section class="panel pa-form-panel pa-plan-panel" id="plan-form">
    <h2 class="pa-form-title">📅 <?= $planRecord ? 'Edit plan · ' . h($month->format('F Y')) : 'Plan a month in advance' ?></h2>
    <p class="help">Set a month's paid ads budget before the ads run — next month or later. Each month then shows <strong>planned · used · left</strong>. The client sees the plan too.</p>
    <form method="post" class="pa-form" data-pa-plan><?= csrf_field() ?>
        <input type="hidden" name="action" value="save_plan"><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>"><input type="hidden" name="tab" value="<?= h($tab) ?>">
        <div class="pa-steps">
            <?php if ($planRecord): ?>
                <input type="hidden" name="client_id" value="<?= $clientId ?>" data-pa-plan-client data-name="<?= h($clientName) ?>">
                <div class="pa-step-fixed"><span><b>1</b> Client</span><strong><?= h($clientName) ?></strong></div>
            <?php else: ?>
                <label><span><b>1</b> Client *</span><select name="client_id" required data-pa-plan-client><option value="">Choose client</option><?= options($clients, 'client_name', $planError ? $pv('client_id') : ($clientId ?: null)) ?></select></label>
            <?php endif; ?>
            <label><span><b>2</b> Month *</span><input type="month" name="plan_month" required value="<?= h($pv('plan_month', $planMonthDefault)) ?>" placeholder="YYYY-MM"<?= $planRecord ? ' readonly' : '' ?>></label>
            <label><span><b>3</b> Budget for the month (₹) *</span><input type="number" name="plan_budget" min="0.01" max="9999999999.99" step="0.01" required placeholder="e.g. 20000" value="<?= h($pv('plan_budget', $planRecord ? (string) $planRecord['budget_rupees'] : '')) ?>"></label>
            <label><span><b>4</b> Number of ads <small>(optional)</small></span><input type="number" name="plan_ads" min="0" max="999" step="1" placeholder="e.g. 8" value="<?= h($pv('plan_ads', $planRecord && $planRecord['ad_count'] ? (string) $planRecord['ad_count'] : '')) ?>"></label>
        </div>
        <?php $planPayer = $pv('plan_paid_by', $planRecord['paid_by'] ?? 'client'); ?>
        <fieldset class="pa-payer">
            <legend><b>5</b> Paid by</legend>
            <label class="pa-radio"><input type="radio" name="plan_paid_by" value="client"<?= $planPayer !== 'company' ? ' checked' : '' ?>><span><strong data-pa-plan-name><?= h($clientName ?: 'Client') ?></strong><small>The client pays the ad money</small></span></label>
            <label class="pa-radio"><input type="radio" name="plan_paid_by" value="company"<?= $planPayer === 'company' ? ' checked' : '' ?>><span><strong>Bhavi Creations</strong><small>We pay · the client pays us back</small></span></label>
        </fieldset>
        <div class="pa-form-grid">
            <label><span>Client will pay on</span><input type="date" name="plan_pay_by" value="<?= h($pv('plan_pay_by', (string) ($planRecord['pay_by_date'] ?? ''))) ?>"><small>The date the client told you · optional</small></label>
            <?php if (!$planRecord): ?><label><span>Repeat</span><select name="plan_repeat"><?php foreach (PAID_AD_PLAN_REPEAT as $k => $l): ?><option value="<?= $k ?>"<?= $pv('plan_repeat', '1') === (string) $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label><?php endif; ?>
            <label class="pa-wide"><span>Note <small>(optional)</small></span><input name="plan_note" maxlength="500" placeholder="e.g. Sankranti offer – 4 reels + 4 posters" value="<?= h($pv('plan_note', (string) ($planRecord['note'] ?? ''))) ?>"></label>
        </div>
        <div class="pa-form-actions"><button class="primary" type="submit"><?= icon('check') ?> <?= $planRecord ? 'Save plan' : 'Save monthly plan' ?></button> <a class="button secondary" href="<?= h($closeUrl . ($client ? '#plans' : '')) ?>">Cancel</a></div>
    </form>
</section>
<?php endif; ?>

<?php if (!$formMode): ?>
<?php if (!$client):
    $overview = rows("SELECT c.id,c.client_name,c.paid_ads,COUNT(a.id) AS ads,COALESCE(SUM(a.amount),0) AS spent,
            COALESCE(SUM(CASE WHEN a.payment_status='pending' THEN a.amount-a.client_paid_amount END),0) AS pending,
            COALESCE(SUM(a.reach),0) AS reach,COALESCE(SUM(a.clicks),0) AS clicks,COALESCE(SUM(a.leads),0) AS leads,
            f.feedback,f.sent_at,pl.budget AS plan_budget
        FROM clients c
        LEFT JOIN client_paid_ads a ON a.client_id=c.id AND a.deleted_at IS NULL AND a.ad_date>=? AND a.ad_date<?
        LEFT JOIN client_report_feedback f ON f.client_id=c.id AND f.report_month=? AND f.report_kind='paid_ads'
        LEFT JOIN client_ad_month_plans pl ON pl.client_id=c.id AND pl.plan_month=?
        WHERE c.deleted_at IS NULL GROUP BY c.id,c.client_name,c.paid_ads,f.feedback,f.sent_at,pl.budget ORDER BY ads DESC,c.client_name",
        [$month->format('Y-m-d'), $next->format('Y-m-d'), $month->format('Y-m-d'), $month->format('Y-m-d')]);
    $overview = array_values(array_filter($overview, static fn($r) => (int) $r['ads'] > 0 || $r['plan_budget'] !== null || count_value('SELECT (SELECT COUNT(*) FROM client_ad_accounts WHERE client_id=? AND total_amount>0)+(SELECT COUNT(*) FROM client_ad_funds WHERE client_id=? AND deleted_at IS NULL)', [$r['id'], $r['id']]) > 0));
    $allPending = rows("SELECT c.id,c.client_name,COUNT(*) AS ads,SUM(a.amount-a.client_paid_amount) AS amount,MIN(a.ad_date) AS since,MIN(a.pay_by_date) AS pay_by FROM client_paid_ads a JOIN clients c ON c.id=a.client_id
        WHERE a.deleted_at IS NULL AND c.deleted_at IS NULL AND a.payment_status='pending' GROUP BY c.id,c.client_name ORDER BY since");
?>
    <?php if ($allPending): ?>
    <section class="panel pa-pending" id="pending">
        <h2>⏳ Balance pending with clients</h2>
        <p class="help">Money the client still has to pay for their ads. Open the client and click <strong>Received</strong> when they pay.</p>
        <div class="table-scroll"><table class="pa-stack"><thead><tr><th>Client</th><th>Ads</th><th>Balance pending</th><th>Will pay on</th><th></th></tr></thead><tbody>
        <?php foreach ($allPending as $p): ?><tr><td data-label="Client"><strong><?= h($p['client_name']) ?></strong></td><td data-label="Ads"><?= (int) $p['ads'] ?></td><td class="pa-amount is-pending" data-label="Balance"><?= h(rupees_label($p['amount'])) ?></td><td data-label="Will pay on"><?= $p['pay_by'] ? h(date('d M Y', strtotime($p['pay_by']))) . ($p['pay_by'] < today() ? ' <span class="pa-late">overdue</span>' : '') : '<span class="muted">—</span>' ?></td><td><a class="button secondary" href="?client_id=<?= (int) $p['id'] ?>&month=<?= h(substr($p['since'], 0, 7)) ?>#pending">Open</a></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
    <?php endif; ?>
    <section class="panel">
        <h2><?= h($month->format('F Y')) ?> · all clients</h2>
        <?php if (!$overview): ?>
            <p class="muted">No paid ads in <?= h($month->format('F Y')) ?>. Use <strong>Add paid ad</strong> above.</p>
        <?php else: ?>
        <div class="table-scroll"><table class="pa-stack"><thead><tr><th>Client</th><th>Ads</th><th>Planned</th><th>Used</th><th>Balance pending</th><th>Amount · paid · remaining</th><th>Results</th><th>Report</th><th></th></tr></thead><tbody>
        <?php foreach ($overview as $o): ?><tr>
            <td data-label="Client"><strong><?= h($o['client_name']) ?></strong></td><td data-label="Ads"><?= (int) $o['ads'] ?></td><td data-label="Planned"><?= $o['plan_budget'] !== null ? h(rupees_label($o['plan_budget'])) : '<span class="muted">—</span>' ?></td><td data-label="Used"><?= h(rupees_label($o['spent'])) ?></td>
            <td class="pa-amount<?= (float) $o['pending'] > 0 ? ' is-pending' : '' ?>" data-label="Balance pending"><?= (float) $o['pending'] > 0 ? h(rupees_label($o['pending'])) : '—' ?></td>
            <td data-label="Paid ads amount"><?php $ob = ad_account_summary((int) $o['id']); ?><?php if ($ob['total'] || $ob['client_paid']): ?><small class="af-mini"><?= h(rupees_label($ob['total'] / 100)) ?> · paid <?= h(rupees_label($ob['client_paid'] / 100)) ?></small><br><strong class="<?= $ob['remaining'] > 0 ? 'af-short-text' : 'af-left-text' ?>"><?= $ob['remaining'] > 0 ? 'Remaining ' . h(rupees_label($ob['remaining'] / 100)) : '✓ Fully paid' ?></strong><?php else: ?><span class="muted">—</span><?php endif; ?></td>
            <td data-label="Results"><div class="pa-results"><span><b><?= number_format((int) $o['reach']) ?></b> reach</span><span><b><?= number_format((int) $o['clicks']) ?></b> clicks</span><span class="is-leads"><b><?= number_format((int) $o['leads']) ?></b> leads</span></div></td>
            <td data-label="Report"><?= report_feedback_badge($o['sent_at'] ? $o : null) ?></td>
            <td><a class="button secondary" href="?client_id=<?= (int) $o['id'] ?>&month=<?= h($month->format('Y-m')) ?>">Open</a></td>
        </tr><?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </section>
<?php elseif ($tab === 'month'):
    $payments = paid_ads_payments($ads);
    $pending = array_values(array_filter($ads, static fn($a) => paid_ad_balance($a) > 0));
    $pendingTotal = array_sum(array_map('paid_ad_balance', $pending));
?>
    <?php if ($pending): ?>
    <section class="panel pa-pending" id="pending">
        <div class="pa-send-head">
            <div><h2>⏳ Pending with <?= h($clientName) ?> · <?= h(rupees_label($pendingTotal / 100)) ?></h2><p class="help">When the client pays, click <strong>Add payment</strong> on the ad below and enter the date and amount — as many times as needed.</p></div>
            <form method="post"><?= $hidden() ?><input type="hidden" name="action" value="remind_payment"><button type="submit" class="secondary"><?= icon('send') ?> Send payment reminder</button></form>
        </div>
        <ul class="pa-pending-list"><?php foreach ($pending as $p): ?>
            <li>
                <span><?= h(date('d M Y', strtotime($p['ad_date']))) ?> · <?= $p['paid_by'] === 'company' ? 'Bhavi Creations paid' : 'Client paying' ?> <?= h(rupees_label($p['amount'])) ?><?php if ((float) $p['client_paid_amount'] > 0): ?> · paid <?= h(rupees_label($p['client_paid_amount'])) ?><?php endif; ?><?php if ($p['pay_by_date']): ?> · <span class="<?= $p['pay_by_date'] < today() ? 'pa-late' : '' ?>">will pay on <?= h(date('d M Y', strtotime($p['pay_by_date']))) ?></span><?php endif; ?><?= $p['payment_reminded_at'] ? ' <small class="muted">· reminded ' . h(date('d M', strtotime($p['payment_reminded_at']))) . '</small>' : '' ?></span>
                <strong>Balance <?= h(rupees_label(paid_ad_balance($p) / 100)) ?></strong>
            </li>
        <?php endforeach; ?></ul>
    </section>
    <?php endif; ?>

    <section class="panel" id="ads">
        <h2>Monthly paid ads report · <?= h($month->format('F Y')) ?></h2>
        <?php if (!$ads): ?>
            <p class="muted">No paid ads for <?= h($month->format('F Y')) ?> yet. Use <strong>Add paid ad</strong> above, or ‹ › to see another month.</p>
        <?php else: paid_ads_staff_table($ads, $payments, $client, $hidden, 'paid-ads.php?client_id=' . $clientId . '&month=%s&tab=month&edit=%d#ad-form'); endif; ?>
    </section>

    <?php report_feedback_staff_box($client, $month, 'paid_ads', 'send_report'); ?>

<?php elseif ($tab === 'advance'): ?>
    <section class="panel" id="ads">
        <h2>⏩ Paid ads added in advance</h2>
        <?php if (!$advanceAds): ?>
            <p class="muted">No ads added for next months yet. Use <strong>Add paid ad</strong> above with a date in <?= h(date('F Y', strtotime($nextMonthFirst))) ?> or later.</p>
        <?php else: paid_ads_staff_table($advanceAds, paid_ads_payments($advanceAds), $client, $hidden, 'paid-ads.php?client_id=' . $clientId . '&month=%s&tab=advance&edit=%d#ad-form', true); endif; ?>
    </section>

    <section class="panel" id="plans">
        <h2>📅 Monthly plans · next months</h2>
        <?php paid_ads_plans_list($plansAhead, true, $clientName, $monthUrl($clientId), $hidden); ?>
    </section>

<?php else: ?>
    <?php
    $summary = ad_account_summary($clientId);
    $funds = ad_funds_rows($clientId);
    $dues = ad_dues_rows($clientId);
    // After a failed save, refill only the form that was sent.
    $fv = static fn(string $form, string $k, string $d = '') => $error && ($_POST['action'] ?? '') === $form && is_string($_POST[$k] ?? null) ? $_POST[$k] : $d;
    $defaultDate = $month->format('Y-m') === date('Y-m') ? today() : $month->format('Y-m-d');
    $hiddenFields = $hidden();
    ?>
    <h2 class="pa-client-name af-budget-title">Paid ads amount &amp; part payments <small>(optional · for a fixed package amount)</small></h2>
    <section class="panel af-panel" id="amount">
        <h2>Paid ads amount</h2>
        <p class="help">If the client agreed one total amount for ads, save it here. Client payments below are taken from it — <strong>Remaining</strong> is what the client still has to pay.</p>
        <?php ad_account_cards($summary); ?>
        <form method="post" class="af-inline-form"><?= $hiddenFields ?><input type="hidden" name="action" value="save_total">
            <label><span>Paid ads amount (₹)</span><input type="number" name="total_amount" min="0" max="9999999999.99" step="0.01" required placeholder="e.g. 30000" value="<?= h($fv('save_total', 'total_amount', $summary['total'] ? decimal_money($summary['total']) : '')) ?>"></label>
            <label class="af-grow"><span>Note <small>(optional)</small></span><input name="total_note" maxlength="500" placeholder="e.g. December – January Meta ads" value="<?= h($fv('save_total', 'total_note', $summary['note'])) ?>"></label>
            <button class="primary" type="submit"><?= icon('check') ?> <?= $summary['total'] ? 'Update amount' : 'Save amount' ?></button>
        </form>
    </section>

    <section class="panel af-panel" id="payments">
        <h2>Client paid · in parts</h2>
        <p class="help">Each time the client pays (full or part), add it here with the date — any date, past or future.</p>
        <form method="post" class="af-form"><?= $hiddenFields ?><input type="hidden" name="action" value="save_fund">
            <div class="pa-form-grid">
                <label><span>Amount paid (₹) *</span><input type="number" name="fund_amount" min="0.01" max="9999999999.99" step="0.01" required placeholder="e.g. 10000" value="<?= h($fv('save_fund', 'fund_amount')) ?>"></label>
                <label><span>Paid on (date) *</span><input type="date" name="fund_date" required value="<?= h($fv('save_fund', 'fund_date', $defaultDate)) ?>"></label>
                <label><span>How was it paid</span><select name="payment_mode"><option value="">Not specified</option><?php foreach (AD_FUND_MODES as $k => $l): ?><option value="<?= h($k) ?>"<?= $fv('save_fund', 'payment_mode') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                <label><span>Who paid</span><select name="given_by"><?php foreach (AD_FUND_GIVERS as $k => $l): ?><option value="<?= h($k) ?>"<?= $fv('save_fund', 'given_by', 'client') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                <label class="pa-full"><span>Note <small>(optional)</small></span><input name="fund_note" maxlength="500" placeholder="e.g. First part / advance" value="<?= h($fv('save_fund', 'fund_note')) ?>"></label>
            </div>
            <div class="pa-form-actions"><button class="primary" type="submit"><?= icon('plus') ?> Add payment</button></div>
        </form>
        <h3 class="af-list-title">Payments received</h3>
        <?php ad_funds_list($funds, true, $clientId, $month->format('Y-m')); ?>
    </section>

    <section class="panel af-panel" id="next-payment">
        <h2>Next payment</h2>
        <p class="help">The date the client will pay next and how much — any future date. The client sees it too. When the money comes, click <strong>Received</strong>.</p>
        <form method="post" class="af-inline-form"><?= $hiddenFields ?><input type="hidden" name="action" value="save_due">
            <label><span>Next payment date *</span><input type="date" name="due_date" required value="<?= h($fv('save_due', 'due_date')) ?>"></label>
            <label><span>Amount (₹) *</span><input type="number" name="due_amount" min="0.01" max="9999999999.99" step="0.01" required placeholder="<?= $summary['remaining'] > 0 ? h(decimal_money($summary['remaining'])) : 'e.g. 10000' ?>" value="<?= h($fv('save_due', 'due_amount')) ?>"></label>
            <label class="af-grow"><span>Note <small>(optional)</small></span><input name="due_note" maxlength="500" placeholder="e.g. Second part" value="<?= h($fv('save_due', 'due_note')) ?>"></label>
            <button class="primary" type="submit"><?= icon('plus') ?> Add next payment</button>
        </form>
        <?php ad_dues_list($dues, true, $clientId, $month->format('Y-m')); ?>
    </section>
<?php endif; ?>
<?php endif; ?>
</div>
<script>
(() => {
    // Add paid ad: client name on the "Paid by" choice, and a live "paid / balance / pending" line.
    const form = document.querySelector('[data-pa-form]');
    if (!form) return;
    const client = form.querySelector('[data-pa-client]'), amount = form.querySelector('[data-pa-amount]'), paid = form.querySelector('[data-pa-paid]');
    const nameEl = form.querySelector('[data-pa-client-name]'), paidLabel = form.querySelector('[data-pa-paid-label]'), hint = form.querySelector('[data-pa-paid-hint]');
    const payBy = form.querySelector('[data-pa-payby]'), out = form.querySelector('[data-pa-balance]');
    const rupees = n => '₹' + n.toLocaleString('en-IN', {maximumFractionDigits: 2});
    const name = () => client.tagName === 'SELECT' ? (client.value ? client.options[client.selectedIndex].text : 'Client') : (client.dataset.name || 'Client');
    const update = () => {
        const who = name(), us = form.querySelector('[data-pa-payer][value=company]').checked;
        const total = parseFloat(amount.value) || 0, typed = paid.value.trim();
        const got = typed === '' ? (us ? 0 : total) : Math.max(0, parseFloat(typed) || 0);
        const balance = Math.max(0, Math.round((total - got) * 100) / 100);
        nameEl.textContent = who;
        if (paid.type !== 'hidden') { paid.placeholder = us ? '0' : (total ? String(total) : 'Full amount'); paidLabel.textContent = us ? 'How much has ' + who + ' paid back to us? (₹)' : 'How much did ' + who + ' pay? (₹)'; hint.textContent = us ? 'Leave empty if the client has not paid us yet.' : 'Leave empty if the client paid the full amount.'; }
        payBy.hidden = !(total > 0 && balance > 0);
        out.className = 'pa-balance' + (total > 0 ? (balance > 0 ? ' is-pending' : ' is-done') : '');
        out.textContent = !total ? '' : got > total ? 'Paid amount is more than the ad amount.'
            : balance <= 0 ? '✓ Payment done — ' + who + ' paid the full ' + rupees(total) + '.'
            : (us && got === 0 ? '⏳ Bhavi Creations pays ' + rupees(total) + ' · pending with ' + who + '.' : '⏳ ' + who + ' paid ' + rupees(got) + ' · balance ' + rupees(balance) + ' pending with ' + who + '.');
    };
    form.addEventListener('input', update); form.addEventListener('change', update);
    update();
})();
(() => {
    // Plan a month: show the chosen client's name on "Paid by".
    const form = document.querySelector('[data-pa-plan]');
    if (!form) return;
    const client = form.querySelector('[data-pa-plan-client]'), nameEl = form.querySelector('[data-pa-plan-name]');
    const update = () => { nameEl.textContent = client.tagName === 'SELECT' ? (client.value ? client.options[client.selectedIndex].text : 'Client') : (client.dataset.name || 'Client'); };
    client.addEventListener('change', update); update();
})();
</script>
<?php page_end(); ?>
