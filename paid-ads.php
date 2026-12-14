<?php
// Managing Director: paid ads of each client — add every ad (date, reel / poster, amount, who paid, results),
// mark client payments done, and send the month's paid ads report to the client for their feedback.
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/paid-ad-schedule.php';
require_once __DIR__ . '/includes/paid-ads-report.php';
$user = require_roles(['admin', 'manager']);
$canSendReport = $user['role'] === 'admin' && empty($user['real_role']);
$clientId = (int) ($_GET['client_id'] ?? $_POST['client_id'] ?? 0);
$client = $clientId ? one('SELECT * FROM clients WHERE id=? AND deleted_at IS NULL', [$clientId]) : null;
if ($clientId && !$client) fail(404, 'Client not found.');
$editId = (int) ($_GET['edit'] ?? 0);
$record = $editId && $client ? one('SELECT * FROM client_paid_ads WHERE id=? AND client_id=? AND deleted_at IS NULL', [$editId, $clientId]) : null;
if ($editId && !$record) fail(404, 'Paid ad not found.');
$slotId = (int) ($record['schedule_id'] ?? $_GET['schedule_id'] ?? $_POST['schedule_id'] ?? 0);
$slot = $slotId && $client ? paid_ad_schedule_slot($slotId, $clientId) : null;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $slotId && (!$slot || (!$record && $slot['ad_id']))) fail(404, 'Scheduled ad is unavailable.');
$requestedTab = $_GET['tab'] ?? $_POST['tab'] ?? null;
$tab = in_array($requestedTab, ['month', 'advance', 'amount', 'report'], true) ? $requestedTab : 'month';
$requestedMonth = $_POST['month'] ?? $_GET['month'] ?? null;
$sendingReport = ($_POST['action'] ?? '') === 'send_report';
if (($sendingReport || ($tab === 'report' && $requestedMonth !== null))
    && (!is_string($requestedMonth) || !preg_match('/^[1-9]\d{3}-(?:0[1-9]|1[0-2])$/D', $requestedMonth))) {
    fail(400, 'Choose a valid report month.');
}
$month = paid_ads_month(is_string($requestedMonth) ? $requestedMonth : null);
$sentReportRequested = $tab === 'report' && ($_GET['view'] ?? '') === 'sent';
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
            $detailBlocks = paid_ad_details_input();
            $newFile = paid_ad_store_creative();
            $detailBlocks = paid_ad_details_store_files($detailBlocks);
            $newDetailFiles = array_filter(array_map(static fn($b) => $b['stored'][0] ?? null, $detailBlocks));
            $oldFile = null;
            db()->beginTransaction();
            if ($ad) {
                $ad = one('SELECT * FROM client_paid_ads WHERE id=? AND client_id=? AND deleted_at IS NULL FOR UPDATE', [$adId, $clientId]);
                if (!$ad) throw new InvalidArgumentException('This paid ad is no longer available.');
            }
            $scheduled = (int) ($ad ? $ad['schedule_id'] : $slotId);
            if ($scheduled) {
                $plannedAd = paid_ad_schedule_slot($scheduled, $clientId, true);
                if (!$plannedAd || (!$ad && $plannedAd['ad_id'])) throw new InvalidArgumentException('This scheduled ad has already been recorded or removed.');
                if (substr($data['ad_date'], 0, 7) !== substr($plannedAd['plan_month'], 0, 7)) throw new InvalidArgumentException('Choose an ad date in the month of the schedule.');
                $data['paid_by'] = $plannedAd['paid_by'];
                $data['client_paid_amount'] = '0.00';
                $data['payment_status'] = 'pending';
                $data['pay_by_date'] = null;
            }
            $hasPayments = $ad && count_value('SELECT COUNT(*) FROM client_ad_payments WHERE ad_id=?', [$adId]) > 0;
            if ($hasPayments) {
                if (money_cents($data['amount']) < money_cents($ad['client_paid_amount'])) throw new InvalidArgumentException('The amount cannot be less than what the client already paid (' . rupees_label($ad['client_paid_amount']) . ').');
                $data['client_paid_amount'] = $ad['client_paid_amount'];
            }
            if ($ad) {
                if ($data['creative_link'] === null) $data['shared_creative_link'] = null;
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
                $data['schedule_id'] = $scheduled ?: null;
                query('INSERT INTO client_paid_ads (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')', array_values($data));
                $savedId = (int) db()->lastInsertId();
            }
            if (!$scheduled && !$hasPayments && money_cents($data['client_paid_amount']) > 0) {
                $paidOn = !empty($_POST['initial_paid_date']) ? date_input('initial_paid_date') : min($data['ad_date'], today());
                if ($paidOn > today()) throw new InvalidArgumentException('The payment date must be today or earlier.');
                paid_ad_add_payment(['id' => $savedId, 'client_id' => $clientId], $paidOn, $data['client_paid_amount'], '', paid_ad_payment_mode());
            } elseif (!$scheduled) {
                paid_ad_refresh($savedId);
            }
            $releaseFiles = paid_ad_details_save('ad', [$savedId], $clientId, $detailBlocks);
            db()->commit();
            paid_ad_delete_file($oldFile);
            $newDetailFiles = [];
            foreach ($releaseFiles as $path) paid_ad_detail_release_file($path);
            $newFile = null;
            $saved = one('SELECT * FROM client_paid_ads WHERE id=?', [$savedId]);
            $when = date('d M Y', strtotime($data['ad_date']));
            $paymentStatus = $scheduled ? 'Recorded under the monthly budget.' : (paid_ad_balance($saved) > 0 ? rupees_label(paid_ad_balance($saved) / 100) . ' is pending with ' . $client['client_name'] . '.' : 'Payment done.');
            flash(($ad ? 'Paid ad updated' : 'Paid ad added') . ' for ' . $when . '. ' . $paymentStatus);
            if ($tab === 'report') redirect('paid-ads.php?tab=report&client_id=' . $clientId . '&month=' . substr($data['ad_date'], 0, 7) . '#monthly-report');
            redirect($adUrl($data['ad_date'], '#ad-' . $savedId));
        } elseif ($action === 'delete_ad' && $ad) {
            query('UPDATE client_paid_ads SET deleted_at=NOW(),schedule_id=NULL WHERE id=? AND client_id=?', [$adId, $clientId]);
            paid_ad_delete_file($ad['creative_path']);
            foreach (paid_ad_details_delete('ad', $adId) as $path) paid_ad_detail_release_file($path);
            flash('Paid ad deleted.');
            redirect($back('#ads'));
        } elseif ($action === 'mark_paid' && $ad) {
            // The whole balance came today: saved as one payment (the client sees it after Send).
            $balance = paid_ad_balance($ad);
            if ($balance <= 0) throw new InvalidArgumentException('Nothing is pending for this ad.');
            db()->beginTransaction();
            paid_ad_add_payment($ad, today(), decimal_money($balance), 'Full balance');
            db()->commit();
            flash(rupees_label($balance / 100) . ' saved as paid today.');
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
            paid_ad_add_payment($ad, $date, $got, client_text_value($_POST['received_note'] ?? '', 500, 'Note'), paid_ad_payment_mode());
            db()->commit();
            $left = $balance - money_cents($got);
            flash(rupees_label($got) . ' paid on ' . date('d M Y', strtotime($date)) . ' saved. ' . ($left > 0 ? 'Balance ' . rupees_label($left / 100) . ' still pending.' : 'Payment done.'));
            redirect($back('#ads'));
        } elseif ($action === 'delete_payment' && $ad) {
            db()->beginTransaction();
            $deleted = query('DELETE FROM client_ad_payments WHERE id=? AND ad_id=? AND client_id=?', [(int) ($_POST['payment_id'] ?? 0), $adId, $clientId])->rowCount();
            paid_ad_refresh($adId);
            db()->commit();
            if (!$deleted) throw new InvalidArgumentException('This payment is no longer available.');
            flash('Payment deleted.');
            redirect($back('#ads'));
        } elseif ($action === 'send_ad_link' && $ad) {
            db()->beginTransaction();
            $ad = one('SELECT * FROM client_paid_ads WHERE id=? AND client_id=? AND deleted_at IS NULL FOR UPDATE', [$adId, $clientId]);
            if (empty($ad['creative_link'])) throw new InvalidArgumentException('Save a reel or poster link to include in the report.');
            query('UPDATE client_paid_ads SET shared_creative_link=creative_link WHERE id=?', [$adId]);
            db()->commit();
            flash('Ad link ready for the next report sent for ' . date('F Y', strtotime($ad['ad_date'])) . '.');
            redirect($back('#ad-' . $adId));
        } elseif ($action === 'save_fund') {
            $fund = ad_fund_input();
            query('INSERT INTO client_ad_funds (client_id,fund_date,given_by,amount,payment_mode,note,created_by) VALUES (?,?,?,?,?,?,?)',
                [$clientId, $fund['fund_date'], $fund['given_by'], $fund['amount'], $fund['payment_mode'], $fund['note'], $user['id']]);
            flash(($fund['given_by'] === 'client' ? 'Client payment' : 'Amount from Bhavi Creations') . ' saved: ' . rupees_label($fund['amount']) . '.');
            redirect($back('#payments'));
        } elseif ($action === 'delete_fund') {
            $fundId = (int) ($_POST['fund_id'] ?? 0);
            db()->beginTransaction();
            $receipt = one('SELECT id,plan_id FROM client_ad_dues WHERE received_fund_id=? AND client_id=? FOR UPDATE', [$fundId, $clientId]);
            if (!empty($receipt['plan_id'])) throw new InvalidArgumentException('Undo this payment from the monthly schedule.');
            query('UPDATE client_ad_funds SET deleted_at=NOW() WHERE id=? AND client_id=? AND deleted_at IS NULL', [$fundId, $clientId]);
            if ($receipt) query("UPDATE client_ad_dues SET status='upcoming',received_at=NULL,received_fund_id=NULL WHERE id=?", [$receipt['id']]);
            db()->commit();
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
            flash('Next payment added: ' . rupees_label($dueAmount) . ' on ' . date('d M Y', strtotime($dueDate)) . '.');
            redirect($back('#next-payment'));
        } elseif ($action === 'receive_due') {
            db()->beginTransaction();
            $due = one("SELECT * FROM client_ad_dues WHERE id=? AND client_id=? AND deleted_at IS NULL AND status='upcoming' FOR UPDATE", [(int) ($_POST['due_id'] ?? 0), $clientId]);
            if (!$due) throw new InvalidArgumentException('This next payment is no longer pending.');
            $paidOn = !empty($_POST['received_date']) ? date_input('received_date') : today();
            $mode = paid_ad_payment_mode();
            if ($paidOn > today()) throw new InvalidArgumentException('The payment date must be today or earlier.');
            if ($due['plan_id'] && $mode === '') throw new InvalidArgumentException('Choose how the client paid this installment.');
            query("INSERT INTO client_ad_funds (client_id,fund_date,given_by,amount,payment_mode,note,created_by) VALUES (?,?,'client',?,?,?,?)", [$clientId, $paidOn, $due['amount'], $mode, $due['note'], $user['id']]);
            $fundId = (int) db()->lastInsertId();
            query("UPDATE client_ad_dues SET status='received',received_at=NOW(),received_fund_id=? WHERE id=?", [$fundId, $due['id']]);
            db()->commit();
            flash(rupees_label($due['amount']) . ' received on ' . date('j F Y', strtotime($paidOn)) . '.');
            redirect($back($due['plan_id'] ? '#schedule' : '#amount'));
        } elseif ($action === 'undo_due_receipt') {
            db()->beginTransaction();
            $due = one("SELECT id,received_fund_id FROM client_ad_dues WHERE id=? AND client_id=? AND plan_id IS NOT NULL AND deleted_at IS NULL AND status='received' FOR UPDATE", [(int) ($_POST['due_id'] ?? 0), $clientId]);
            if (!$due || !$due['received_fund_id']) throw new InvalidArgumentException('This payment receipt is unavailable.');
            query('UPDATE client_ad_funds SET deleted_at=NOW() WHERE id=? AND client_id=?', [$due['received_fund_id'], $clientId]);
            query("UPDATE client_ad_dues SET status='upcoming',received_at=NULL,received_fund_id=NULL WHERE id=?", [$due['id']]);
            db()->commit();
            flash('Payment receipt removed. The installment is pending again.');
            redirect($back('#schedule'));
        } elseif ($action === 'delete_due') {
            query('UPDATE client_ad_dues SET deleted_at=NOW() WHERE id=? AND client_id=? AND deleted_at IS NULL AND plan_id IS NULL', [(int) ($_POST['due_id'] ?? 0), $clientId]);
            flash('Next payment deleted.');
            redirect($back('#next-payment'));
        } elseif ($action === 'save_schedule') {
            db()->beginTransaction();
            paid_ad_schedule_save($clientId, $month, (int) $user['id']);
            db()->commit();
            flash('Paid ads budget, payment schedule and ad dates saved for ' . $month->format('F Y') . '.');
            redirect('paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=month#schedule');
        } elseif ($action === 'save_plan') {
            // Plan the month(s) in advance: one row per month (saving again updates that month).
            $plan = paid_ad_plan_input();
            $detailBlocks = paid_ad_details_store_files(paid_ad_details_input());
            $newDetailFiles = array_filter(array_map(static fn($b) => $b['stored'][0] ?? null, $detailBlocks));
            db()->beginTransaction();
            foreach ($plan['months'] as $m) {
                $existingPlan = one('SELECT schedule_version FROM client_ad_month_plans WHERE client_id=? AND plan_month=? FOR UPDATE', [$clientId, $m]);
                if (!empty($existingPlan['schedule_version'])) throw new InvalidArgumentException('Open Edit schedule to change the budget or dates for ' . date('F Y', strtotime($m)) . '.');
                query('INSERT INTO client_ad_month_plans (client_id,plan_month,budget,ad_count,paid_by,pay_by_date,note,created_by) VALUES (?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE budget=VALUES(budget),ad_count=VALUES(ad_count),paid_by=VALUES(paid_by),pay_by_date=VALUES(pay_by_date),note=VALUES(note)',
                    [$clientId, $m, $plan['budget'], $plan['ad_count'], $plan['paid_by'], $plan['pay_by_date'], $plan['note'], $user['id']]);
            }
            $planIds = array_column(rows('SELECT id FROM client_ad_month_plans WHERE client_id=? AND plan_month IN (' . implode(',', array_fill(0, count($plan['months']), '?')) . ')', [$clientId, ...$plan['months']]), 'id');
            $releaseFiles = paid_ad_details_save('plan', $planIds, $clientId, $detailBlocks);
            db()->commit();
            $newDetailFiles = [];
            foreach ($releaseFiles as $path) paid_ad_detail_release_file($path);
            $firstLabel = date('F Y', strtotime($plan['months'][0]));
            $range = count($plan['months']) > 1 ? $firstLabel . ' – ' . date('F Y', strtotime(end($plan['months']))) : $firstLabel;
            flash('Paid ads planned for ' . $range . ': ' . rupees_label($plan['budget']) . ' a month.');
            redirect('paid-ads.php?client_id=' . $clientId . '&month=' . substr($plan['months'][0], 0, 7) . ($plan['months'][0] >= $nextMonthFirst ? '&tab=advance#plans' : '&tab=month'));
        } elseif ($action === 'delete_plan') {
            $planId = (int) ($_POST['plan_id'] ?? 0);
            db()->beginTransaction();
            $existingPlan = one('SELECT id FROM client_ad_month_plans WHERE id=? AND client_id=? FOR UPDATE', [$planId, $clientId]);
            if (!$existingPlan) throw new InvalidArgumentException('This plan is no longer available.');
            if (one('SELECT a.id FROM client_paid_ads a JOIN client_ad_schedule s ON s.id=a.schedule_id WHERE s.plan_id=? AND a.deleted_at IS NULL LIMIT 1 FOR UPDATE', [$planId])
                || one("SELECT id FROM client_ad_dues WHERE plan_id=? AND status='received' AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$planId])) {
                throw new InvalidArgumentException('This schedule contains recorded ads or payments. Open Edit schedule to update its upcoming dates.');
            }
            query('UPDATE client_ad_dues SET deleted_at=NOW() WHERE plan_id=? AND deleted_at IS NULL', [$planId]);
            $releaseFiles = paid_ad_details_delete('plan', $planId);
            query('DELETE FROM client_ad_month_plans WHERE id=? AND client_id=?', [$planId, $clientId]);
            db()->commit();
            foreach ($releaseFiles as $path) paid_ad_detail_release_file($path);
            flash('Monthly plan deleted. Ads already added are kept.');
            redirect($back('#plans'));
        } elseif ($action === 'send_report') {
            if (!$canSendReport) fail(403, 'The Managing Director sends monthly paid ads reports.');
            db()->beginTransaction();
            report_feedback_send($client, $month, 'paid_ads', client_text_value($_POST['md_note'] ?? '', 1000, 'Message'));
            paid_ads_share_payments($clientId, $month);
            $snapshot = paid_ads_report_snapshot(db(), $clientId, $month);
            query("UPDATE client_report_feedback SET paid_ads_snapshot=? WHERE client_id=? AND report_month=? AND report_kind='paid_ads'", [$snapshot, $clientId, $month->format('Y-m-d')]);
            db()->commit();
            flash('Monthly paid ads report for ' . $month->format('F Y') . ' sent to ' . $client['client_name'] . '.');
            redirect('paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=report&view=sent#monthly-report');
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        if ($newFile) paid_ad_delete_file($newFile[0]);
        foreach ($newDetailFiles ?? [] as $path) paid_ad_delete_file($path);
        $error = mutation_error($e);
    }
}

