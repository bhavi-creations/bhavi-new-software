<?php
// One clear month view for an employee (used by the employee and by the admin):
// salary for the login days, leave cuts, admin cuts / additions with reason, and a calendar
// where every date shows login, logout, worked hours and the amount for that day.
require_once __DIR__ . '/salary-calc.php';
require_once __DIR__ . '/office-timing.php';

function attendance_month_view(array $employee, array $calc, bool $isAdmin, bool $canEditDays, ?string $attendanceError): void
{
    $rate = $calc['rate'];
    $timing = employee_timing(one('SELECT shift_start,shift_end,shift_label,shift_slots,shift_hours,monthly_hours FROM employee_profiles WHERE user_id=?', [$employee['id']]) ?: []);
    $cuts = [];
    $adds = [];
    $pending = [];
    foreach ($calc['days'] as $day) {
        foreach ($day['reviews'] as $review) {
            $amount = money_cents((string) $review['amount']);
            if ($review['status'] === 'pending') $pending[] = $review;
            elseif ($review['status'] === 'approved' && $amount > 0) {
                $item = ['date' => $review['work_date'], 'paise' => $amount, 'reason' => $review['remark'], 'what' => $review['kind'] === 'overtime' ? 'Extra work' : 'Missed logout'];
                if ($review['kind'] === 'overtime') $adds[] = $item; else $cuts[] = $item;
            }
        }
        foreach ($day['adjustments'] as $adjustment) {
            $item = ['date' => $adjustment['adjustment_date'], 'paise' => money_cents((string) $adjustment['amount']), 'reason' => $adjustment['reason'], 'what' => ''];
            if ($adjustment['kind'] === 'add') $adds[] = $item; else $cuts[] = $item;
        }
    }
    $cutTotal = $calc['missed_cut'] + $calc['manual_cut'];
    $addTotal = $calc['overtime_add'] + $calc['manual_add'];
    $loginAmount = $calc['present'] * $rate;
    $offAmount = $calc['paid_off'] * $rate;
    $tillToday = max(0, $loginAmount + $offAmount + $addTotal - $cutTotal);
    $money = static fn(int $p): string => h(paise_label($p));
    $monthLabel = $calc['first']->format('F Y');
    $salaryLink = 'employee-salary.php?' . http_build_query(array_filter(['employee' => $isAdmin ? (int) $employee['id'] : null, 'month' => $calc['month']]));
    $statusText = ['present' => 'Present', 'working' => 'Working now', 'missed_logout' => 'Missed logout', 'leave' => 'Leave', 'absent' => 'Absent', 'off' => 'Sunday / week off', 'holiday' => 'Holiday', 'today' => 'Not logged in yet', 'upcoming' => '', 'not_joined' => 'Not joined', 'free' => 'No work', 'no_salary' => 'No salary set'];
    ?>
<?php if ($calc['salary'] && $calc['hourly']): $hp = $calc['hourly']; $tillToday = max(0, $calc['monthly'] + $addTotal - $cutTotal); ?>
<section class="am-sum" aria-label="Salary for <?= h($monthLabel) ?>">
    <div class="am-sum-head">
        <h3>Salary calculation · <?= h($monthLabel) ?></h3>
        <p>Monthly salary <?= $money($calc['full_salary']) ?> ÷ <?= h(office_hours_label($hp['monthly_hours'])) ?> = <b><?= $money($hp['hour_rate']) ?> per hour</b></p>
    </div>
    <div class="am-cards">
        <article class="am-card is-login">
            <span>Hours worked</span>
            <strong><?= h(work_duration_label($hp['worked_seconds'])) ?></strong>
            <p><?= $calc['present'] ?> login day<?= $calc['present'] === 1 ? '' : 's' ?> · <b><?= $money($calc['monthly']) ?></b></p>
        </article>
        <article class="am-card is-off">
            <span>Hours remaining</span>
            <strong><?= h(work_duration_label($hp['remaining_seconds'])) ?></strong>
            <p><?= h(office_hours_label($hp['monthly_hours'])) ?> − <?= h(work_duration_label($hp['worked_seconds'])) ?><?= $hp['extra_seconds'] ? ' · ' . h(work_duration_label($hp['extra_seconds'])) . ' over (not paid)' : '' ?></p>
        </article>
        <article class="am-card is-cut">
            <span>Salary cut by Managing Director</span>
            <strong>−<?= $money($cutTotal) ?></strong>
            <?php if (!$cuts): ?><p>No cut this month.</p><?php endif; ?>
            <?php foreach ($cuts as $c): ?><p class="am-item"><b><?= h(date('d M', strtotime($c['date']))) ?> · −<?= $money($c['paise']) ?></b><?= $c['what'] !== '' ? ' · ' . h($c['what']) : '' ?><?= $c['reason'] !== '' ? '<br>Reason: ' . h($c['reason']) : '' ?></p><?php endforeach; ?>
        </article>
        <article class="am-card is-add">
            <span>Added by Managing Director</span>
            <strong>+<?= $money($addTotal) ?></strong>
            <?php if (!$adds): ?><p>Nothing added this month.</p><?php endif; ?>
            <?php foreach ($adds as $a): ?><p class="am-item"><b><?= h(date('d M', strtotime($a['date']))) ?> · +<?= $money($a['paise']) ?></b><?= $a['what'] !== '' ? ' · ' . h($a['what']) : '' ?><?= $a['reason'] !== '' ? '<br>Reason: ' . h($a['reason']) : '' ?></p><?php endforeach; ?>
        </article>
    </div>
    <div class="am-total">
        <div>
            <span><?= $calc['is_current'] ? 'Salary till now' : 'Salary for the hours worked' ?></span>
            <p><?= h(work_duration_label(min($hp['worked_seconds'], $hp['target_seconds']))) ?> × <?= $money($hp['hour_rate']) ?><?= $addTotal ? ' + ' . $money($addTotal) . ' added by Managing Director' : '' ?><?= $cutTotal ? ' − ' . $money($cutTotal) . ' cut by Managing Director' : '' ?></p>
        </div>
        <strong><?= $money($tillToday) ?></strong>
    </div>
    <p class="am-foot">
        After PF <?= $money($calc['pf']) ?> and ESI <?= $money($calc['esi']) ?>: <b><?= $money($calc['net']) ?></b>
        · <a href="<?= h($salaryLink) ?>">Full salary details →</a>
        <?php if ($isAdmin): ?> · <a href="<?= h($salaryLink) ?>#adjustments">＋ Add / cut amount</a><?php endif; ?>
    </p>
</section>
<?php elseif ($calc['salary']): ?>
<section class="am-sum" aria-label="Salary for <?= h($monthLabel) ?>">
    <div class="am-sum-head">
        <h3>Salary calculation · <?= h($monthLabel) ?></h3>
        <p>Monthly salary <?= $money($calc['full_salary']) ?> ÷ <?= SALARY_DAYS_PER_MONTH ?> days = <b><?= $money($rate) ?> per day</b></p>
    </div>
    <div class="am-cards">
        <article class="am-card is-login">
            <span>Present days</span>
            <strong><?= $calc['present'] ?> day<?= $calc['present'] === 1 ? '' : 's' ?></strong>
            <p><?= $calc['present'] ?> × <?= $money($rate) ?> = <b><?= $money($loginAmount) ?></b></p>
        </article>
        <article class="am-card is-off">
            <span>Off days &amp; holidays (paid)</span>
            <strong><?= $calc['paid_off'] ?> day<?= $calc['paid_off'] === 1 ? '' : 's' ?></strong>
            <p><?= $calc['paid_off'] ?> × <?= $money($rate) ?> = <b><?= $money($offAmount) ?></b></p>
        </article>
        <article class="am-card is-leave">
            <span>Leave days (salary cut)</span>
            <strong><?= $calc['leave'] ?> day<?= $calc['leave'] === 1 ? '' : 's' ?></strong>
            <p><?= $calc['leave'] ?> × <?= $money($rate) ?> = <b>−<?= $money($calc['leave_cut']) ?></b></p>
        </article>
        <article class="am-card is-cut">
            <span>Salary cut by Managing Director</span>
            <strong>−<?= $money($cutTotal) ?></strong>
            <?php if (!$cuts): ?><p>No cut this month.</p><?php endif; ?>
            <?php foreach ($cuts as $c): ?><p class="am-item"><b><?= h(date('d M', strtotime($c['date']))) ?> · −<?= $money($c['paise']) ?></b><?= $c['what'] !== '' ? ' · ' . h($c['what']) : '' ?><?= $c['reason'] !== '' ? '<br>Reason: ' . h($c['reason']) : '' ?></p><?php endforeach; ?>
        </article>
        <article class="am-card is-add">
            <span>Added by Managing Director</span>
            <strong>+<?= $money($addTotal) ?></strong>
            <?php if (!$adds): ?><p>Nothing added this month.</p><?php endif; ?>
            <?php foreach ($adds as $a): ?><p class="am-item"><b><?= h(date('d M', strtotime($a['date']))) ?> · +<?= $money($a['paise']) ?></b><?= $a['what'] !== '' ? ' · ' . h($a['what']) : '' ?><?= $a['reason'] !== '' ? '<br>Reason: ' . h($a['reason']) : '' ?></p><?php endforeach; ?>
        </article>
    </div>
    <div class="am-total">
        <div>
            <span><?= $calc['is_current'] ? 'Salary till today' : 'Salary for these days' ?></span>
            <p><?= $money($loginAmount) ?> present days + <?= $money($offAmount) ?> days off<?= $addTotal ? ' + ' . $money($addTotal) . ' added by Managing Director' : '' ?><?= $cutTotal ? ' − ' . $money($cutTotal) . ' cut by Managing Director' : '' ?></p>
        </div>
        <strong><?= $money($tillToday) ?></strong>
    </div>
    <p class="am-foot">
        <?= $calc['is_current'] ? 'Full month salary (if no more leave)' : 'Final salary for the month' ?>, after PF <?= $money($calc['pf']) ?> and ESI <?= $money($calc['esi']) ?>: <b><?= $money($calc['net']) ?></b>
        · <a href="<?= h($salaryLink) ?>">Full salary details →</a>
        <?php if ($isAdmin): ?> · <a href="<?= h($salaryLink) ?>#adjustments">＋ Add / cut amount</a><?php endif; ?>
        <?php if ($pending): ?><br><span class="am-wait"><?= count($pending) ?> day<?= count($pending) === 1 ? ' is' : 's are' ?> waiting for Managing Director approval<?= $isAdmin ? ' · <a href="attendance-approvals.php">Approve now</a>' : '' ?>.</span><?php endif; ?>
    </p>
</section>
<?php else: ?>
<section class="am-sum"><p class="muted">No salary is set for <?= h($monthLabel) ?>, so day amounts are not shown.</p></section>
<?php endif; ?>

<section class="am-cal-card">
    <?php error_message($attendanceError); ?>
    <?php if ($canEditDays): ?><p class="emp-card-sub">Select a date’s status to edit attendance for a day without a portal login.</p><?php endif; ?>
    <div class="am-legend">
        <span class="is-present">Present</span><span class="is-late">Late login</span><span class="is-leave">Leave / absent (cut)</span><span class="is-missed_logout">Missed logout</span><span class="is-off">Off day / holiday</span>
        <small><?php if (!empty($timing['hourly'])): ?>Hours plan <?= h($timing['text']) ?> · no late login<?php else: ?>Office time <?= h($timing['text']) ?> · login after <?= h(office_time_label($timing['start'])) ?> is late<?php endif; ?></small>
    </div>
    <div class="am-cal">
        <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $wd): ?><div class="am-wd"><?= $wd ?></div><?php endforeach; ?>
        <?php for ($b = 1; $b < (int) $calc['first']->format('N'); $b++): ?><div class="am-blank" aria-hidden="true"></div><?php endfor; ?>
        <?php foreach ($calc['days'] as $day):
            $status = $day['status'];
            $dayDate = $day['date'];
            $formattedDate = date('D, d M', strtotime($dayDate));
            $manualMark = $day['manual_mark'];
            // Late = first login after the start time (day shifts only; night shifts cross midnight).
            $late = empty($timing['hourly']) && $day['login'] && $timing['start'] < $timing['end'] && date('H:i', strtotime($day['login'])) > $timing['start'];
            $class = $status === 'holiday' ? 'off' : $status;
            if ($status === 'absent') $class = 'leave';
            if ($status === 'present' && $late) $class = 'late';
            $isToday = $dayDate === today();
            $canEdit = $canEditDays && !$day['login'] && $status !== 'not_joined' && $dayDate <= today();
            $badgeText = ATTENDANCE_DAY_MARKS[$manualMark ?? ''] ?? ($status === 'present' && $late ? 'Late login' : $statusText[$status]);
        ?>
        <article id="attendance-<?= h($dayDate) ?>" class="am-day is-<?= h($class) ?><?= $isToday ? ' is-today' : '' ?><?= in_array($status, ['upcoming', 'not_joined'], true) && $day['label'] === '' ? ' is-empty' : '' ?><?= $status === 'upcoming' && $day['label'] !== '' ? ' is-planned' : '' ?>">
            <header>
                <b><?= (int) substr($dayDate, -2) ?></b><small><?= h($formattedDate) ?></small>
                <?php if ($canEdit): ?>
                    <button type="button" class="am-edit-day" data-dialog="am-attendance-editor" data-attendance-edit-date="<?= h($dayDate) ?>" data-attendance-edit-label="<?= h(date('d M Y', strtotime($dayDate))) ?>" data-attendance-edit-mark="<?= h($manualMark) ?>" aria-label="<?= h($badgeText . ' · Edit attendance for ' . $formattedDate) ?>"><?= h($badgeText) ?></button>
                <?php elseif ($badgeText !== ''): ?>
                    <i><?= h($badgeText) ?></i>
                <?php endif; ?>
            </header>
            <?php if ($day['label'] !== ''): ?><p class="am-label"><?= h($day['label']) ?></p><?php endif; ?>
            <?php if ($day['login']): ?>
                <p class="am-times"><span>In <b><?= h(date('g:i A', strtotime($day['login']))) ?></b></span><span>Out <b><?= $day['logout'] ? h(date('g:i A', strtotime($day['logout']))) : ($status === 'working' ? '—' : '<em class="am-bad">not done</em>') ?></b></span><?php if ($day['worked']): ?><span><?= h(work_duration_label($day['worked'])) ?></span><?php endif; ?></p>
            <?php endif; ?>
            <?php if ($day['amount'] > 0): ?><p class="am-amt is-pos"><?= $money($day['amount']) ?></p><?php elseif ($day['amount'] < 0): ?><p class="am-amt is-neg">Salary cut −<?= $money(-$day['amount']) ?></p><?php endif; ?>
            <?php foreach ($day['reviews'] as $review): $amt = money_cents((string) $review['amount']); $ot = $review['kind'] === 'overtime'; ?>
                <?php if ($review['status'] === 'pending'): ?>
                    <p class="am-adj is-wait"><?= $ot ? 'Extra ' . h(work_duration_label(max(0, (int) $review['worked_seconds'] - (int) round(duty_hours((int) $employee['id']) * 3600)))) : 'Missed logout' ?> · waiting for Managing Director</p>
                <?php elseif ($review['status'] === 'approved' && $amt > 0): ?>
                    <p class="am-adj <?= $ot ? 'is-add' : 'is-cut' ?>"><b><?= $ot ? 'Extra added +' : 'Managing Director cut −' ?><?= $money($amt) ?></b><?= $review['remark'] !== '' ? '<span>Reason: ' . h($review['remark']) . '</span>' : '' ?></p>
                <?php else: ?>
                    <p class="am-adj"><b><?= $ot ? 'Extra not approved' : 'No cut' ?></b><?= $review['remark'] !== '' ? '<span>' . h($review['remark']) . '</span>' : '' ?></p>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach ($day['adjustments'] as $adjustment): $isAdd = $adjustment['kind'] === 'add'; ?>
                <p class="am-adj <?= $isAdd ? 'is-add' : 'is-cut' ?>"><b><?= $isAdd ? 'Managing Director added +' : 'Managing Director cut −' ?><?= $money(money_cents((string) $adjustment['amount'])) ?></b><span>Reason: <?= h($adjustment['reason']) ?></span></p>
            <?php endforeach; ?>
        </article>
        <?php endforeach; ?>
    </div>
