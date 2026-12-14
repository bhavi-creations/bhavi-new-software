<?php
require_once __DIR__ . '/paid-ads.php';

const PAID_AD_SCHEDULE_LIMIT = 50;

function paid_ad_schedule_rows(int $planId): array
{
    return rows('SELECT s.*,a.id AS ad_id,a.ad_date FROM client_ad_schedule s LEFT JOIN client_paid_ads a ON a.schedule_id=s.id AND a.deleted_at IS NULL WHERE s.plan_id=? ORDER BY s.scheduled_date,s.id', [$planId]);
}

/** Get a slot through its owning client, including the payer for the eventual ad record. */
function paid_ad_schedule_slot(int $id, int $clientId, bool $lock = false): ?array
{
    return one('SELECT s.*,p.plan_month,p.paid_by,a.id AS ad_id FROM client_ad_schedule s JOIN client_ad_month_plans p ON p.id=s.plan_id
        LEFT JOIN client_paid_ads a ON a.schedule_id=s.id AND a.deleted_at IS NULL WHERE s.id=? AND p.client_id=?' . ($lock ? ' FOR UPDATE' : ''), [$id, $clientId]);
}

/** Persist explicitly edited rows. Omitted rows and locked entries stay on the schedule. */
function paid_ad_schedule_save(int $clientId, DateTimeImmutable $month, int $userId): void
{
    $budget = ad_money_input('schedule_budget', 'the monthly budget');
    $note = client_text_value($_POST['schedule_note'] ?? '', 500, 'Budget note');
    $payer = ($_POST['schedule_paid_by'] ?? '') === 'company' ? 'company' : 'client';
    $version = filter_var($_POST['schedule_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $planMonth = $month->format('Y-m-01');

    query('INSERT INTO client_ad_month_plans (client_id,plan_month,created_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=id', [$clientId, $planMonth, $userId]);
    $plan = one('SELECT id,schedule_version FROM client_ad_month_plans WHERE client_id=? AND plan_month=? FOR UPDATE', [$clientId, $planMonth]);
    if (!$plan || $version !== (int) $plan['schedule_version']) throw new InvalidArgumentException('This schedule changed. Reload the page to get the latest version.');
    $planId = (int) $plan['id'];

    foreach (['installments', 'ad_dates'] as $field) {
        $isPayment = $field === 'installments';
        $table = $isPayment ? 'client_ad_dues' : 'client_ad_schedule';
        $dateField = $isPayment ? 'due_date' : 'scheduled_date';
        $textField = $isPayment ? 'note' : 'title';
        $submitted = $_POST[$field] ?? [];
        if (!is_array($submitted) || count($submitted) > PAID_AD_SCHEDULE_LIMIT) throw new InvalidArgumentException('Enter up to ' . PAID_AD_SCHEDULE_LIMIT . ' rows in each list.');

        foreach ($submitted as $entry) {
            if (!is_array($entry)) throw new InvalidArgumentException('Enter valid schedule details.');
            $id = empty($entry['id']) ? 0 : positive_id($entry['id']);
            if ($id) {
                $existing = $isPayment
                    ? one("SELECT id FROM client_ad_dues WHERE id=? AND plan_id=? AND status='upcoming' AND deleted_at IS NULL FOR UPDATE", [$id, $planId])
                    : one('SELECT s.id FROM client_ad_schedule s LEFT JOIN client_paid_ads a ON a.schedule_id=s.id WHERE s.id=? AND s.plan_id=? AND a.id IS NULL FOR UPDATE', [$id, $planId]);
                if (!$existing) throw new InvalidArgumentException('A schedule row was received, recorded or removed. Reload the schedule to make changes.');
                if (!empty($entry['remove'])) {
                    if ($isPayment) query('UPDATE client_ad_dues SET deleted_at=NOW() WHERE id=?', [$id]);
                    else query('DELETE FROM client_ad_schedule WHERE id=?', [$id]);
                    continue;
                }
            }
            $text = client_text_value($entry[$textField] ?? '', $isPayment ? 500 : 255, $isPayment ? 'Installment note' : 'Ad name');
            $amount = client_amount_input($entry['amount'] ?? '', $isPayment ? 'the installment amount' : 'the planned ad spend');
            if (!$id && empty($entry[$dateField]) && $text === '' && $amount === null) continue;
            $date = date_input($dateField, $entry);
            if ($isPayment && ($amount === null || money_cents($amount) <= 0)) throw new InvalidArgumentException('Enter an amount for each installment.');
            if (!$isPayment && substr($date, 0, 7) !== $month->format('Y-m')) throw new InvalidArgumentException('Choose ad dates in ' . $month->format('F Y') . '.');
            if ($id) query("UPDATE $table SET $dateField=?,amount=?,$textField=? WHERE id=?", [$date, $amount, $text, $id]);
            elseif ($isPayment) query('INSERT INTO client_ad_dues (client_id,plan_id,due_date,amount,note,created_by) VALUES (?,?,?,?,?,?)', [$clientId, $planId, $date, $amount, $text, $userId]);
            else query('INSERT INTO client_ad_schedule (plan_id,scheduled_date,amount,title) VALUES (?,?,?,?)', [$planId, $date, $amount, $text]);
        }
    }

    $installments = one('SELECT COUNT(*) AS total_rows,COALESCE(SUM(amount),0) AS amount FROM client_ad_dues WHERE plan_id=? AND deleted_at IS NULL', [$planId]);
    $ads = one('SELECT COUNT(*) AS total_rows,COALESCE(SUM(amount),0) AS amount FROM client_ad_schedule WHERE plan_id=?', [$planId]);
    if (max((int) $installments['total_rows'], (int) $ads['total_rows']) > PAID_AD_SCHEDULE_LIMIT) throw new InvalidArgumentException('This schedule supports up to ' . PAID_AD_SCHEDULE_LIMIT . ' rows in each list.');
    if (money_cents((string) $installments['amount']) > money_cents($budget)) throw new InvalidArgumentException('The installments add up to more than the monthly budget.');
    if (money_cents((string) $ads['amount']) > money_cents($budget)) throw new InvalidArgumentException('The planned ad spend adds up to more than the monthly budget.');
    query('UPDATE client_ad_month_plans SET budget=?,ad_count=?,paid_by=?,note=?,schedule_version=schedule_version+1 WHERE id=?',
        [$budget, $ads['total_rows'], $payer, $note, $planId]);
}

/** Editable installment and ad-date rows. A stored row is removed only when its Remove box is checked. */
function paid_ad_schedule_fields(string $field, string $index, array $entry): void
{
    $isPayment = $field === 'installments';
    $date = $isPayment ? 'due_date' : 'scheduled_date';
    $text = $isPayment ? 'note' : 'title';
    $name = $field . '[' . $index . ']';
    $value = static fn(string $key) => h(is_scalar($entry[$key] ?? null) ? $entry[$key] : '');
    ?>
    <div class="pa-schedule-entry" data-pa-schedule-row>
        <?php if (!empty($entry['id'])): ?><input type="hidden" name="<?= $name ?>[id]" value="<?= (int) $entry['id'] ?>"><?php endif; ?>
        <label><span><?= $isPayment ? 'Promised payment date' : 'Ad date' ?></span><input type="date" name="<?= $name ?>[<?= $date ?>]" value="<?= $value($date) ?>"></label>
        <label><span><?= $isPayment ? 'Installment (₹)' : 'Planned spend (₹)' ?></span><input type="number" min="<?= $isPayment ? '0.01' : '0' ?>" max="9999999999.99" step="0.01" name="<?= $name ?>[amount]" value="<?= $value('amount') ?>" placeholder="2500"></label>
        <label><span><?= $isPayment ? 'Payment note' : 'Ad name' ?> <small>(optional)</small></span><input name="<?= $name ?>[<?= $text ?>]" maxlength="<?= $isPayment ? 500 : 255 ?>" value="<?= $value($text) ?>"></label>
        <?php if (!empty($entry['id'])): ?>
            <label class="pa-schedule-remove"><input type="checkbox" name="<?= $name ?>[remove]" value="1"<?= empty($entry['remove']) ? '' : ' checked' ?>> Remove</label>
        <?php else: ?><button type="button" class="icon-button" data-pa-schedule-remove aria-label="Remove row"><?= icon('delete') ?></button><?php endif; ?>
    </div>
    <?php
}

/** Monthly schedule with plan-level payments and a link to record or open each ad. */
function paid_ad_schedule_panel(array $plan, int $clientId, bool $staff, bool $showAds = true): void
{
    $month = substr($plan['plan_month'], 0, 7);
    $ads = $showAds ? paid_ad_schedule_rows((int) $plan['id']) : [];
    $dues = ad_dues_rows($clientId, (int) $plan['id']);
    $received = array_sum(array_map(static fn($due) => money_cents((string) ($due['received_amount'] ?? '0.00')), $dues));
    $spent = (int) one('SELECT COALESCE(SUM(ROUND(a.amount*100)),0) AS spent FROM client_paid_ads a JOIN client_ad_schedule s ON s.id=a.schedule_id WHERE s.plan_id=? AND a.deleted_at IS NULL', [$plan['id']])['spent'];
    $budget = (int) $plan['budget'];
    ?>
    <section class="panel pa-schedule-panel" id="schedule">
        <div class="pa-report-heading"><span class="pa-section-icon"><?= icon('calendar') ?></span><div><h2>Monthly budget and schedule</h2><p><?= h(date('F Y', strtotime($plan['plan_month']))) ?><?= $plan['note'] !== '' ? ' · ' . h($plan['note']) : '' ?></p></div>
        <?php if ($staff): ?><a class="button secondary" href="paid-ads.php?client_id=<?= $clientId ?>&amp;month=<?= h($month) ?>&amp;form=schedule#schedule-form"><?= icon('edit') ?> Edit schedule</a><?php endif; ?></div>
        <dl class="pa-schedule-totals"><div><dt>Agreed budget</dt><dd><?= h(rupees_label($budget / 100)) ?></dd></div><div><dt>Payments received</dt><dd><?= h(rupees_label($received / 100)) ?></dd></div><div><dt>Remaining to pay</dt><dd><?= h(rupees_label(max(0, $budget - $received) / 100)) ?></dd></div><div><dt>Ad spend recorded</dt><dd><?= h(rupees_label($spent / 100)) ?></dd></div></dl>
        <h3>Payment schedule</h3>
        <?php ad_dues_list($dues, $staff, $clientId, $month); ?>
        <?php if ($showAds): ?>
        <h3>Ad dates</h3>
        <?php if (!$ads): ?><p class="muted">No ad dates scheduled.</p><?php else: ?>
        <ul class="pa-scheduled-ads"><?php foreach ($ads as $ad): ?>
            <li><time datetime="<?= h($ad['scheduled_date']) ?>"><?= h(date('d M Y', strtotime($ad['scheduled_date']))) ?></time><span><?= h($ad['title'] ?: 'Paid ad') ?><?php if ($ad['amount'] !== null): ?><small><?= h(rupees_label($ad['amount'])) ?> planned</small><?php endif; ?></span>
                <?php if ($ad['ad_id']): ?><a href="#ad-<?= (int) $ad['ad_id'] ?>">View ad</a>
                <?php elseif ($staff): ?><a class="button secondary" href="paid-ads.php?client_id=<?= $clientId ?>&amp;month=<?= h($month) ?>&amp;form=ad&amp;schedule_id=<?= (int) $ad['id'] ?>#ad-form">Record ad</a>
                <?php else: ?><span class="pa-planned">Scheduled</span><?php endif; ?>
            </li>
        <?php endforeach; ?></ul><?php endif; endif; ?>
    </section>
    <?php
}