$clients = rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL ORDER BY client_name');
$prev = $month->modify('-1 month'); $next = $month->modify('+1 month');
$adError = $error && ($_POST['action'] ?? '') === 'save_ad';
// Add / edit form values: after a failed save the posted values, else the ad being edited.
$v = static fn(string $key, string $fallback = '') => $adError && is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : (string) ($record[$key] ?? $fallback);
$paidBy = $v('paid_by', $slot['paid_by'] ?? 'client');
$clientName = $client['client_name'] ?? '';
$monthUrl = static fn(int $id) => 'paid-ads.php?client_id=' . $id . '&month=%s#ads';
$plan = $client ? paid_ads_plan($clientId, $month) : null;
$planError = $error && ($_POST['action'] ?? '') === 'save_plan';
$planRecord = $client && !empty($_GET['plan_edit']) ? $plan : null;
$scheduleError = $error && ($_POST['action'] ?? '') === 'save_schedule';
// Plan form values: after a failed save the posted values, else the plan being edited.
$pv = static fn(string $key, string $fallback = '') => $planError && is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : $fallback;
// Which form is open: only that form's fields show (no lists). Editing or a failed save keeps it open.
$requestedForm = in_array($_GET['form'] ?? '', ['ad', 'plan', 'schedule'], true) ? $_GET['form'] : '';
$formMode = match (true) {
    (bool) ($record || $adError || $slot) => 'ad',
    (bool) ($scheduleError || !empty($planRecord['schedule_version'])) => 'schedule',
    (bool) ($planRecord || $planError) => 'plan',
    default => $requestedForm,
};
$formUrl = static fn(string $form) => 'paid-ads.php?' . ($clientId ? 'client_id=' . $clientId . '&' : '') . 'month=' . $month->format('Y-m') . '&tab=' . ($form === 'plan' ? 'advance' : ($tab === 'advance' ? 'advance' : 'month')) . '&form=' . $form . '#' . $form . '-form';
$closeUrl = ($clientId ? 'paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=' . $tab : 'paid-ads.php?month=' . $month->format('Y-m'));
$reportUrl = static fn(int $id = 0) => 'paid-ads.php?tab=report&month=' . $month->format('Y-m') . ($id ? '&client_id=' . $id : '');
$pickerContext = $tab === 'report' ? '&tab=report' . ($sentReportRequested ? '&view=sent' : '') : ($formMode === 'schedule' ? '&form=schedule' : '');
$planMonthDefault = $planRecord ? $month->format('Y-m') : ($month->format('Y-m') <= date('Y-m') ? date('Y-m', strtotime('first day of next month')) : $month->format('Y-m'));
page_start('Paid ads', 'paid-ads.php');
error_message($error);
?>
<div class="pa-page">
<header class="pa-head">
    <div><h1>Paid ads</h1><p class="help">Manage each client's ads, payments and monthly reports.</p>
        <div class="pa-head-actions"><a class="button <?= $formMode === 'ad' ? 'primary is-open' : ($formMode ? 'secondary' : 'primary') ?>" href="<?= h($formUrl('ad')) ?>"<?= $formMode === 'ad' ? ' aria-current="true"' : '' ?>><?= icon('plus') ?> Add paid ad</a><a class="button <?= $formMode === 'plan' ? 'primary is-open' : 'secondary' ?>" href="<?= h($formUrl('plan')) ?>"<?= $formMode === 'plan' ? ' aria-current="true"' : '' ?>><?= icon('calendar') ?> Plan ahead</a><?php if (!$formMode && $tab !== 'report'): ?><a class="button secondary" href="<?= h($reportUrl($clientId)) ?>"><?= icon('document') ?> Paid Ads Reports</a><?php endif; ?></div>
    </div>
    <form method="get" action="paid-ads.php" class="pa-pick">
        <label><span>Client</span><select name="client_id"<?= $tab === 'report' ? '' : ' onchange="this.form.submit()"' ?>><option value="">All clients (overview)</option><?= options($clients, 'client_name', $clientId) ?></select></label>
        <?php if ($tab === 'report'): ?>
            <input type="hidden" name="tab" value="report">
            <?php if ($sentReportRequested): ?><input type="hidden" name="view" value="sent"><?php endif; ?>
        <?php else: ?><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>"><?php endif; ?>
        <?php if ($formMode === 'schedule'): ?><input type="hidden" name="form" value="schedule"><?php endif; ?>
        <nav class="pa-month" aria-label="Choose month">
            <a href="?client_id=<?= $clientId ?: '' ?>&amp;month=<?= $prev->format('Y-m') ?><?= h($pickerContext) ?>" aria-label="Previous month">‹</a>
            <?php if ($tab === 'report'): ?><input class="pa-report-month-input" type="month" name="month" aria-label="Report month" value="<?= h($month->format('Y-m')) ?>" placeholder="YYYY-MM" pattern="[1-9][0-9]{3}-(0[1-9]|1[0-2])" required>
            <?php else: ?><strong><?= h($month->format('F Y')) ?></strong><?php endif; ?>
            <a href="?client_id=<?= $clientId ?: '' ?>&amp;month=<?= $next->format('Y-m') ?><?= h($pickerContext) ?>" aria-label="Next month">›</a>
        </nav>
        <?php if ($tab === 'report'): ?><button class="secondary" type="submit">View month</button>
        <?php else: ?><noscript><button class="secondary">Open</button></noscript><?php endif; ?>
    </form>