</section>
<?php if ($canEditDays): ?>
    <dialog id="am-attendance-editor" class="detail-dialog" aria-labelledby="am-attendance-editor-title">
        <div class="dialog-heading">
            <h2 id="am-attendance-editor-title">Edit attendance for <span data-edit-date-label></span></h2>
            <button type="button" data-close-dialog aria-label="Close attendance editor">×</button>
        </div>
        <p><?= h($employee['full_name']) ?></p>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="attendance_date">
            <div class="field">
                <label for="am-attendance-mark">Attendance status</label>
                <select name="attendance_mark" id="am-attendance-mark" required autofocus>
                    <option value="">Choose a status</option>
                    <?php foreach (ATTENDANCE_DAY_MARKS as $mark => $title): ?><option value="<?= h($mark) ?>"><?= h($title) ?></option><?php endforeach; ?>
                    <option value="clear" hidden disabled>Use portal status</option>
                </select>
            </div>
            <div class="am-edit-actions"><button class="emp-btn emp-btn-dark" type="submit">Save attendance</button></div>
        </form>
    </dialog>
    <script>
    (function () {
        const editor = document.getElementById('am-attendance-editor');
        const date = editor.querySelector('[name="attendance_date"]');
        const dateLabel = editor.querySelector('[data-edit-date-label]');
        const status = editor.querySelector('[name="attendance_mark"]');
        const clearOption = status.querySelector('[value="clear"]');
        document.querySelectorAll('[data-dialog="am-attendance-editor"]').forEach(button => {
            button.addEventListener('click', () => {
                date.value = button.dataset.attendanceEditDate;
                dateLabel.textContent = button.dataset.attendanceEditLabel;
                clearOption.hidden = clearOption.disabled = !button.dataset.attendanceEditMark;
                status.value = button.dataset.attendanceEditMark;
            });
        });
    })();
    </script>
<?php endif; ?>
<?php
}
