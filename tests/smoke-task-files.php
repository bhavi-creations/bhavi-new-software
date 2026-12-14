<?php
declare(strict_types=1);
// Smoke test: assigned task files are named task-N-file-M and the employee can "Download all" as a ZIP.
// Runs against a disposable database that is dropped at the end.
date_default_timezone_set('Asia/Kolkata');
require dirname(__DIR__) . '/database/install.php';
$config = require dirname(__DIR__) . '/config.php';
$database = 'bhavi_portal_test_' . bin2hex(random_bytes(6));
$pdo = new PDO("mysql:host={$config['db_host']};port={$config['db_port']};charset=utf8mb4", $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("SET time_zone='+05:30'");
$checks = 0; $process = null; $tmp = [];
function ok(bool $c, string $label): void { global $checks; if (!$c) throw new RuntimeException('FAIL: ' . $label); $checks++; echo "  ✓ $label\n"; }
function val(string $sql, array $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchColumn(); }
final class B {
    public string $csrf = ''; private string $jar;
    public function __construct(private string $base) { global $tmp; $this->jar = tempnam(sys_get_temp_dir(), 'bj'); $tmp[] = $this->jar; }
    public function req(string $path, ?array $data = null): array {
        $h = curl_init($this->base . '/' . $path); $headers = [];
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_TIMEOUT => 60, CURLOPT_HEADERFUNCTION => function ($x, $line) use (&$headers) { $p = explode(':', $line, 2); if (count($p) === 2) $headers[strtolower(trim($p[0]))] = trim($p[1]); return strlen($line); }]);
        if ($data !== null) { curl_setopt($h, CURLOPT_POST, true); curl_setopt($h, CURLOPT_POSTFIELDS, array_filter($data, fn($v) => $v instanceof CURLFile) ? $data : http_build_query($data)); }
        $body = curl_exec($h); $status = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        if (preg_match('/name="csrf" value="([a-f0-9]{64})"/', (string) $body, $m)) $this->csrf = $m[1];
        if ($status >= 500 || str_contains((string) $body, 'Fatal error') || str_contains((string) $body, 'Warning:') || str_contains((string) $body, 'Deprecated:') || str_contains((string) $body, 'Notice:')) throw new RuntimeException("$path returned $status: " . substr(strip_tags((string) $body), 0, 600));
        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }
    public function post(string $path, array $data): array { return $this->req($path, array_merge(['csrf' => $this->csrf], $data)); }
    public function login(string $u, string $p): array { $this->req('login.php'); $r = $this->post('authenticate.php', ['username' => $u, 'password' => $p]); ok($r['status'] === 303, "login $u"); return $this->req($r['headers']['location']); }
    public function logout(): void { $this->post('logout.php', []); }
}
try {
    portal_install($pdo, $database);
    ok((int) val('SELECT MAX(version) FROM portal_schema_versions') === PORTAL_SCHEMA_VERSION, 'schema installed at v' . PORTAL_SCHEMA_VERSION);
    $hash = password_hash('Secret123!', PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES ('Boss MD','md',?,'admin',0),('Ravi Kumar','ravi',?,'employee',0),('Sita Devi','sita',?,'employee',0),('Kiran Raju','kiran',?,'client',0),('Team Manager','manager',?,'manager',0)")->execute([$hash, $hash, $hash, $hash, $hash]);
    $md = (int) val("SELECT id FROM users WHERE username='md'"); $ravi = (int) val("SELECT id FROM users WHERE username='ravi'"); $sita = (int) val("SELECT id FROM users WHERE username='sita'"); $kiran = (int) val("SELECT id FROM users WHERE username='kiran'");
    $dept = (int) val('SELECT id FROM departments ORDER BY id LIMIT 1');
    $pdo->prepare("INSERT INTO employee_profiles (user_id,department_id,designation,joining_date) VALUES (?,?,'Designer','2025-01-01'),(?,?,'Editor','2025-01-01')")->execute([$ravi, $dept, $sita, $dept]);
    $pdo->prepare("INSERT INTO clients (client_name,website_url,logo_path,is_active,created_by,user_id,package,payment_total,client_type) VALUES ('Kiran Raju','','',1,?,?,'200000',200000,'premium')")->execute([$md, $kiran]);
    $clientId = (int) $pdo->lastInsertId();

    $sock = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($sock, false); fclose($sock);
    $env = getenv(); foreach ($config as $k => $v) $env['BHAVI_' . strtoupper($k)] = (string) $v; $env['BHAVI_APP_ENV'] = 'local'; $env['BHAVI_DB_NAME'] = $database;
    $log = tempnam(sys_get_temp_dir(), 'bl'); $tmp[] = $log;
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'display_errors=1', '-d', 'error_reporting=E_ALL', '-S', $addr, '-t', dirname(__DIR__)], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__), $env);
    for ($i = 0; $i < 50 && !@stream_socket_client('tcp://' . $addr, $e1, $e2, 0.1); $i++) usleep(100000);
    $base = 'http://' . $addr;


    echo "Assign 2 tasks with files\n";
    $admin = new B($base);
    $admin->login('md', 'Secret123!');
    $admin->req('manager-assign-work.php');
    $mk = function (string $name, string $data) use (&$tmp): CURLFile { $p = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aw' . bin2hex(random_bytes(4)) . '-' . $name; file_put_contents($p, $data); $tmp[] = $p; return new CURLFile($p, '', $name); };
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $post = ['csrf' => $admin->csrf, 'department_id' => $dept, 'notify_present' => '1',
        'tasks[0][employee_id]' => $ravi, 'tasks[0][client_id]' => $clientId, 'tasks[0][work_date]' => date('Y-m-d'), 'tasks[0][editing_type]' => 'poster', 'tasks[0][title]' => 'Diwali poster', 'tasks[0][description]' => 'x', 'tasks[0][reference_link]' => '', 'tasks[0][priority]' => 'normal',
        'tasks[0][attachments][0]' => $mk('Photo ONE.png', $png), 'tasks[0][attachments][1]' => $mk('brief.pdf', $pdf), 'tasks[0][attachments][2]' => $mk('logo final.png', $png),
        'tasks[1][employee_id]' => $ravi, 'tasks[1][client_id]' => $clientId, 'tasks[1][work_date]' => date('Y-m-d'), 'tasks[1][editing_type]' => 'reel', 'tasks[1][title]' => 'Reel edit', 'tasks[1][description]' => 'y', 'tasks[1][reference_link]' => '', 'tasks[1][priority]' => 'normal',
        'tasks[1][attachments][0]' => $mk('a.png', $png), 'tasks[1][attachments][1]' => $mk('b.pdf', $pdf)];
    $r = $admin->req('manager-assign-work.php', $post);
    ok($r['status'] === 303, 'two tasks saved (' . $r['status'] . ')');
    $t1 = (int) val("SELECT id FROM work_assignments WHERE title='Diwali poster'"); $t2 = (int) val("SELECT id FROM work_assignments WHERE title='Reel edit'");
    $names = fn(int $id) => $pdo->query('SELECT original_name FROM work_assignment_attachments WHERE assignment_id=' . $id . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    ok($names($t1) === ['task-1-file-1.png', 'task-1-file-2.pdf', 'task-1-file-3.png'], 'task 1 files: ' . implode(', ', $names($t1)));
    ok($names($t2) === ['task-2-file-1.png', 'task-2-file-2.pdf'], 'task 2 files: ' . implode(', ', $names($t2)));

    echo "Edit task 2, add one more file\n";
    $admin->req('manager-assign-work.php?edit=' . $t2);
    $r = $admin->req('manager-assign-work.php?edit=' . $t2, ['csrf' => $admin->csrf, 'department_id' => $dept, 'notify_present' => '1',
        'tasks[0][employee_id]' => $ravi, 'tasks[0][client_id]' => $clientId, 'tasks[0][work_date]' => date('Y-m-d'), 'tasks[0][editing_type]' => 'reel', 'tasks[0][title]' => 'Reel edit', 'tasks[0][description]' => 'y', 'tasks[0][reference_link]' => '', 'tasks[0][priority]' => 'normal',
        'tasks[0][attachments][0]' => $mk('c.png', $png)]);
    ok($r['status'] === 303, 'edit saved (' . $r['status'] . ')');
    ok($names($t2) === ['task-2-file-1.png', 'task-2-file-2.pdf', 'task-2-file-3.png'], 'edited task keeps task-2 and continues: ' . implode(', ', $names($t2)));

    echo "Employee: files + Download all\n";
    $emp = new B($base);
    $emp->login('ravi', 'Secret123!');
    $page = $emp->req('employee-assigned-work.php?task=' . $t1)['body'];
    ok(str_contains($page, 'task-1-file-1.png') && str_contains($page, 'task-1-file-3.png'), 'employee sees renamed files');
    ok(str_contains($page, 'download-assignment-files.php?id=' . $t1) && str_contains($page, 'Download all (3 files)'), 'employee sees Download all button');
    $zip = $emp->req('download-assignment-files.php?id=' . $t1);
    ok($zip['status'] === 200 && str_starts_with($zip['headers']['content-type'] ?? '', 'application/zip') && str_starts_with($zip['body'], "PK\x03\x04"), 'ZIP downloaded');
    ok(str_contains($zip['body'], 'task-1-file-1.png') && str_contains($zip['body'], 'task-1-file-2.pdf') && str_contains($zip['body'], 'task-1-file-3.png') && str_contains($zip['body'], $pdf), 'ZIP has all 3 files');
    $zp = sys_get_temp_dir() . '/awzip' . bin2hex(random_bytes(3)) . '.zip'; file_put_contents($zp, $zip['body']); $tmp[] = $zp;
    if (class_exists('ZipArchive')) { $za = new ZipArchive(); ok($za->open($zp) === true && $za->numFiles === 3 && $za->getFromName('task-1-file-2.pdf') === $pdf, 'ZIP opens correctly'); $za->close(); }
    $pdo->prepare("INSERT INTO work_assignments (employee_id,department_id,client_id,title,work_date,assigned_by) VALUES (?,?,?,'Other',CURDATE(),?)")->execute([$sita, $dept, $clientId, $md]);
    ok($emp->req('download-assignment-files.php?id=' . (int) $pdo->lastInsertId())['status'] === 404, 'cannot download another employee\'s task');
    $sitaB = new B($base); $sitaB->login('sita', 'Secret123!');
    ok($sitaB->req('download-assignment-files.php?id=' . $t1)['status'] === 404, 'other employee blocked');
    ok($admin->req('download-assignment-files.php?id=' . $t2)['status'] === 200, 'MD can download all too');
    ok(str_contains($admin->req('manager-assigned-status.php')['body'], 'download-assignment-files.php?id=' . $t1), 'MD status dialog has Download all');

    echo "Reassign an unfinished task with files and a daily report\n";
    $statusPath = 'manager-assigned-status.php';
    $formPath = $statusPath . '?reassign=' . $t1;
    ok(str_contains($admin->req($statusPath)['body'], $formPath . '#reassign-task'), 'pending task has a Reassign action in Assigned work status');
    ok(str_contains($admin->req('admin-dashboard.php')['body'], 'No task reassignment remarks yet.'), 'Managing Director dashboard shows an empty state before any reassignment');
    $form = $admin->req($formPath)['body'];
    ok(str_contains($form, 'Remark for Ravi Kumar') && str_contains($form, 'Save remark and reassign'), 'MD can open the reassignment form');
    $remark = 'Poster still unfinished <review>';
    $transfer = ['action' => 'reassign_assignment', 'id' => $t1, 'previous_employee_id' => $ravi, 'replacement_employee_id' => $sita, 'reassignment_remark' => $remark];
    $manager = new B($base);
    $manager->login('manager', 'Secret123!');
    ok($manager->req($formPath)['status'] === 403 && $manager->post($statusPath, $transfer)['status'] === 403, 'manager cannot reassign or open the form');
    ok($emp->post($statusPath, $transfer)['status'] === 403, 'employee cannot reassign');
    $pdo->prepare("INSERT INTO employee_page_access (user_id,feature,granted_by) VALUES (?,'tasks',?)")->execute([$ravi, $md]);
    ok($emp->req($statusPath)['status'] === 200 && $emp->post($statusPath, $transfer)['status'] === 403, 'employee with delegated task access cannot reassign');
    $pdo->prepare("DELETE FROM employee_page_access WHERE user_id=? AND feature='tasks'")->execute([$ravi]);
    ok(str_contains($admin->post($formPath, array_replace($transfer, ['reassignment_remark' => ' ']))['body'], 'valid reassignment remark'), 'blank remark is rejected');
    ok(str_contains($admin->post($formPath, array_replace($transfer, ['replacement_employee_id' => $ravi]))['body'], 'Choose a different employee'), 'original employee is rejected');
    $pdo->exec("UPDATE work_assignments SET status='completed' WHERE id=$t2");
    ok(str_contains($admin->post($statusPath, array_replace($transfer, ['id' => $t2]))['body'], 'no longer pending'), 'completed task cannot be reassigned');

    $emp->req('employee-assigned-work.php?task=' . $t1);
    $update = ['action' => 'update_assignment', 'assignment_id' => $t1, 'task_status' => 'pending', 'time_spent_hours' => '15 min', 'remark' => 'Draft ready'];
    ok($emp->post('employee-assigned-work.php?task=' . $t1, $update)['status'] === 303, 'original employee submitted pending work');
    $priorEntryId = (int) val('SELECT id FROM daily_work_entries WHERE assignment_id=?', [$t1]);
    $pdo->exec("UPDATE work_assignments SET started_at=NOW(), timer_resumed_at=NOW(), timer_accumulated_seconds=30 WHERE id=$t1");
    $pdo->exec("UPDATE work_assignments SET priority='high', reference_link='https://example.com/brief', work_date=DATE_SUB(CURDATE(),INTERVAL 1 DAY) WHERE id=$t1");
    $newDepartment = (int) val('SELECT id FROM departments WHERE id<>? ORDER BY id LIMIT 1', [$dept]);
    $pdo->prepare('UPDATE employee_profiles SET department_id=? WHERE user_id=?')->execute([$newDepartment, $sita]);
    $pdo->prepare("INSERT INTO client_requirements (client_id,department_id,title,brief,due_date,status,created_by) VALUES (?,?,'Poster request','Poster brief',CURDATE(),'in_progress',?)")->execute([$clientId, $dept, $kiran]);
    $requestId = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE work_assignments SET requirement_id=? WHERE id=?')->execute([$requestId, $t1]);
    $pdo->prepare('INSERT INTO requirement_assignments (requirement_id,employee_id,assigned_by) VALUES (?,?,?)')->execute([$requestId, $ravi, $md]);

    $result = $admin->post($formPath, $transfer);
    ok($result['status'] === 303, 'unfinished task with a report can be reassigned');
    $newTask = (int) val('SELECT id FROM work_assignments WHERE reassigned_from_id=? AND employee_id=? AND deleted_at IS NULL', [$t1, $sita]);
    $dashboard = $admin->req('admin-dashboard.php')['body'];
    ok(str_contains($dashboard, 'Recent task reassignment remarks')
        && str_contains($dashboard, 'From <strong>Ravi Kumar</strong> to <strong>Sita Devi</strong>')
        && str_contains($dashboard, '<p class="admin-task-reassignment-remark">Poster still unfinished &lt;review&gt;</p>'), 'Managing Director sees the remark and both employees directly on the dashboard');
    $assignedStatus = $admin->req($statusPath . '?employee=' . $sita)['body'];
    ok(preg_match('/<div class="st-reassignment-remark">\s*<strong>Reassignment remark for Ravi Kumar<\/strong>\s*<p>Poster still unfinished &lt;review&gt;<\/p>/', $assignedStatus) === 1, 'remark is visible on the task row outside the details dialog');
    ok($newTask && (int) val('SELECT department_id FROM work_assignments WHERE id=?', [$newTask]) === $newDepartment, 'replacement receives the task in their department');
    ok((int) val('SELECT requirement_id FROM work_assignments WHERE id=?', [$newTask]) === $requestId && (int) val('SELECT employee_id FROM requirement_assignments WHERE requirement_id=?', [$requestId]) === $sita && (int) val('SELECT COUNT(*) FROM requirement_assignments WHERE requirement_id=?', [$requestId]) === 1, 'client request remains linked and direct access moves to the replacement');
    ok((int) val('SELECT COUNT(*) FROM work_assignments cur JOIN work_assignments old ON old.id=cur.reassigned_from_id WHERE cur.id=? AND cur.title=old.title AND cur.client_id=old.client_id AND cur.description=old.description AND cur.work_date=old.work_date AND cur.priority=old.priority AND cur.reference_link=old.reference_link AND cur.editing_type=old.editing_type AND cur.started_at IS NULL AND cur.status=\'pending\' AND cur.time_spent_minutes=0', [$newTask]) === 1, 'same task details with fresh progress');
    ok((int) val('SELECT assignment_id FROM daily_work_entries WHERE id=?', [$priorEntryId]) === $t1 && (int) val('SELECT COUNT(*) FROM work_assignments WHERE id=? AND deleted_at IS NOT NULL AND timer_resumed_at IS NULL AND timer_accumulated_seconds>=30', [$t1]) === 1, 'original report is retained and timer stops');
    ok($names($newTask) === $names($t1) && $sitaB->req('download-assignment-files.php?id=' . $newTask)['body'] === $zip['body'], 'replacement can download all the same files');
    ok($emp->req('download-assignment-files.php?id=' . $t1)['status'] === 404 && $emp->post('employee-assigned-work.php?task=' . $t1, $update)['status'] === 403, 'original employee can no longer open task files or submit progress');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title='1 task assigned' AND message LIKE 'Diwali poster%'", [$sita]) === 1, 'replacement receives a task notification');
    ok(!str_contains($sitaB->req('employee-assigned-work.php?task=' . $newTask)['body'], 'Poster still unfinished'), 'replacement cannot see the MD remark');
    ok($admin->post($formPath, $transfer)['status'] === 200 && (int) val('SELECT COUNT(*) FROM work_assignments WHERE reassigned_from_id=?', [$t1]) === 1, 'a stale submission cannot create a second reassignment');

    $secondTransfer = array_replace($transfer, ['id' => $newTask, 'previous_employee_id' => $sita, 'replacement_employee_id' => $ravi, 'reassignment_remark' => 'Returning to the original employee']);
    ok($admin->post($statusPath, $secondTransfer)['status'] === 303, 'task can be reassigned again');
    $history = $admin->req($statusPath . '?employee=' . $ravi)['body'];
    ok(str_contains($history, 'Reassignment history') && str_contains($history, 'Poster still unfinished &lt;review&gt;') && str_contains($history, 'Returning to the original employee'), 'MD sees both escaped remarks in the active task history');
    $dashboard = $admin->req('admin-dashboard.php')['body'];
    $olderRemarkPosition = strpos($dashboard, 'Poster still unfinished &lt;review&gt;');
    $newerRemarkPosition = strpos($dashboard, 'Returning to the original employee');
    ok($olderRemarkPosition !== false && $newerRemarkPosition !== false && $newerRemarkPosition < $olderRemarkPosition, 'dashboard shows both transfers, most recent first');
    ok(!str_contains($manager->req($statusPath)['body'], 'Poster still unfinished'), 'remarks are visible only to the MD');
    ok(!str_contains($manager->req('manager-dashboard.php')['body'], 'Poster still unfinished'), 'manager dashboard keeps reassignment remarks private');

    echo "Reassignment remarks on the former employee's attendance calendar\n";
    $remarkDate = val('SELECT DATE(created_at) FROM work_assignments WHERE id=?', [$newTask]);
    $workDate = val('SELECT work_date FROM work_assignments WHERE id=?', [$t1]);
    $calendarUrl = static fn(int $employee, string $date): string => 'employee-attendance.php?employee=' . $employee . '&month=' . substr($date, 0, 7);
    $calendarCell = static function (string $body, string $date): string {
        preg_match('/<article id="attendance-' . preg_quote($date, '/') . '".*?<\/article>/s', $body, $match);
        return $match[0] ?? '';
    };
    $raviCalendar = $calendarUrl($ravi, $remarkDate);
    $attendanceForm = ['attendance_date' => $remarkDate, 'attendance_mark' => 'present', 'attendance_remark' => 'Attendance confirmed'];
    ok($admin->post($raviCalendar, $attendanceForm)['status'] === 303, 'MD can add an attendance note on the same date');
    $raviDay = $calendarCell($admin->req($raviCalendar)['body'], $remarkDate);
    ok(substr_count($raviDay, 'class="icon-button am-remark-eye"') === 1
        && str_contains($raviDay, 'id="attendance-remark-' . $remarkDate . '" hidden')
        && str_contains($raviDay, 'data-attendance-day-remark>Attendance confirmed</p>')
        && str_contains($raviDay, 'Task reassignment · Diwali poster')
        && str_contains($raviDay, 'Poster still unfinished &lt;review&gt;')
        && !str_contains($raviDay, 'Returning to the original employee'), 'The former employee’s date has one eye icon with both remarks');
    $originalWorkDay = $calendarCell($admin->req($calendarUrl($ravi, $workDate))['body'], $workDate);
    ok($originalWorkDay !== '' && !str_contains($originalWorkDay, 'Poster still unfinished'), 'Calendar uses the date the remark was saved instead of the original task date');
    $sitaDay = $calendarCell($admin->req($calendarUrl($sita, $remarkDate))['body'], $remarkDate);
    ok(str_contains($sitaDay, 'Returning to the original employee') && !str_contains($sitaDay, 'Poster still unfinished'), 'Each reassignment appears on the calendar of the employee it was moved from');

    $currentTask = (int) val('SELECT id FROM work_assignments WHERE reassigned_from_id=? AND deleted_at IS NULL', [$newTask]);
    $thirdTransfer = array_replace($transfer, ['id' => $currentTask, 'reassignment_remark' => 'Handed back for final changes']);
    ok($admin->post($statusPath, $thirdTransfer)['status'] === 303, 'MD can record a second reassignment remark for the same employee that day');
    $raviDay = $calendarCell($admin->req($raviCalendar)['body'], $remarkDate);
    ok(str_contains($raviDay, 'Poster still unfinished &lt;review&gt;') && str_contains($raviDay, 'Handed back for final changes'), 'The eye icon includes every same-day reassignment remark');

    $ownCalendar = $emp->req('employee-attendance.php?month=' . substr($remarkDate, 0, 7))['body'];
    ok(str_contains($ownCalendar, 'Attendance confirmed') && !str_contains($ownCalendar, 'Poster still unfinished'), 'Employee sees the attendance note and cannot see the private reassignment remark');
    $pdo->prepare("INSERT INTO employee_page_access (user_id,feature,granted_by) VALUES (?,'attendance',?)")->execute([$ravi, $md]);
    ok(!str_contains($emp->req($raviCalendar)['body'], 'Poster still unfinished'), 'Delegated attendance access does not expose private reassignment remarks');
    echo "\nAll $checks checks passed.\n";
} finally {
    if ($process) { proc_terminate($process); proc_close($process); }
    try { foreach ($pdo->query("SELECT file_path FROM `$database`.work_assignment_attachments")->fetchAll(PDO::FETCH_COLUMN) as $fp) @unlink(dirname(__DIR__) . '/includes/' . $fp); } catch (Throwable $e) {}
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
    foreach ($tmp as $f) @unlink($f);
}