</header>

<?php if ($client && !$formMode):
    $hidden = static fn(int $id = 0) => csrf_field() . '<input type="hidden" name="client_id" value="' . $clientId . '"><input type="hidden" name="month" value="' . h($month->format('Y-m')) . '"><input type="hidden" name="tab" value="' . h($tab) . '">' . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');
    $advanceAds = paid_ads_attach_details(paid_ads_advance_rows($clientId));
    $plansAhead = array_values(array_filter(paid_ads_plans_ahead($clientId), static fn($p) => $p['plan_month'] >= $nextMonthFirst));
    $tabUrl = static fn(string $t) => 'paid-ads.php?client_id=' . $clientId . '&month=' . $month->format('Y-m') . '&tab=' . $t;
    $isThisMonth = $month->format('Y-m') === date('Y-m');
?>
    <h2 class="pa-client-name pa-client-title"><?= h($clientName) ?></h2>
    <nav class="pa-tabs" aria-label="Paid ads view">
        <a class="pa-tab<?= $tab === 'month' ? ' is-active' : '' ?>" href="<?= h($tabUrl('month')) ?>"<?= $tab === 'month' ? ' aria-current="page"' : '' ?>>📆 <?= $isThisMonth ? 'This month' : 'Month' ?> <small><?= h($month->format('F Y')) ?></small></a>
        <a class="pa-tab<?= $tab === 'advance' ? ' is-active' : '' ?>" href="<?= h($tabUrl('advance')) ?>"<?= $tab === 'advance' ? ' aria-current="page"' : '' ?>>⏩ Advance <small>next months</small><?php if (count($advanceAds) + count($plansAhead)): ?><span class="pa-tab-count"><?= count($advanceAds) + count($plansAhead) ?></span><?php endif; ?></a>
        <a class="pa-tab<?= $tab === 'amount' ? ' is-active' : '' ?>" href="<?= h($tabUrl('amount')) ?>"<?= $tab === 'amount' ? ' aria-current="page"' : '' ?>>💰 Package amount <small>optional</small></a>
        <a class="pa-tab pa-tab-report<?= $tab === 'report' ? ' is-active' : '' ?>" href="<?= h($tabUrl('report')) ?>"<?= $tab === 'report' ? ' aria-current="page"' : '' ?>><?= icon('document') ?> Monthly report</a>
    </nav>
    <?php if ($tab === 'month' || $tab === 'report'):
        $report = report_feedback_row($clientId, $month, 'paid_ads');
        $hasSentReport = !empty($report['paid_ads_snapshot']);
        $reportReady = paid_ads_report_ready($month);
        $activeClientLogin = !empty($client['user_id']) && $client['is_active'];
        $showSendButton = $canSendReport && $reportReady && $activeClientLogin;
    ?>
    <section class="panel pa-monthly-report" id="send-report" aria-labelledby="pa-report-title">
        <form method="post">
            <?= $hidden() ?><input type="hidden" name="action" value="send_report">
            <div class="pa-report-heading">
                <span class="pa-section-icon"><?= icon('document') ?></span>
                <div><h2 id="pa-report-title">Monthly report</h2><p><?= h($month->format('F Y')) ?> · <?= h($clientName) ?></p></div>
                <?php if ($tab === 'month' || $showSendButton): ?>
                    <div class="pa-report-actions">
                        <?php if ($tab === 'month'): ?><a class="button secondary" href="<?= h($reportUrl($clientId)) ?>#monthly-report">View report</a><?php endif; ?>
                        <?php if ($showSendButton): ?><button type="submit" class="primary"><?= icon('send') ?> <?= $hasSentReport ? 'Send again' : 'Send to client' ?></button><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php if (!$canSendReport): ?>
                <p class="pa-report-status">The Managing Director sends this report.</p>
            <?php elseif (!$reportReady): ?>
                <p class="pa-report-status">Ready to send on <?= h($month->format('j F Y')) ?>.</p>
            <?php elseif (!$activeClientLogin): ?>
                <p class="pa-report-status">An active client login is required.</p>
            <?php else: ?>
                <label class="pa-report-note"><span>Message to client <small>(optional)</small></span><input name="md_note" maxlength="1000" value="<?= h(is_string($_POST['md_note'] ?? null) ? $_POST['md_note'] : ($report['md_note'] ?? '')) ?>" placeholder="Add a note about this month's ads"></label>
            <?php endif; ?>
        </form>
        <?php if ($report): ?>
            <div class="pa-report-status"><?= report_feedback_badge($report) ?> <span>Sent <?= h(date('j M Y, g:i A', strtotime($report['sent_at']))) ?></span></div>
            <?php if ($report['feedback_note'] !== ''): ?><blockquote class="pa-send-quote">“<?= nl2br(h($report['feedback_note'])) ?>”</blockquote><?php endif; ?>
        <?php endif; ?>
    </section>
    <?php if ($tab === 'month'):
        $ads = paid_ads_attach_details(paid_ads_rows($clientId, $month));
        paid_ads_summary(paid_ads_totals($ads), $plan);
        if (!empty($plan['schedule_version'])): paid_ad_schedule_panel($plan, $clientId, true); ?>
        <?php elseif ($plan): ?><p class="pa-plan-note">📅 Planned for <?= h($month->format('F Y')) ?>: <strong><?= h(rupees_label($plan['budget_rupees'])) ?></strong><?= $plan['ad_count'] ? ' · ' . $plan['ad_count'] . ' ads' : '' ?> · paid by <?= $plan['paid_by'] === 'company' ? 'Bhavi Creations' : h($clientName) ?><?= $plan['pay_by_date'] ? ' · client pays on ' . h(date('d M Y', strtotime($plan['pay_by_date']))) : '' ?><?= $plan['note'] !== '' ? ' · ' . h($plan['note']) : '' ?> <a href="<?= h($back('') . '&plan_edit=1#plan-form') ?>">Edit plan</a></p><?php endif; ?>
    <?php endif; ?>
    <?php elseif ($tab === 'advance'): ?>
    <p class="help pa-tab-help">Paid ads and monthly plans added <strong>in advance</strong> — from <?= h(date('F Y', strtotime($nextMonthFirst))) ?> on. Add an ad with a next-month date, or plan a whole month below.</p>
    <?php endif; ?>
