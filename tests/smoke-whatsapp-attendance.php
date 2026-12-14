<?php
declare(strict_types=1);

// Exercise the Managing Director's attendance entry against a disposable database.
date_default_timezone_set('Asia/Kolkata');
require dirname(__DIR__) . '/database/install.php';
$config = require dirname(__DIR__) . '/config.php';
$database = 'bhavi_portal_test_' . bin2hex(random_bytes(6));
$pdo = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4",
    $config['db_user'],
    $config['db_password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$process = null;
$tempFiles = [];

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

final class AttendanceBrowser
{
    private string $csrf = '';
    private string $cookies;

    public function __construct(private string $base)
    {
        global $tempFiles;
        $this->cookies = tempnam(sys_get_temp_dir(), 'cb');
        $tempFiles[] = $this->cookies;
    }

    public function request(string $path, ?array $form = null): array
    {
        $curl = curl_init($this->base . '/' . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->cookies,
            CURLOPT_COOKIEJAR => $this->cookies,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($form !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form + ['csrf' => $this->csrf]));
        }
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($body === false || $status >= 500 || preg_match('/Fatal error:|Warning:/', $body)) {
            throw new RuntimeException($path . ' failed with status ' . $status . ' ' . substr((string) $body, 0, 300));
        }
        if (preg_match('/name="csrf" value="([a-f0-9]{64})"/', $body, $match)) {
            $this->csrf = $match[1];
        }
        return [$status, $body];
    }

    public function login(string $username): void
    {
        $this->request('login.php');
        [$status] = $this->request('authenticate.php', ['username' => $username, 'password' => 'TestAtt123!']);
        expect($status === 303, "Sign in as $username");
    }
}

