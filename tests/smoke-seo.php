<?php
declare(strict_types=1);
// Monthly SEO reporting, private daily work PDFs and client briefs.
if (PHP_SAPI !== 'cli') exit;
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
}
try {
    portal_install($pdo, $database);
    portal_install($pdo, $database);
    ok((int) val('SELECT MAX(version) FROM portal_schema_versions') === PORTAL_SCHEMA_VERSION, 'schema installed at v' . PORTAL_SCHEMA_VERSION);
    $hash = password_hash('Secret123!', PASSWORD_DEFAULT);
    $insertUser = $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES (?,?,?,?,0)");
    foreach (['md'=>'admin', 'manager'=>'manager', 'seo'=>'employee', 'social'=>'employee', 'client'=>'client', 'other'=>'client'] as $name => $role) {
        $insertUser->execute([ucfirst($name), $name, $hash, $role]);
        $ids[$name] = (int) $pdo->lastInsertId();
    }
    foreach (['seo'=>'seo', 'social'=>'social_media'] as $name => $code) {
        $pdo->prepare("INSERT INTO employee_profiles (user_id,department_id,designation,joining_date) VALUES (?,?,'Specialist',CURDATE())")
            ->execute([$ids[$name],val('SELECT id FROM departments WHERE code=?', [$code])]);
    }
    foreach (['client'=>'Kiran Foods', 'other'=>'Studio North'] as $name => $label) {
        $pdo->prepare("INSERT INTO clients (client_name,website_url,logo_path,is_active,created_by,user_id) VALUES (?,'','',1,?,?)")
            ->execute([$label,$ids['md'],$ids[$name]]);
        $clients[$name] = (int) $pdo->lastInsertId();
    }
    $clientId = $clients['client'];
    $pdo->prepare("INSERT INTO client_social_links (client_id,platform_name,url) VALUES (?,'Instagram','https://example.com/')")->execute([$clientId]);
    $platform = (int) $pdo->lastInsertId();
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($sock, false); fclose($sock);
    $env = getenv(); foreach ($config as $k => $v) $env['BHAVI_' . strtoupper($k)] = (string) $v; $env['BHAVI_APP_ENV'] = 'local'; $env['BHAVI_DB_NAME'] = $database;
    $log = tempnam(sys_get_temp_dir(), 'bl'); $tmp[] = $log;
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'display_errors=1', '-d', 'error_reporting=E_ALL', '-S', $addr, '-t', dirname(__DIR__)], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__), $env);
    for ($i = 0; $i < 50 && !@stream_socket_client('tcp://' . $addr, $e1, $e2, 0.1); $i++) usleep(100000);
    $base = 'http://' . $addr;
    $mk = function (string $name, string $data) use (&$tmp): CURLFile { $p = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aw' . bin2hex(random_bytes(4)) . '-' . $name; file_put_contents($p, $data); $tmp[] = $p; return new CURLFile($p, '', $name); };
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    foreach ($ids as $name => $userId) {
        $b[$name] = new B($base);
        $home[$name] = $b[$name]->login($name, 'Secret123!')['body'];
    }
    ['md'=>$md, 'seo'=>$seo, 'social'=>$social, 'manager'=>$manager, 'client'=>$client, 'other'=>$other] = $b;
    $briefs = 'seo-client-briefs.php';
    $reports = 'seo-reports.php';
    $daily = 'employee-daily-work.php';
    ok(str_contains($home['seo'], $briefs) && str_contains($home['md'], $reports) && !str_contains($home['social'], $reports), 'Sidebars follow employee department');
    ok($social->req($reports)['status'] === 403 && $manager->req($reports)['status'] === 403 && $client->req($briefs)['status'] === 403, 'Restricted pages reject other roles');
    $brief = ['client_id'=>$clientId, 'reply_to_comments'=>'1', 'seo_enabled'=>'1', 'monthly_blogs'=>'4', 'monthly_newsletters'=>'2', 'seo_brief'=>'Internal <instructions>'];
    ok($seo->post($briefs, $brief)['status'] === 403, 'SEO employees cannot change a brief');
    ok($md->post($briefs, $brief)['status'] === 303 && (int) val('SELECT monthly_blogs FROM clients WHERE id=?', [$clientId]) === 4, 'MD saves a brief and updates the client blog target');
    ok(str_contains($md->req($briefs.'?client_id='.$clientId)['body'], 'Update brief') && str_contains($seo->req($briefs)['body'], 'Internal &lt;instructions&gt;'), 'MD and SEO can read the saved brief');
    ok($md->post($briefs, ['monthly_blogs'=>'-1'] + $brief)['status'] === 200, 'Negative monthly counts rejected');
    unset($brief['reply_to_comments']);
    $md->post($briefs, $brief);
    ok((int) val('SELECT COUNT(*) FROM clients WHERE id=? AND reply_to_comments=0 AND seo_enabled=1 AND monthly_newsletters=2', [$clientId]) === 1, 'Checkboxes and newsletter count persist');

    $file = $mk('work.pdf', $pdf);
    $bad = $mk('fake.pdf', 'not a PDF');
    $task = ['action'=>'save_entry', 'task_title'=>'Keyword review', 'task_status'=>'completed', 'remark'=>'Done', 'client_id'=>$clientId, 'work_type'=>'keyword_research'];
    ok(str_contains($seo->req($daily)['body'], 'name="work_pdf"'), 'Daily work form includes PDF upload');
    ok($seo->post($daily, $task + ['work_pdf'=>$bad])['status'] === 200 && !val('SELECT COUNT(*) FROM daily_work_entries'), 'Invalid PDFs roll back daily work');
    ok($seo->post($daily, $task + ['work_pdf'=>$file])['status'] === 303, 'SEO employee submits a daily PDF');
    $entryId = (int) val('SELECT id FROM daily_work_entries');
    $sheetId = (int) val('SELECT submission_id FROM daily_work_entries');
    $dailyPdf = 'daily-work-pdf.php?id=' . $entryId;
    ok(str_contains($seo->req('employee-work-history.php')['body'], $dailyPdf) && str_contains($manager->req('manager-work-details.php?id='.$sheetId)['body'], $dailyPdf), 'Employee history and manager report link to the PDF');
    ok($seo->post($daily, $task + ['entry_id'=>$entryId])['status'] === 303 && $seo->req($dailyPdf)['body'] === $pdf && $md->req($dailyPdf)['body'] === $pdf, 'A text-only edit keeps the PDF for owner and MD');
    ok($social->req($dailyPdf)['status'] === 404 && $client->req($dailyPdf)['status'] === 403, 'Other employees and clients cannot read private daily files');
    $key = val('SELECT pdf_key FROM daily_work_entries WHERE id=?', [$entryId]);
    $newFile = $mk('revised.pdf', $pdf . "\n");
    ok($seo->post($daily, $task + ['entry_id'=>$entryId,'work_pdf'=>$newFile])['status'] === 303 && !is_file(dirname(__DIR__) . '/storage/work-pdfs/' . $key . '.bin') && $manager->req($dailyPdf)['body'] === $pdf . "\n", 'Replacement removes the previous PDF after save');
    $batch = ['action'=>'save_social_tasks', 'task_count'=>2, 'work_pdf[4]'=>$file];
    foreach ([0,4] as $i) {
        foreach (['client_id'=>$clientId, 'work_type'=>'poster', 'item_count'=>1] as $field=>$value) {
            $batch["tasks[$i][$field]"] = $value;
        }
        $batch["tasks[$i][platforms][]"] = $platform;
    }
    ok($social->post($daily, ['work_pdf[0]'=>$file, 'work_pdf[4]'=>$bad] + $batch)['status'] === 200 && !val("SELECT COUNT(*) FROM daily_work_entries WHERE work_type='poster'"), 'A bad PDF cancels the entire social batch');
    ok($social->post($daily, $batch)['status'] === 303 && (int) val("SELECT row_order FROM daily_work_entries WHERE work_type='poster' AND pdf_name='work.pdf'") === 2, 'PDF follows its own social task even after removing a row');

    $report = ['action'=>'submit', 'client_id'=>$clientId, 'report_month'=>'2026-03', 'future_plan'=>'Improve local search', 'result_days'=>'30', 'report_pdf'=>$file];
    ok($seo->post($reports, ['result_days'=>''] + $report)['status'] === 200 && $seo->post($reports, ['report_month'=>'2026-13'] + $report)['status'] === 200, 'Results and valid month required');
    ok($seo->post($reports, ['report_pdf'=>$bad] + $report)['status'] === 200 && !val('SELECT COUNT(*) FROM seo_monthly_reports'), 'Invalid SEO PDF rejected');
    ok($seo->post($reports, $report)['status'] === 303 && $seo->post($reports, $report)['status'] === 200, 'Only one report per client per month');
    $id = (int) val('SELECT id FROM seo_monthly_reports');
    $pdfUrl = $reports . '?pdf=' . $id;
    $notice = val('SELECT id FROM notifications WHERE recipient_id=? AND seo_report_id=?', [$ids['md'], $id]);
    ok($md->req('notification-open.php?id='.$notice)['headers']['location'] === $reports.'?report_id='.$id && str_contains($md->req($reports)['body'], 'Improve local search'), 'MD notification opens the submitted report');
    ok($md->req($pdfUrl)['body'] === $pdf && $client->req($pdfUrl)['status'] === 404, 'Pending report is private');
    $review = ['report_id'=>$id, 'revision'=>'1'];
    ok($seo->post($reports, ['action'=>'approve'] + $review)['status'] === 403 && $md->post($reports, ['action'=>'send'] + $review)['status'] === 200, 'Only MD can approve, sending requires approval');
    $edit = $review + $report;
    unset($edit['report_pdf']);
    ok($seo->post($reports.'?edit='.$id, $edit)['status'] === 303 && $md->post($reports, ['action'=>'approve'] + $review)['status'] === 200, 'A stale review cannot approve a changed report');
    $review['revision'] = '2';
    ok($md->post($reports, ['action'=>'approve'] + $review)['status'] === 303 && $client->req($pdfUrl)['status'] === 404 && !str_contains($client->req($reports)['body'], 'Improve local search'), 'Approval does not send a report');
    $review['revision'] = '3';
    ok($seo->post($reports, $review + $report)['status'] === 200 && $md->post($reports, ['action'=>'send'] + $review)['status'] === 303, 'Approved version is locked and MD can send');
    ok($md->post($reports, ['action'=>'send'] + $review)['status'] === 200 && (int) val('SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND seo_report_id=?', [$ids['client'],$id]) === 1, 'Duplicate send does not notify twice');
    ok($client->req($pdfUrl . '&download=1')['body'] === $pdf && $other->req($pdfUrl)['status'] === 404 && $other->req($reports.'?report_id='.$id)['status'] === 404, 'Only the intended client can download the sent PDF');
    $view = $client->req($reports.'?month=2026-03')['body'];
    ok(str_contains($view, 'Improve local search') && str_contains($view, '30 days') && !str_contains($view, 'Internal &lt;instructions&gt;') && str_contains($client->req('client-reports.php?month=2026-03')['body'], 'March 2026 SEO Report'), 'Client sees released plan, expected days and link in work reports');
    $april = ['report_month'=>'2026-04', 'result_days'=>'', 'result_reason'=>'Waiting for indexing'] + $report;
    ok($seo->post($reports, $april)['status'] === 303 && $seo->post($reports, ['client_id'=>$clients['other']] + $report)['status'] === 303, 'Reason without days, another month and another client allowed');
    $sent = $seo->req($reports.'?client_id='.$clientId.'&status=sent')['body'];
    ok(str_contains($sent, 'March 2026 · Kiran Foods') && !str_contains($sent, 'Waiting for indexing') && !str_contains($sent, 'March 2026 · Studio North'), 'Client filter shows sent months separately');
    ok(str_contains($md->req($reports.'?client_id='.$clientId.'&month=2026-04')['body'], 'Waiting for indexing') && !str_contains($client->req($reports)['body'], 'Waiting for indexing'), 'MD sees reason while unsent month stays hidden');
    $aprilId = (int) val("SELECT id FROM seo_monthly_reports WHERE report_month='2026-04-01'");
    $aprilReview = ['report_id'=>$aprilId,'action'=>'approve','revision'=>'1'];
    ok($md->post($reports, $aprilReview)['status'] === 303 &&
        $md->post($reports, ['action'=>'reopen','revision'=>'2'] + $aprilReview)['status'] === 303 &&
        str_contains($seo->req($reports.'?edit='.$aprilId)['body'], 'Edit pending report'), 'Reopening restores author editing before delivery');
    $piece = $seo->post('upload-chunk.php', ['upload_id'=>bin2hex(random_bytes(16)), 'offset'=>'0', 'size'=>strlen($pdf), 'name'=>'piece.pdf', 'chunk'=>$file]);
    $token = json_decode($piece['body'], true)['token'];
    unset($april['report_pdf']);
    $retry = ['report_id'=>$aprilId, 'revision'=>'3', '__chunked_files'=>[$token.'|report_pdf']] + $april;
    ok($seo->post($reports.'?edit='.$aprilId, $retry)['status'] === 303 &&
        val('SELECT pdf_name FROM seo_monthly_reports WHERE id=?', [$aprilId]) === 'piece.pdf' &&
        $md->req($reports.'?pdf='.$aprilId)['body'] === $pdf, 'Chunk upload can replace a pending report PDF');
    ok($md->post($reports, ['revision'=>'4'] + $aprilReview)['status'] === 303, 'Revised report can be approved again');
    $pdo->prepare("UPDATE clients SET user_id=NULL WHERE id=?")->execute([$clientId]);
    $blocked = $md->post($reports, ['action'=>'send','revision'=>'5'] + $aprilReview);
    ok(str_contains($blocked['body'], 'active client login') && !val('SELECT sent_at FROM seo_monthly_reports WHERE id=?', [$aprilId]), 'A missing login cannot produce a false sent date');
    ok($md->post('manager-dailywork.php', ['action'=>'delete_submission','id'=>$sheetId])['status'] === 303 && $seo->req($dailyPdf)['status'] === 404, 'Deleting a daily submission removes access to its PDF');
    echo "All $checks checks passed.\n";
} finally {
    if ($process) { proc_terminate($process); proc_close($process); }
    foreach (['daily_work_entries', 'seo_monthly_reports'] as $table) {
        try {
            foreach ($pdo->query("SELECT pdf_key FROM `$database`.`$table` WHERE pdf_key IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $key) {
                @unlink(dirname(__DIR__) . '/storage/work-pdfs/' . $key . '.bin');
            }
        } catch (Throwable $e) {}
    }
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
    foreach ($tmp as $f) @unlink($f);
}