<?php endif; ?>

<?php if ($formMode === 'ad'):
    $recordDetails = $record ? (paid_ad_details_rows('ad', [$record['id']])[(int) $record['id']] ?? []) : [];
    $recordPays = $record ? (paid_ads_payments([$record])[(int) $record['id']] ?? []) : [];
    $formDate = $slot['scheduled_date'] ?? ($tab === 'advance' && $client ? $nextMonthFirst : ($month->format('Y-m') === date('Y-m') ? today() : $month->format('Y-m-d')));
?>
<section class="panel pa-form-panel pa-ad-form-panel" id="ad-form">
    <h2 class="pa-form-title"><?= icon($record ? 'edit' : 'plus') ?> <?= $record ? 'Edit paid ad' : ($slot ? 'Record scheduled ad' : 'Add paid ad') ?></h2>
    <form method="post" enctype="multipart/form-data" data-upload-progress class="pa-form" data-pa-form><?= csrf_field() ?>
        <input type="hidden" name="action" value="save_ad"><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>"><input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="id" value="<?= (int) ($record['id'] ?? 0) ?>">
        <?php if ($slot): ?><input type="hidden" name="schedule_id" value="<?= (int) $slot['id'] ?>"><?php endif; ?>
        <section class="pa-form-section" aria-labelledby="pa-ad-details">
            <h3 id="pa-ad-details"><span class="pa-section-icon"><?= icon('megaphone') ?></span> Ad details</h3>
            <div class="pa-form-grid">
                <?php if ($record || $slot): ?>
                    <input type="hidden" name="client_id" value="<?= $clientId ?>" data-pa-client data-name="<?= h($clientName) ?>">
                    <div class="pa-step-fixed"><span>Client</span><strong><?= h($clientName) ?></strong></div>
                <?php else: ?>
                    <label><span>Client *</span><select name="client_id" required data-pa-client><option value="">Choose client</option><?= options($clients, 'client_name', $clientId ?: null) ?></select></label>
                <?php endif; ?>
                <label><span>Start date *</span><input type="date" name="ad_date" required value="<?= h($v('ad_date', $formDate)) ?>"></label>
                <label><span>End / stop date <small>(optional)</small></span><input type="date" name="end_date" value="<?= h($v('end_date')) ?>"></label>
                <label><span>Platform</span><select name="platform"><?php foreach (CLIENT_AD_PLATFORMS as $k => $l): ?><option value="<?= h($k) ?>"<?= $v('platform', 'meta') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                <label><span>Creative type</span><select name="creative_type"><?php foreach (PAID_AD_CREATIVES as $k => $l): ?><option value="<?= h($k) ?>"<?= $v('creative_type', 'reel') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                <label><span>Ad name <small>(optional)</small></span><input name="title" maxlength="255" value="<?= h($v('title', $slot['title'] ?? '')) ?>" placeholder="e.g. Diwali offer reel"></label>
            </div>
        </section>
        <section class="pa-form-section" aria-labelledby="pa-ad-budget">
            <div class="pa-budget-heading"><h3 id="pa-ad-budget"><span class="pa-section-icon"><?= icon('money') ?></span> Budget and payment</h3>
                <?php if (!$record && !$slot): ?><a class="button secondary" data-pa-schedule-link href="<?= h($formUrl('schedule')) ?>"><?= icon('calendar') ?> Plan multiple ads</a><?php endif; ?>
            </div>
            <div class="pa-budget-grid">
                <label class="pa-ad-amount"><span>Ad spend (₹) *</span><input type="number" name="amount" min="0.01" max="9999999999.99" step="0.01" required value="<?= h($v('amount', (string) ($slot['amount'] ?? ''))) ?>" placeholder="e.g. 5000" data-pa-amount></label>
                <?php if ($slot): ?>
                    <p class="help">Payments are recorded against the monthly budget for <?= h(date('F Y', strtotime($slot['plan_month']))) ?>.</p>
                    <input type="hidden" name="paid_by" value="<?= h($slot['paid_by']) ?>">
                <?php else: ?>
                <fieldset class="pa-payer">
                    <legend>Who paid for the ad?</legend>
                    <label class="pa-radio"><input type="radio" name="paid_by" value="client"<?= $paidBy !== 'company' ? ' checked' : '' ?> data-pa-payer><span><strong data-pa-client-name><?= h($clientName ?: 'Client') ?></strong><small>Paid the platform directly</small></span></label>
                    <label class="pa-radio"><input type="radio" name="paid_by" value="company"<?= $paidBy === 'company' ? ' checked' : '' ?> data-pa-payer><span><strong>Bhavi Creations</strong><small>Client reimburses us</small></span></label>
                </fieldset>
                <?php endif; ?>
            </div>
            <?php if (!$slot): ?>
            <div class="pa-paybox">
                <?php if ($recordPays): ?>
                <div class="pa-paid-locked"><span data-pa-paid-label>Client paid so far</span><strong><?= h(rupees_label($record['client_paid_amount'])) ?></strong><input type="hidden" value="<?= h($record['client_paid_amount']) ?>" data-pa-paid><small>Use <b>Add payment</b> in the ads list to record another payment.</small></div>
                <?php else: ?>
                <label><span data-pa-paid-label>How much has the client paid? (₹)</span><input type="number" name="client_paid_amount" min="0" max="9999999999.99" step="0.01" value="<?= h($record || $adError ? $v('client_paid_amount') : '') ?>" data-pa-paid><small data-pa-paid-hint>Leave empty if the client paid the full amount.</small></label>
                <div class="pa-initial-payment" data-pa-initial-payment>
                    <label><span>Paid on</span><input type="date" name="initial_paid_date" value="<?= h($v('initial_paid_date', min($formDate, today()))) ?>" max="<?= h(today()) ?>"></label>
                    <?= paid_ad_payment_method_field($v('payment_mode')) ?>
                </div>
                <?php endif; ?>
                <label data-pa-payby><span>Balance due date <small>(optional)</small></span><input type="date" name="pay_by_date" value="<?= h($v('pay_by_date')) ?>"></label>
                <p class="pa-balance" data-pa-balance aria-live="polite"></p>
            </div>
            <?php endif; ?>
        </section>
        <?php $hasMore = $recordDetails || $record && ($record['creative_link'] || $record['reach'] || $record['clicks'] || $record['leads'] || isset($record['views']) || $record['creative_path'] || (string) $record['notes'] !== ''); ?>
        <details class="pa-more"<?= $hasMore || $adError ? ' open' : '' ?>>
            <summary><span class="pa-section-icon"><?= icon('image') ?></span><span>Creative and results <small>Add a reel or poster and its results</small></span></summary>
            <div class="pa-form-grid">
                <label class="pa-full"><span>Reel or poster link</span><input type="url" name="creative_link" maxlength="2048" placeholder="https://www.instagram.com/reel/…" value="<?= h($v('creative_link')) ?>"><small>Save the ad, then choose Include link in report.</small></label>
                <label><span>Reach</span><input type="number" name="reach" min="0" step="1" value="<?= h($v('reach') === '0' ? '' : $v('reach')) ?>" placeholder="0"></label>
                <label><span>Clicks</span><input type="number" name="clicks" min="0" step="1" value="<?= h($v('clicks') === '0' ? '' : $v('clicks')) ?>" placeholder="0"></label>
                <label><span>Leads</span><input type="number" name="leads" min="0" step="1" value="<?= h($v('leads') === '0' ? '' : $v('leads')) ?>" placeholder="0"></label>
                <label><span>Views <small>(optional)</small></span><input type="number" name="views" min="0" max="4000000000" step="1" value="<?= h($v('views')) ?>"></label>
                <label class="pa-wide"><span>Upload the reel / poster <small>(photo, video or PDF · up to 1 GB)</small></span><input type="file" name="creative" accept="image/*,video/*,.mkv,.pdf"></label>
                <?php if (!empty($record['creative_path'])): ?><div class="pa-wide pa-current"><?= paid_ad_preview($record) ?><span><?= h($record['creative_name']) ?><small>Choose a new file to replace it</small></span><label class="pa-check"><input type="checkbox" name="remove_creative" value="1"> Remove</label></div><?php endif; ?>
                <label class="pa-full"><span>Notes</span><textarea name="notes" rows="2" maxlength="2000" placeholder="e.g. Target: Hyderabad, 25–45 age, 5 days"><?= h($v('notes')) ?></textarea></label>
            </div>
            <?= paid_ad_details_editor($recordDetails, $adError) ?>
        </details>
        <div class="pa-form-actions"><button class="primary" type="submit"><?= icon('check') ?> <?= $record ? 'Save changes' : 'Save paid ad' ?></button> <a class="button secondary" href="<?= h($closeUrl . ($tab === 'report' ? '#monthly-report' : ($client ? '#ads' : ''))) ?>">Cancel</a></div>
    </form>