try {
    portal_install($pdo, $database);
    $month = new DateTimeImmutable('first day of last month');
    $monthKey = $month->format('Y-m');
    $monthDate = $month->format('Y-m-d');
    $departmentId = (int) $pdo->query('SELECT id FROM departments ORDER BY id LIMIT 1')->fetchColumn();
    $hash = password_hash('TestAtt123!', PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES
        ('Director','md',?,'admin',0),('Arun Kumar','arun',?,'employee',0),('Team Manager','manager',?,'manager',0)")->execute([$hash, $hash, $hash]);
    $directorId = (int) $pdo->query("SELECT id FROM users WHERE username='md'")->fetchColumn();
    $employeeId = (int) $pdo->query("SELECT id FROM users WHERE username='arun'")->fetchColumn();
    $pdo->prepare("INSERT INTO employee_profiles (user_id,department_id,designation,joining_date) VALUES (?,?,'Editor',?)")
        ->execute([$employeeId, $departmentId, $monthDate]);
    $pdo->prepare("INSERT INTO employee_attendance_sessions (employee_id,login_at,logout_at) VALUES (?,?,?)")
        ->execute([$employeeId, $monthDate . ' 09:00:00', $monthDate . ' 18:00:00']);
    $pdo->exec('DROP TABLE employee_whatsapp_attendance');
    $pdo->exec('ALTER TABLE employee_attendance_days DROP COLUMN marked_remark');
    $pdo->exec('DELETE FROM portal_schema_versions WHERE version>=90');

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $log = tempnam(sys_get_temp_dir(), 'at');
    $tempFiles[] = $log;
    $env = getenv();
    foreach ($config as $key => $value) {
        $env['BHAVI_' . strtoupper($key)] = (string) $value;
    }
    $env['BHAVI_APP_ENV'] = 'local';
    $env['BHAVI_DB_NAME'] = $database;
    $process = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'display_errors=1', '-S', $address, '-t', dirname(__DIR__)],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        dirname(__DIR__),
        $env
    );
    for ($i = 0; $i < 50; $i++) {
        $connection = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
        if ($connection) {
            fclose($connection);
            break;
        }
        usleep(100000);
    }

    $base = 'http://' . $address;
    $admin = new AttendanceBrowser($base);
    $admin->login('md');
    expect((int) $pdo->query('SELECT MAX(version) FROM portal_schema_versions')->fetchColumn() === PORTAL_SCHEMA_VERSION, 'Existing application database upgrades automatically');
    expect(str_contains($admin->request('admin-dashboard.php')[1], 'href="whatsapp-attendance.php"'), 'Dashboard links to WhatsApp attendance');
    expect(str_contains($admin->request('employee-attendance.php')[1], 'href="whatsapp-attendance.php?month='), 'Employee attendance links to the monthly entry');

    $listPath = 'whatsapp-attendance.php?month=' . $monthKey;
    $entryPath = $listPath . '&employee=' . $employeeId;
    expect(str_contains($admin->request($listPath)[1], 'Add totals for Arun Kumar'), 'Employee has an Add totals action in the chosen month');
    expect(str_contains($admin->request($entryPath)[1], 'Reviewed through'), 'MD can open the attendance form');
    $totals = ['reviewed_through' => $monthKey . '-14', 'present_days' => '5', 'absent_days' => '6'];
    expect($admin->request($entryPath, $totals + ['csrf' => 'bad'])[0] === 419, 'Saving requires a valid CSRF token');
    expect($admin->request($entryPath, $totals)[0] === 303, 'MD can save 5 present days and 6 absent days through the 14th');
    $saved = $pdo->query('SELECT * FROM employee_whatsapp_attendance')->fetch();
    expect($saved['attendance_month'] === $monthDate && $saved['reviewed_through'] === $monthKey . '-14'
        && (int) $saved['employee_id'] === $employeeId && (int) $saved['updated_by'] === $directorId
        && (int) $saved['present_days'] === 5 && (int) $saved['absent_days'] === 6, 'Counts are stored for the selected employee and month');
    $list = $admin->request($listPath)[1];
    expect(str_contains($list, 'Edit totals for Arun Kumar') && str_contains($list, '<td>5</td>') && str_contains($list, '<td>6</td>'), 'Monthly list shows the saved counts and edit action');
    $edit = $admin->request($entryPath)[1];
    expect(str_contains($edit, 'name="present_days" value="5"') && str_contains($edit, 'name="absent_days" value="6"'), 'Editing loads the saved totals');
    expect(str_contains($admin->request($entryPath, array_replace($totals, ['absent_days' => '10']))[1], 'cannot exceed the 14 calendar days'), 'Reject counts greater than the days reviewed');
    expect(str_contains($admin->request($entryPath, array_replace($totals, ['present_days' => '-1']))[1], 'Enter a whole number'), 'Reject negative counts');
    expect(str_contains($admin->request($entryPath, array_replace($totals, ['reviewed_through' => date('Y-m-d')]))[1], 'within the selected month'), 'Reject a review date in another month');
    expect($admin->request($entryPath, ['reviewed_through' => $monthKey . '-16', 'present_days' => '7', 'absent_days' => '6'])[0] === 303, 'MD can correct the monthly totals');
    expect((int) $pdo->query('SELECT COUNT(*) FROM employee_whatsapp_attendance')->fetchColumn() === 1
        && (int) $pdo->query('SELECT present_days FROM employee_whatsapp_attendance')->fetchColumn() === 7, 'Edits update the existing summary instead of adding a duplicate');
    expect(str_contains($admin->request('whatsapp-attendance.php')[1], 'Add totals for Arun Kumar'), 'Current month is separate from the previous month');
    expect((int) $pdo->query('SELECT COUNT(*) FROM employee_attendance_sessions')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM employee_attendance_days')->fetchColumn() === 0, 'Saving totals leaves timed attendance and per-day records intact');

    $staff = new AttendanceBrowser($base);
    $staff->login('manager');
    expect($staff->request($listPath)[0] === 403 && $staff->request($entryPath, $totals)[0] === 403, 'Managers cannot view or enter the private totals');
    $pdo->prepare("INSERT INTO employee_page_access (user_id,feature,granted_by) VALUES (?,'attendance',?)")->execute([$employeeId, $directorId]);
    $employee = new AttendanceBrowser($base);
    $employee->login('arun');
    expect($employee->request('employee-attendance.php')[0] === 200
        && $employee->request($listPath)[0] === 403 && $employee->request($entryPath, $totals)[0] === 403, 'Delegated employee attendance access cannot open or edit WhatsApp totals');

    $calendar = 'employee-attendance.php?employee=' . $employeeId . '&month=' . $monthKey;
    $workDay = $month->modify('first Monday of this month')->modify('+1 week');
    $presentDate = $workDay->format('Y-m-d');
    $offDate = $workDay->modify('+1 day')->format('Y-m-d');
    $cell = static function (string $html, string $date): string {
        preg_match('/<article id="attendance-' . preg_quote($date, '/') . '".*?<\/article>/s', $html, $match);
        return $match[0] ?? '';
    };
    $pdo->prepare('INSERT INTO employee_salary_history (employee_id,amount,effective_from,benefit_pf,benefit_esi,benefit_other,pf_base,esi_base,employee_pf,company_pf,employee_esi,company_esi,net_salary,created_by)
                   VALUES (?,14000,?,0,0,0,0,0,0,0,0,0,14000,?)')->execute([$employeeId, $monthDate, $directorId]);
    $before = $admin->request($calendar)[1];
    expect(str_contains($cell($before, $presentDate), 'data-dialog="am-attendance-editor"') && str_contains($cell($before, $presentDate), 'Salary cut'), 'MD can click an absent day in the employee calendar');
    $firstEditableDate = $month->modify('+1 day')->format('Y-m-d');
    expect(str_contains($cell($before, $firstEditableDate), 'data-attendance-edit-date="' . $firstEditableDate . '"')
        && !str_contains($before, 'data-attendance-date='), 'The first editable date is separate from the sidebar attendance clock');
    $presentForm = ['attendance_date' => $presentDate, 'attendance_mark' => 'present'];
    $offRemark = "Verified in <WhatsApp>\nApproved by MD";
    $offForm = ['attendance_date' => $offDate, 'attendance_mark' => 'off', 'attendance_remark' => $offRemark];
    expect(str_contains($before, 'name="attendance_remark"'), 'The attendance editor includes a remark field');
    expect($admin->request($calendar, $presentForm + ['csrf' => 'bad'])[0] === 419, 'Calendar edits require a valid CSRF token');
    expect($employee->request($calendar, $presentForm)[0] === 403, 'Delegated attendance access cannot set a full-day mark');
    expect($admin->request($calendar, $presentForm)[0] === 303, 'MD can save Present (Full day)');
    $salaryPath = 'employee-salary.php?employee=' . $employeeId . '&month=' . $monthKey;
    $salaryBeforeOff = $admin->request($salaryPath)[1];
    expect($admin->request($calendar, $offForm)[0] === 303, 'MD can save Off day');
    $markedDays = $pdo->query("SELECT attendance_date,status,marked_by,marked_remark FROM employee_attendance_days WHERE marked_status IN ('present','off') ORDER BY attendance_date")->fetchAll();
    expect(count($markedDays) === 2 && $markedDays[0]['attendance_date'] === $presentDate && $markedDays[0]['status'] === 'present'
        && $markedDays[1]['attendance_date'] === $offDate && $markedDays[1]['status'] === 'off'
        && (int) $markedDays[0]['marked_by'] === $directorId, 'Both marks are saved with the correct dates and director ID');
    expect($markedDays[0]['marked_remark'] === null && $markedDays[1]['marked_remark'] === $offRemark, 'Remarks are optional and stored only on their own date');
    $after = $admin->request($calendar)[1];
    $presentCell = $cell($after, $presentDate);
    $offCell = $cell($after, $offDate);
    expect(str_contains($presentCell, 'class="am-edit-day am-edit-icon"')
        && str_contains($presentCell, 'data-attendance-edit-mark="present"')
        && !str_contains($presentCell, 'Present (Full day)')
        && !str_contains($presentCell . $offCell, 'Marked by Managing Director'), 'MD can edit a full-day date using a pencil icon and manual dates have no director caption');
    expect(str_contains($offCell, 'Off day') && str_contains($presentCell, 'class="am-amt is-pos">₹466.67')
        && str_contains($offCell, 'class="am-amt is-pos">₹233.34 · 50% of day rate')
        && str_contains($offCell, 'data-attendance-off-pay="₹233.34"'), 'Calendar shows ₹233.34 as half of ₹466.67, including in the editor preview');
    $weeklyOffDate = $workDay->modify('next Sunday')->format('Y-m-d');
    expect(str_contains($cell($after, $weeklyOffDate), 'class="am-amt is-pos">₹466.67</p>'), 'Scheduled weekly off still pays the full day rate');
    $salaryAfterOff = $admin->request($salaryPath)[1];
    $netPaise = static function (string $html): int {
        if (!preg_match('/<dt>Employee receives<\/dt><dd>₹([\d,.]+)<\/dd>/', $html, $match)) {
            throw new RuntimeException('Salary net amount was not displayed.');
        }
        return (int) round((float) str_replace(',', '', $match[1]) * 100);
    };
    expect(str_contains($salaryAfterOff, '50% pay for marked off days</small></dt><dd>−₹233.33')
        && $netPaise($salaryAfterOff) - $netPaise($salaryBeforeOff) === 23334, 'Monthly pay adds the same half-day amount when an absent day is marked Off day');
    expect(str_contains($admin->request('employee-attendance.php?date=' . $offDate)[1], '<strong>Off day</strong>'), 'Daily attendance list reflects an Off day mark');
    expect(str_contains($admin->request($calendar, ['attendance_date' => $monthDate, 'attendance_mark' => 'off'])[1], 'already has a portal login'), 'An existing portal login is protected from manual status changes');
    expect(str_contains($admin->request($calendar, ['attendance_date' => date('Y-m-d'), 'attendance_mark' => 'off'])[1], 'in this calendar month'), 'A date outside the open calendar month cannot be changed');
    expect((int) $pdo->query('SELECT COUNT(*) FROM employee_attendance_sessions')->fetchColumn() === 1, 'Manual marks create no login or logout sessions');

    $pdo->prepare("DELETE FROM employee_page_access WHERE user_id=? AND feature='attendance'")->execute([$employeeId]);
    $ownCalendar = $employee->request('employee-attendance.php?month=' . $monthKey)[1];
    $ownPresentCell = $cell($ownCalendar, $presentDate);
    $ownOffCell = $cell($ownCalendar, $offDate);
    expect(str_contains($ownPresentCell, 'is-present') && !str_contains($ownPresentCell, 'Present (Full day)')
        && !str_contains($ownPresentCell . $ownOffCell, 'Marked by Managing Director')
        && str_contains($ownOffCell, 'Off day') && str_contains($ownOffCell, '₹233.34 · 50% of day rate')
        && !str_contains($ownCalendar, 'id="am-attendance-editor"'), 'Employee sees both corrections on My attendance in read-only form');
    $escapedRemark = "Verified in &lt;WhatsApp&gt;\nApproved by MD";
    expect(str_contains($cell($after, $offDate), 'class="icon-button am-remark-eye"')
        && str_contains($cell($ownCalendar, $offDate), 'class="icon-button am-remark-eye"')
        && !str_contains($cell($ownCalendar, $presentDate), 'am-remark-eye'), 'Both calendars show an eye icon only on dates with a remark');
    expect(str_contains($cell($after, $offDate), 'id="attendance-remark-' . $offDate . '" hidden')
        && str_contains($cell($after, $offDate), 'data-attendance-day-remark>' . $escapedRemark)
        && str_contains($cell($ownCalendar, $offDate), 'data-attendance-day-remark>' . $escapedRemark)
        && str_contains($ownCalendar, 'id="am-remark-dialog"'), 'The full escaped remark is hidden in the calendar and available through the eye icon');
    $oversized = $admin->request($calendar, array_replace($offForm, ['attendance_remark' => str_repeat('x', 501)]))[1];
    $storedRemark = $pdo->prepare('SELECT marked_remark FROM employee_attendance_days WHERE employee_id=? AND attendance_date=?');
    $storedRemark->execute([$employeeId, $offDate]);
    expect(str_contains($oversized, 'up to 500 characters') && $storedRemark->fetchColumn() === $offRemark, 'An oversized remark is rejected without changing the saved remark');
    $revisedRemark = 'Confirmed with employee';
    expect($admin->request($calendar, array_replace($offForm, ['attendance_remark' => $revisedRemark]))[0] === 303
        && str_contains($cell($employee->request('employee-attendance.php?month=' . $monthKey)[1], $offDate), $revisedRemark), 'MD can edit the remark for an existing correction');
    expect($admin->request($calendar, array_replace($offForm, ['attendance_remark' => '']))[0] === 303, 'MD can clear the optional remark');
    $clearedRemark = $cell($employee->request('employee-attendance.php?month=' . $monthKey)[1], $offDate);
    expect(str_contains($clearedRemark, '₹233.34 · 50% of day rate') && !str_contains($clearedRemark, 'am-remark-eye'), 'Clearing the remark removes the eye icon and keeps Off day at 50% pay');
    $admin->request($calendar, $presentForm + ['attendance_remark' => 'Confirmed full day']);
    $presentWithRemark = $cell($admin->request($calendar)[1], $presentDate);
    expect(str_contains($presentWithRemark, 'am-edit-icon') && str_contains($presentWithRemark, 'am-remark-eye')
        && str_contains($presentWithRemark, 'data-attendance-day-remark>Confirmed full day</p>'), 'A full-day date can show both pencil and eye icons while keeping the remark hidden');
    expect($employee->request('employee-attendance.php?month=' . $monthKey, $offForm)[0] === 403, 'Employee cannot post a calendar change');
    $pdo->prepare('UPDATE employee_profiles SET monthly_hours=150 WHERE user_id=?')->execute([$employeeId]);
    $hourlyCalendar = $employee->request('employee-attendance.php?month=' . $monthKey)[1];
    expect(str_contains($cell($hourlyCalendar, $presentDate), 'is-present') && str_contains($cell($hourlyCalendar, $offDate), 'Off day')
        && !str_contains($cell($hourlyCalendar, $presentDate) . $cell($hourlyCalendar, $offDate), 'class="am-amt'), 'Hourly employees see manual statuses without artificial worked hours or day pay');
    expect($admin->request($calendar, ['attendance_date' => $offDate, 'attendance_mark' => 'clear'])[0] === 303
        && (int) $pdo->query("SELECT COUNT(*) FROM employee_attendance_days WHERE marked_status='off'")->fetchColumn() === 0, 'MD can restore the portal status for a manually marked day');

    $firstThisMonth = date('Y-m-01');
    $currentCalendar = 'employee-attendance.php?employee=' . $employeeId . '&month=' . date('Y-m');
    $firstCell = $cell($admin->request($currentCalendar)[1], $firstThisMonth);
    preg_match('/data-attendance-edit-date="([^"]+)"/', $firstCell, $target);
    expect(($target[1] ?? null) === $firstThisMonth, 'The first calendar day carries its own edit date');
    expect($admin->request($currentCalendar, ['attendance_date' => $target[1], 'attendance_mark' => 'present'])[0] === 303,
        'MD can save Present (Full day) on the first of the current month');
    $savedDates = $pdo->prepare("SELECT attendance_date FROM employee_attendance_days WHERE employee_id=? AND attendance_date>=? AND marked_status='present' ORDER BY attendance_date");
    $savedDates->execute([$employeeId, $firstThisMonth]);
    expect($savedDates->fetchAll(PDO::FETCH_COLUMN) === [$firstThisMonth], 'Saving the first day changes only that day');
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
    foreach ($tempFiles as $path) {
        @unlink($path);
    }
}
