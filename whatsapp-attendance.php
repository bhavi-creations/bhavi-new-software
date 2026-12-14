<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/salary-calc.php';

$user = require_roles(['admin']);
if (!empty($user['real_role'])) {
    fail(403, 'Only the Managing Director can manage WhatsApp attendance.');
}

$currentMonth = date('Y-m');
$month = $_GET['month'] ?? $currentMonth;
if ($month !== salary_month_input($month)) {
    fail(422, 'Choose a valid attendance month.');
}
$first = new DateTimeImmutable($month . '-01');
$monthStart = $first->format('Y-m-d');
$monthEnd = min(today(), $first->modify('last day of this month')->format('Y-m-d'));
$monthUrl = 'whatsapp-attendance.php?month=' . $month;

$employees = rows(
    "SELECT u.id, u.full_name, ep.employee_code, ep.joining_date, ep.relieving_date, d.name AS department_name,
            a.reviewed_through, a.present_days, a.absent_days
     FROM users u
     JOIN employee_profiles ep ON ep.user_id=u.id
     JOIN departments d ON d.id=ep.department_id
     LEFT JOIN employee_whatsapp_attendance a ON a.employee_id=u.id AND a.attendance_month=?
     WHERE u.role='employee' AND u.deleted_at IS NULL
       AND ep.joining_date<=? AND (ep.relieving_date IS NULL OR ep.relieving_date>=?)
     ORDER BY u.full_name, u.id",
    [$monthStart, $monthEnd, $monthStart]
);

$selectedId = filter_var($_GET['employee'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$employee = $selectedId ? array_column($employees, null, 'id')[$selectedId] ?? null : null;
if (isset($_GET['employee']) && !$employee) {
    fail(404, 'No employee found for this attendance month.');
}

$error = null;
if ($employee) {
    $reviewStart = max($monthStart, $employee['joining_date']);
    $employmentEnd = min($monthEnd, $employee['relieving_date'] ?? $monthEnd);
    $form = [
        'reviewed_through' => $employee['reviewed_through'] ?? $monthEnd,
        'present_days' => $employee['present_days'] ?? '',
        'absent_days' => $employee['absent_days'] ?? '',
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (!$employee) {
        fail(422, 'Choose an employee to save their attendance totals.');
    }
    foreach (array_keys($form) as $field) {
        $form[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
    }
    try {
        $reviewedThrough = date_input('reviewed_through');
        if ($reviewedThrough < $reviewStart || $reviewedThrough > $monthEnd) {
            throw new InvalidArgumentException('Choose a review date within the selected month and on or after the employee joined.');
        }
        $dayOptions = ['options' => ['min_range' => 0, 'max_range' => 31]];
        $presentDays = filter_var($form['present_days'], FILTER_VALIDATE_INT, $dayOptions);
        $absentDays = filter_var($form['absent_days'], FILTER_VALIDATE_INT, $dayOptions);
        if ($presentDays === false || $absentDays === false) {
            throw new InvalidArgumentException('Enter a whole number from 0 to 31 for both present and absent days.');
        }
        $lastCountedDay = min($reviewedThrough, $employmentEnd);
        $availableDays = (new DateTimeImmutable($reviewStart))->diff(new DateTimeImmutable($lastCountedDay))->days + 1;
        if ($presentDays + $absentDays > $availableDays) {
            throw new InvalidArgumentException('Present and absent days together cannot exceed the ' . $availableDays . ' calendar days covered by this review.');
        }

        // Monthly counts have no times or individual dates to add to the portal attendance log.
        query(
            'INSERT INTO employee_whatsapp_attendance (attendance_month, employee_id, reviewed_through, present_days, absent_days, updated_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE reviewed_through=VALUES(reviewed_through), present_days=VALUES(present_days),
                                     absent_days=VALUES(absent_days), updated_by=VALUES(updated_by)',
            [$monthStart, $selectedId, $reviewedThrough, $presentDays, $absentDays, $user['id']]
        );
        flash('WhatsApp attendance saved for ' . $employee['full_name'] . '.');
        redirect($monthUrl);
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}

page_start('WhatsApp attendance', 'whatsapp-attendance.php', false);
?>
<div class="emp-page am-page">
    <header class="emp-header">
        <div>
            <p class="emp-crumb"><a href="employee-attendance.php">Employee attendance</a></p>
            <h2 class="emp-title">WhatsApp attendance</h2>
            <p class="emp-sub">Record the present and absent days verified in the WhatsApp login group.</p>
        </div>
        <form method="get" class="am-month-nav">
            <label class="sr-only" for="attendance-month">Month</label>
            <input type="month" id="attendance-month" name="month" value="<?= h($month) ?>" max="<?= h($currentMonth) ?>" required>
            <button class="emp-btn emp-btn-outline" type="submit">View month</button>
        </form>
    </header>

    <?php if ($employee): ?>
        <section class="emp-card" id="whatsapp-entry">
            <div class="st-card-head">
                <h3>Attendance for <?= h($employee['full_name']) ?></h3>
                <a href="<?= h($monthUrl) ?>">Close entry</a>
            </div>
            <?php error_message($error); ?>
            <form method="post" class="emp-grid emp-grid-3">
                <?= csrf_field() ?>
                <label>Reviewed through
                    <input type="date" name="reviewed_through" value="<?= h($form['reviewed_through']) ?>" min="<?= h($reviewStart) ?>" max="<?= h($monthEnd) ?>" required>
                </label>
                <label>Present days
                    <input type="number" name="present_days" value="<?= h($form['present_days']) ?>" min="0" max="31" step="1" required>
                </label>
                <label>Absent days
                    <input type="number" name="absent_days" value="<?= h($form['absent_days']) ?>" min="0" max="31" step="1" required>
                </label>
                <button class="emp-btn emp-btn-dark" type="submit">Save attendance</button>
            </form>
        </section>
    <?php endif; ?>

    <section class="emp-card" aria-labelledby="whatsapp-month-heading">
        <div class="st-card-head"><h3 id="whatsapp-month-heading"><?= h($first->format('F Y')) ?> attendance totals</h3></div>
        <div class="table-scroll">
            <table class="sal-table">
                <thead><tr><th scope="col">Employee</th><th scope="col">Reviewed through</th><th scope="col">Present days</th><th scope="col">Absent days</th><th scope="col">Action</th></tr></thead>
                <tbody>
                    <?php if (!$employees) empty_row(5, 'No employees for this month.'); ?>
                    <?php foreach ($employees as $row): $saved = $row['reviewed_through'] !== null; ?>
                        <tr>
                            <td><strong><?= h($row['full_name']) ?></strong><br><small><?= h($row['department_name']) ?><?= $row['employee_code'] ? ' · ' . h($row['employee_code']) : '' ?></small></td>
                            <td><?= $saved ? h(date('d M Y', strtotime($row['reviewed_through']))) : 'Not entered' ?></td>
                            <td><?= $saved ? (int) $row['present_days'] : '—' ?></td>
                            <td><?= $saved ? (int) $row['absent_days'] : '—' ?></td>
                            <td><a class="emp-btn emp-btn-outline" href="<?= h($monthUrl . '&employee=' . (int) $row['id'] . '#whatsapp-entry') ?>" aria-label="<?= h(($saved ? 'Edit' : 'Add') . ' totals for ' . $row['full_name']) ?>"><?= $saved ? 'Edit totals' : 'Add totals' ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<?php page_end(); ?>