</section>
<?php endif; ?>

<?php if ($formMode === 'schedule'):
    $scheduleValue = static fn(string $key, string $fallback = '') => $scheduleError && is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : $fallback;
    $installments = $plan ? ad_dues_rows($clientId, (int) $plan['id']) : [];
    $slots = $plan ? paid_ad_schedule_rows((int) $plan['id']) : [];
    $editableInstallments = array_filter($installments, static fn($due) => $due['status'] === 'upcoming');
    $editableSlots = array_filter($slots, static fn($ad) => !$ad['ad_id']);
?>
<section class="panel pa-form-panel pa-ad-form-panel" id="schedule-form">
    <h2 class="pa-form-title"><?= icon('calendar') ?> Plan multiple paid ads</h2>
    <?php if (!$client): ?><p class="help">Choose a client above to enter their budget, installments and ad dates.</p>
    <?php else: ?>
    <p class="help"><?= h($clientName) ?> · <?= h($month->format('F Y')) ?></p>
    <form method="post" class="pa-form" data-pa-schedule-form>
        <?= csrf_field() ?><input type="hidden" name="action" value="save_schedule"><input type="hidden" name="client_id" value="<?= $clientId ?>"><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>"><input type="hidden" name="schedule_version" value="<?= h($scheduleValue('schedule_version', (string) ($plan['schedule_version'] ?? 0))) ?>">
        <section class="pa-form-section" aria-labelledby="pa-schedule-budget">
            <h3 id="pa-schedule-budget"><span class="pa-section-icon"><?= icon('money') ?></span> Budget and payment</h3>
            <div class="pa-form-grid">
                <label><span>Agreed monthly budget (₹) *</span><input type="number" name="schedule_budget" min="0.01" max="9999999999.99" step="0.01" required value="<?= h($scheduleValue('schedule_budget', (string) ($plan['budget_rupees'] ?? ''))) ?>" placeholder="10000"></label>
                <label><span>Who pays the ad platform?</span><select name="schedule_paid_by"><option value="client">Client</option><option value="company"<?= $scheduleValue('schedule_paid_by', $plan['paid_by'] ?? 'client') === 'company' ? ' selected' : '' ?>>Bhavi Creations</option></select></label>
                <label><span>Budget note <small>(optional)</small></span><input name="schedule_note" maxlength="500" value="<?= h($scheduleValue('schedule_note', $plan['note'] ?? '')) ?>"></label>
            </div>
            <div data-pa-schedule-list><h4>Client installments</h4>
                <?php $entries = $scheduleError && is_array($_POST['installments'] ?? null) ? $_POST['installments'] : $editableInstallments; ?>
                <div class="pa-schedule-inputs" data-pa-schedule-inputs><?php foreach (array_values($entries ?: [[]]) as $i => $entry) if (is_array($entry)) paid_ad_schedule_fields('installments', (string) $i, $entry); ?></div>
                <button type="button" class="button secondary" data-pa-schedule-add><?= icon('plus') ?> Add installment</button>
                <template><?php paid_ad_schedule_fields('installments', '__ROW__', []); ?></template>
            </div>
        </section>
        <section class="pa-form-section" aria-labelledby="pa-schedule-dates">
            <h3 id="pa-schedule-dates"><span class="pa-section-icon"><?= icon('calendar') ?></span> Ad dates</h3>
            <div data-pa-schedule-list>
                <?php $entries = $scheduleError && is_array($_POST['ad_dates'] ?? null) ? $_POST['ad_dates'] : $editableSlots; ?>
                <div class="pa-schedule-inputs" data-pa-schedule-inputs><?php foreach (array_values($entries ?: [[]]) as $i => $entry) if (is_array($entry)) paid_ad_schedule_fields('ad_dates', (string) $i, $entry); ?></div>
                <button type="button" class="button secondary" data-pa-schedule-add><?= icon('plus') ?> Add ad date</button>
                <template><?php paid_ad_schedule_fields('ad_dates', '__ROW__', []); ?></template>
            </div>
        </section>
        <div class="pa-form-actions"><button class="primary" type="submit"><?= icon('check') ?> Save schedule</button><a class="button secondary" href="paid-ads.php?client_id=<?= $clientId ?>&amp;month=<?= h($month->format('Y-m')) ?>#schedule">Cancel</a></div>
    </form>
    <?php endif; ?>
</section>
<?php if (!empty($plan['schedule_version'])): paid_ad_schedule_panel($plan, $clientId, true); endif; ?>
<?php endif; ?>

<?php if ($formMode === 'plan'): ?>
<section class="panel pa-form-panel pa-plan-panel" id="plan-form">
    <h2 class="pa-form-title">📅 <?= $planRecord ? 'Edit plan · ' . h($month->format('F Y')) : 'Plan a month in advance' ?></h2>
    <p class="help">Set a month's paid ads budget before the ads run. Track how much is planned, used and left.</p>
    <form method="post" enctype="multipart/form-data" data-upload-progress class="pa-form" data-pa-plan><?= csrf_field() ?>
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
        <?php $planDetails = $planRecord ? (paid_ad_details_rows('plan', [$planRecord['id']])[(int) $planRecord['id']] ?? []) : []; ?>
        <details class="pa-more"<?= $planDetails || $planError ? ' open' : '' ?>>
            <summary>More details <small>(optional) — platform, reach / clicks / leads, upload, notes · add as many as you need</small></summary>
            <?= paid_ad_details_editor($planDetails, $planError, true, 1) ?>
        </details>
        <div class="pa-form-actions"><button class="primary" type="submit"><?= icon('check') ?> <?= $planRecord ? 'Save plan' : 'Save monthly plan' ?></button> <a class="button secondary" href="<?= h($closeUrl . ($client ? '#plans' : '')) ?>">Cancel</a></div>
    </form>
</section>
<?php endif; ?>

<?php if (!$formMode): ?>
<?php if (!$client):
    $overview = rows("SELECT c.id,c.client_name,c.paid_ads,COUNT(a.id) AS ads,COALESCE(SUM(a.amount),0) AS spent,
            COALESCE(SUM(CASE WHEN a.payment_status='pending' AND a.schedule_id IS NULL THEN a.amount-a.client_paid_amount END),0) AS pending,
            COALESCE(SUM(a.reach),0) AS reach,COALESCE(SUM(a.clicks),0) AS clicks,COALESCE(SUM(a.leads),0) AS leads,
            f.feedback,f.sent_at,pl.budget AS plan_budget
        FROM clients c
        LEFT JOIN client_paid_ads a ON a.client_id=c.id AND a.deleted_at IS NULL AND a.ad_date>=? AND a.ad_date<?
        LEFT JOIN client_report_feedback f ON f.client_id=c.id AND f.report_month=? AND f.report_kind='paid_ads'
        LEFT JOIN client_ad_month_plans pl ON pl.client_id=c.id AND pl.plan_month=?
        WHERE c.deleted_at IS NULL GROUP BY c.id,c.client_name,c.paid_ads,f.feedback,f.sent_at,pl.budget ORDER BY ads DESC,c.client_name",
        [$month->format('Y-m-d'), $next->format('Y-m-d'), $month->format('Y-m-d'), $month->format('Y-m-d')]);
    $overview = array_values(array_filter($overview, static fn($r) => (int) $r['ads'] > 0 || $r['sent_at'] || $r['plan_budget'] !== null || count_value('SELECT (SELECT COUNT(*) FROM client_ad_accounts WHERE client_id=? AND total_amount>0)+(SELECT COUNT(*) FROM client_ad_funds WHERE client_id=? AND deleted_at IS NULL)', [$r['id'], $r['id']]) > 0));
    $allPending = rows("SELECT c.id,c.client_name,COUNT(*) AS ads,SUM(a.amount-a.client_paid_amount) AS amount,MIN(a.ad_date) AS since,MIN(a.pay_by_date) AS pay_by FROM client_paid_ads a JOIN clients c ON c.id=a.client_id
        WHERE a.deleted_at IS NULL AND c.deleted_at IS NULL AND a.payment_status='pending' AND a.schedule_id IS NULL GROUP BY c.id,c.client_name ORDER BY since");
?>
    <?php if ($tab === 'report'):
        $recentReports = rows("SELECT f.client_id,f.report_month,f.sent_at,c.client_name FROM client_report_feedback f
            JOIN clients c ON c.id=f.client_id AND c.deleted_at IS NULL
            WHERE f.report_kind='paid_ads' AND f.paid_ads_snapshot IS NOT NULL
            ORDER BY f.sent_at DESC,f.id DESC LIMIT 20");
    ?>
    <section class="panel" id="sent-reports">
        <h2>Recently sent Paid Ads Reports</h2>
        <?php if ($recentReports): ?>
            <ul class="pa-published-reports">
                <?php foreach ($recentReports as $sent): ?>
                    <li><a class="pa-strip" href="paid-ads.php?tab=report&amp;view=sent&amp;client_id=<?= (int) $sent['client_id'] ?>&amp;month=<?= h(substr($sent['report_month'], 0, 7)) ?>#monthly-report">
                        <span class="pa-strip-icon"><?= icon('document') ?></span><span><strong><?= h($sent['client_name']) ?> · <?= h(date('F Y', strtotime($sent['report_month']))) ?></strong><small>Sent <?= h(date('j M Y', strtotime($sent['sent_at']))) ?></small></span><em>Open report →</em>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?><p class="muted">Select a client and month to preview a report.</p><?php endif; ?>
    </section>
    <?php elseif ($allPending): ?>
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
            <td data-label="Report"><div class="pa-cell"><?= report_feedback_badge($o['sent_at'] ? $o : null) ?><a href="<?= h($reportUrl((int) $o['id']) . ($o['sent_at'] ? '&view=sent' : '')) ?>#monthly-report">View report</a></div></td>
            <td><a class="button secondary" href="?client_id=<?= (int) $o['id'] ?>&month=<?= h($month->format('Y-m')) ?>">Open</a></td>
        </tr><?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </section>
<?php elseif ($tab === 'report'):
    $showSent = $sentReportRequested && $hasSentReport;
    $reportData = $showSent
        ? json_decode($report['paid_ads_snapshot'], true, 512, JSON_THROW_ON_ERROR)
        : paid_ads_report_data(db(), $clientId, $month, preview: true);
    $reportAds = $reportData['ads'];
    $performance = paid_ads_totals($reportAds);
    $reportedOn = $showSent ? substr($report['sent_at'], 0, 10) : today();
    $metrics = [
        ['Total budget', rupees_label($reportData['budget'] / 100), 'is-main'],
        ['Ad spend', rupees_label($performance['spent'] / 100), ''],
        ['Paid amount', rupees_label($reportData['paid'] / 100), 'is-clear'],
        ['Pending amount', rupees_label($reportData['pending'] / 100), $reportData['pending'] ? 'is-pending' : 'is-clear'],
        ['Reach', number_format($performance['reach']), ''],
        ['Views', $performance['views'] === null ? '—' : number_format($performance['views']), ''],
        ['Clicks', number_format($performance['clicks']), ''],
        ['Leads', number_format($performance['leads']), 'is-leads'],
    ];
?>
    <section class="panel pa-report-preview" id="monthly-report" aria-labelledby="monthly-report-heading">
        <div class="pa-send-head">
            <div><h2 id="monthly-report-heading"><?= h($month->format('F Y')) ?> Paid Ads Report</h2><p class="help"><?= $showSent ? 'Sent ' . h(date('j M Y, g:i A', strtotime($report['sent_at']))) : 'Draft preview · ' . h($clientName) ?></p></div>
            <?php if ($hasSentReport): ?>
                <nav class="pa-report-versions" aria-label="Report version">
                    <a class="button <?= $showSent ? 'secondary' : 'primary' ?>" href="<?= h($reportUrl($clientId)) ?>#monthly-report"<?= $showSent ? '' : ' aria-current="page"' ?>>Draft preview</a>
                    <a class="button <?= $showSent ? 'primary' : 'secondary' ?>" href="<?= h($reportUrl($clientId) . '&view=sent') ?>#monthly-report"<?= $showSent ? ' aria-current="page"' : '' ?>>Sent report</a>
                </nav>
            <?php endif; ?>
        </div>
        <?php if ($showSent && $report['md_note'] !== ''): ?><p class="pa-send-quote"><?= nl2br(h($report['md_note'])) ?></p><?php endif; ?>
        <dl class="pa-report-metrics">
            <?php foreach ($metrics as [$label, $value, $class]): ?><div class="pa-card <?= $class ?>"><dt><?= h($label) ?></dt><dd><strong><?= h($value) ?></strong></dd></div><?php endforeach; ?>
        </dl>
        <h3>Ad performance</h3>
        <?php if (!$reportAds): ?>
            <p class="muted">Ads for this month will appear here when recorded.</p>
        <?php else: ?>
            <div class="table-scroll"><table class="pa-stack pa-report-ads">
                <thead><tr><th>Ad</th><th>Start date</th><th>Ad end date</th><th>Ad spend</th><th>Reach</th><th>Views</th><th>Clicks</th><th>Leads</th></tr></thead>
                <tbody>
                <?php foreach ($reportAds as $ad): $end = paid_ad_report_end($ad, $reportedOn); ?>
                    <tr>
                        <td data-label="Ad"><strong><?= h($ad['title'] ?: (PAID_AD_CREATIVES[$ad['creative_type']] ?? 'Paid ad')) ?></strong></td>
                        <td data-label="Start date"><time datetime="<?= h($ad['ad_date']) ?>"><?= h(date('j M Y', strtotime($ad['ad_date']))) ?></time></td>
                        <td data-label="Ad end date"><span class="pa-report-ad-date">
                            <?php if ($end['date']): ?>
                                <time datetime="<?= h($end['date']) ?>"><?= h(date('j M Y', strtotime($end['date']))) ?></time>
                                <?php if ($end['label'] !== 'Ad end date'): ?><small><?= h($end['label']) ?></small><?php endif; ?>
                            <?php else: ?>Date pending<?php endif; ?>
                            <?php if (!$showSent): ?><a href="<?= h($reportUrl($clientId) . '&edit=' . (int) $ad['id']) ?>#ad-form"><?= $end['date'] ? 'Edit dates' : 'Set end date' ?></a><?php endif; ?>
                        </span></td>
                        <td data-label="Ad spend"><?= h(rupees_label($ad['amount'])) ?></td>
                        <td data-label="Reach"><?= number_format((int) $ad['reach']) ?></td>
                        <td data-label="Views"><?= isset($ad['views']) ? number_format((int) $ad['views']) : '—' ?></td>
                        <td data-label="Clicks"><?= number_format((int) $ad['clicks']) ?></td>
                        <td data-label="Leads"><?= number_format((int) $ad['leads']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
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
        <h2>Ads · <?= h($month->format('F Y')) ?></h2>
        <?php if (!$ads): ?>
            <p class="muted">No paid ads for <?= h($month->format('F Y')) ?> yet. Use <strong>Add paid ad</strong> above, or ‹ › to see another month.</p>
        <?php else: paid_ads_staff_table($ads, $payments, $client, $hidden, 'paid-ads.php?client_id=' . $clientId . '&month=%s&tab=month&edit=%d#ad-form'); endif; ?>
    </section>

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
        <p class="help">Enter the amount and date the client promised. Use <strong>Record payment</strong> to save the actual date and method when it arrives.</p>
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
    if (!paid) return;
    const nameEl = form.querySelector('[data-pa-client-name]'), paidLabel = form.querySelector('[data-pa-paid-label]'), hint = form.querySelector('[data-pa-paid-hint]');
    const payBy = form.querySelector('[data-pa-payby]'), out = form.querySelector('[data-pa-balance]');
    const scheduleLink = form.querySelector('[data-pa-schedule-link]'), initialPayment = form.querySelector('[data-pa-initial-payment]');
    const rupees = n => '₹' + n.toLocaleString('en-IN', {maximumFractionDigits: 2});
    const name = () => client.tagName === 'SELECT' ? (client.value ? client.options[client.selectedIndex].text : 'Client') : (client.dataset.name || 'Client');
    const update = () => {
        const who = name(), us = form.querySelector('[data-pa-payer][value=company]').checked;
        const total = parseFloat(amount.value) || 0, typed = paid.value.trim();
        const got = typed === '' ? (us ? 0 : total) : Math.max(0, parseFloat(typed) || 0);
        const balance = Math.max(0, Math.round((total - got) * 100) / 100);
        nameEl.textContent = who;
        if (scheduleLink) {
            const url = new URL(scheduleLink.href);
            if (client.value) url.searchParams.set('client_id', client.value); else url.searchParams.delete('client_id');
            scheduleLink.href = url.href;
        }
        if (initialPayment) initialPayment.hidden = got <= 0;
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
document.querySelectorAll('[data-pa-schedule-list]').forEach(list => {
    const rows = list.querySelector('[data-pa-schedule-inputs]');
    const add = list.querySelector('[data-pa-schedule-add]');
    const template = list.querySelector('template');
    let next = rows.children.length;
    add.addEventListener('click', () => {
        if (rows.children.length >= <?= PAID_AD_SCHEDULE_LIMIT ?>) return;
        rows.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__ROW__', String(next++)));
        rows.lastElementChild.querySelector('input[type="date"]').focus();
    });
    rows.addEventListener('click', event => {
        const remove = event.target.closest('[data-pa-schedule-remove]');
        if (remove) remove.closest('[data-pa-schedule-row]').remove();
    });
});
(() => {
    // Plan a month: show the chosen client's name on "Paid by".
    const form = document.querySelector('[data-pa-plan]');
    if (!form) return;
    const client = form.querySelector('[data-pa-plan-client]'), nameEl = form.querySelector('[data-pa-plan-name]');
    const update = () => { nameEl.textContent = client.tagName === 'SELECT' ? (client.value ? client.options[client.selectedIndex].text : 'Client') : (client.dataset.name || 'Client'); };
    client.addEventListener('change', update); update();
})();
(() => {
    // "More details": add as many blocks as needed, remove one, keep the numbers in order.
    document.querySelectorAll('[data-pa-add-detail]').forEach(button => {
        const list = button.previousElementSibling, template = button.nextElementSibling;
        if (!list || !template) return;
        const offset = parseInt(list.dataset.offset || '2', 10);
        const renumber = () => [...list.querySelectorAll('[data-pa-detail]')].filter(b => !b.hidden).forEach((b, i) => { const no = b.querySelector('[data-pa-detail-no]'); if (no) no.textContent = String(offset + i); });
        button.addEventListener('click', () => {
            const key = parseInt(button.dataset.next || '0', 10);
            button.dataset.next = String(key + 1);
            list.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__KEY__', String(key)));
            renumber();
            const added = list.lastElementChild; added.scrollIntoView({block: 'nearest', behavior: 'smooth'});
            added.querySelector('select, input:not([type=hidden])')?.focus();
        });
        list.addEventListener('click', event => {
            const remove = event.target.closest('[data-pa-detail-remove]');
            if (!remove) return;
            const block = remove.closest('[data-pa-detail]'), flag = block.querySelector('[data-pa-detail-removed]');
            if (flag) {
                // Saved block: hide it and send "remove" (only its id and the flag go with the form).
                flag.value = '1'; block.hidden = true;
                block.querySelectorAll('input, select, textarea').forEach(x => { if (x !== flag && !x.name.endsWith('[id]')) x.disabled = true; });
            } else block.remove();
            renumber();
        });
        renumber();
    });
})();
</script>
<?php page_end(); ?>
