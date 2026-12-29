<?php
declare(strict_types=1);
// Smoke test: monthly client meeting (countdown, client request, MD change for 1 / N months / permanent),
// shoots only, quotations → invoice, GST per service, bank account per invoice, chat with clients and
// mixed groups, and the one-file-per-box upload on Request work.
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
        if ($status >= 500 || str_contains((string) $body, 'Fatal error') || str_contains((string) $body, 'Warning:') || str_contains((string) $body, 'Deprecated:') || str_contains((string) $body, 'Notice:')) throw new RuntimeException("$path returned $status: " . substr(strip_tags((string) $body), 0, 900));
        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }
    public function post(string $path, array $data): array { return $this->req($path, array_merge(['csrf' => $this->csrf], $data)); }
    public function login(string $u, string $p): array { $this->req('login.php'); $r = $this->post('authenticate.php', ['username' => $u, 'password' => $p]); ok($r['status'] === 303, "login $u"); return $this->req($r['headers']['location']); }
}
try {
    portal_install($pdo, $database);
    ok((int) val('SELECT MAX(version) FROM portal_schema_versions') === PORTAL_SCHEMA_VERSION, 'schema installed at v' . PORTAL_SCHEMA_VERSION);
    $hash = password_hash('Secret123!', PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES ('Boss MD','md',?,'admin',0),('Ravi Kumar','ravi',?,'employee',0),('Kiran Foods','kiran',?,'client',0)")->execute([$hash, $hash, $hash]);
    $md = (int) val("SELECT id FROM users WHERE username='md'"); $ravi = (int) val("SELECT id FROM users WHERE username='ravi'"); $kiran = (int) val("SELECT id FROM users WHERE username='kiran'");
    $dept = (int) val('SELECT id FROM departments ORDER BY id LIMIT 1');
    $pdo->prepare("INSERT INTO employee_profiles (user_id,department_id,designation,joining_date) VALUES (?,?,'Designer',CURDATE())")->execute([$ravi, $dept]);
    $pdo->prepare("INSERT INTO clients (client_name,website_url,logo_path,is_active,created_by,user_id,package,payment_total,client_type,whatsapp,contact_person) VALUES ('Kiran Foods','','',1,?,?,'200000',200000,'premium','9876543210','Kiran')")->execute([$md, $kiran]);
    $kc = (int) val("SELECT id FROM clients WHERE client_name='Kiran Foods'");
    $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES ('Mona Manager','mona',?,'manager',0)")->execute([$hash]);
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($sock, false); fclose($sock);
    $env = getenv(); foreach ($config as $k => $v) $env['BHAVI_' . strtoupper($k)] = (string) $v; $env['BHAVI_APP_ENV'] = 'local'; $env['BHAVI_DB_NAME'] = $database;
    $log = tempnam(sys_get_temp_dir(), 'bl'); $tmp[] = $log;
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'display_errors=1', '-d', 'error_reporting=E_ALL', '-S', $addr, '-t', dirname(__DIR__)], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__), $env);
    for ($i = 0; $i < 50 && !@stream_socket_client('tcp://' . $addr, $e1, $e2, 0.1); $i++) usleep(100000);
    $base = 'http://' . $addr;

    echo "Monthly meeting on the client form\n";
    $admin = new B($base); $admin->login('md', 'Secret123!');
    $form = $admin->req('admin-add-client.php?id=' . $kc);
    ok(str_contains($form['body'], 'name="meeting_date"') && str_contains($form['body'], 'Monthly meeting'), 'client form has the monthly meeting section');
    $target = strtotime('+3 days'); $day = (int) date('j', $target);
    $fields = ['client_profile' => '1', 'client_name' => 'Kiran Foods', 'website_url' => '', 'industry' => 'Food & restaurants', 'contact_person' => 'Kiran', 'phone' => '9876543210', 'whatsapp' => '9876543210', 'city' => 'Kakinada', 'services' => ['social_media'], 'starting_date' => date('Y-m-d'), 'payment_total' => '200000', 'billing_cycle' => 'monthly', 'client_status' => 'active', 'monthly_reels' => '4', 'monthly_posters' => '8', 'monthly_carousels' => '0', 'monthly_blogs' => '0', 'login_username' => 'kiran', 'meeting_date' => date('Y-m-d', $target), 'meeting_time' => '11:30', 'meeting_mode' => 'google_meet', 'meeting_place' => 'https://meet.google.com/abc-defg-hij'];
    $r = $admin->post('admin-add-client.php?id=' . $kc, $fields);
    if ($r['status'] !== 303 && preg_match('/class="alert error"[^>]*>(.*?)</s', $r['body'], $em)) echo '    error: ' . strip_tags($em[1]) . "\n";
    ok($r['status'] === 303 && (int) val('SELECT meeting_day FROM clients WHERE id=?', [$kc]) === $day && val('SELECT meeting_time FROM clients WHERE id=?', [$kc]) === '11:30:00', 'meeting day and time saved');
    $r = $admin->post('admin-add-client.php?id=' . $kc, ['meeting_date' => '2026-02-40', 'meeting_time' => '11:30'] + $fields);
    ok(str_contains($r['body'], 'valid monthly meeting date'), 'invalid meeting date rejected');
    $prof = $admin->req('client-profile.php?id=' . $kc);
    ok(str_contains($prof['body'], '3 days to go') && str_contains($prof['body'], 'Monthly meeting') && str_contains($prof['body'], date('d-m-Y', $target)), 'client details show next meeting and countdown');

    echo "Client sees the countdown and asks to move the meeting\n";
    $client = new B($base); $dash = $client->login('kiran', 'Secret123!');
    ok(str_contains($dash['body'], 'Your next monthly meeting') && str_contains($dash['body'], date('d-m-Y', $target)) && str_contains($dash['body'], 'days to go'), 'client dashboard shows countdown');
    ok(str_contains($dash['body'], 'Join Google Meet'), 'Google Meet link on dashboard');
    ok(str_contains($dash['body'], 'Change meeting date') && str_contains($dash['body'], 'name="back" value="client-dashboard.php"') && str_contains($dash['body'], 'Send to Managing Director'), 'dashboard card has Change meeting date form');
    $cardDate = date('Y-m-d', strtotime('+6 days'));
    $r = $client->post('client-monthly-meeting.php', ['action' => 'request_change', 'back' => 'client-dashboard.php', 'new_date' => $cardDate, 'new_time' => '15:00', 'scope' => 'once', 'reason' => 'Card request']);
    ok($r['status'] === 303 && str_starts_with($r['headers']['location'] ?? '', 'client-dashboard.php') && (int) val("SELECT COUNT(*) FROM client_meeting_changes WHERE reason='Card request' AND status='pending'") === 1, 'request from the card is saved and goes back to the dashboard');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title LIKE 'Monthly meeting change requested%' AND message LIKE '%Card request%'", [$md]) === 1, 'Managing Director is notified');
    $mdDash = $admin->req('admin-dashboard.php');
    ok(str_contains($mdDash['body'], 'Change requests from clients') && str_contains($mdDash['body'], 'Card request'), 'request shows on the MD dashboard');
    $dash = $client->req('client-dashboard.php');
    ok(str_contains($dash['body'], 'is waiting for the Managing Director') && str_contains($dash['body'], 'Change my request'), 'client sees it is waiting');
    $r = $client->post('client-monthly-meeting.php', ['action' => 'request_change', 'back' => 'client-dashboard.php', 'new_date' => $cardDate, 'new_time' => '15:00', 'scope' => 'once', 'reason' => '']);
    ok($r['status'] === 303 && str_contains($r['headers']['location'] ?? '', 'client-dashboard.php#mm-change-open'), 'error goes back to the card');
    // Availability calendar: a day the MD has another client is red and cannot be asked for.
    $pdo->prepare("INSERT INTO clients (client_name,website_url,logo_path,is_active,created_by,package,payment_total,client_type) VALUES ('Secret Other Co','','',1,?,'1',1,'premium')")->execute([$md]);
    $oc = (int) val("SELECT id FROM clients WHERE client_name='Secret Other Co'");
    $busyDay = date('Y-m-d', strtotime('+8 days'));
    $r = $admin->post('client-meeting-form.php', ['client_id' => (string) $oc, 'title' => 'Other shoot', 'shoot_type' => 'our_team', 'shoot_at' => $busyDay . 'T10:00', 'shoot_place' => 'Studio']);
    ok($r['status'] === 303, 'another client has a shoot that day');
    $dash = $client->req('client-dashboard.php');
    ok(str_contains($dash['body'], 'data-mm-cal') && str_contains($dash['body'], 'class="is-busy" data-date="' . $busyDay . '"') && str_contains($dash['body'], 'class="is-free" data-date="' . date('Y-m-d', strtotime('+9 days')) . '"') && !str_contains($dash['body'], 'Secret Other Co'), 'calendar: busy day red, free day green, other client not named');
    ok(str_contains($client->req('client-monthly-meeting.php')['body'], 'class="is-busy" data-date="' . $busyDay . '"'), 'calendar on the Monthly meeting page too');
    $before = (int) val("SELECT COUNT(*) FROM client_meeting_changes WHERE status='pending'");
    $r = $client->post('client-monthly-meeting.php', ['action' => 'request_change', 'back' => 'client-dashboard.php', 'new_date' => $busyDay, 'new_time' => '15:00', 'scope' => 'once', 'reason' => 'Busy day try']);
    $back = $client->req('client-dashboard.php');
    ok(str_contains($r['headers']['location'] ?? '', '#mm-change-open') && str_contains($back['body'], 'is not available') && (int) val("SELECT COUNT(*) FROM client_meeting_changes WHERE status='pending'") === $before && !val("SELECT COUNT(*) FROM client_meeting_changes WHERE reason='Busy day try'"), 'request for a red day is refused');
    $pdo->exec('DELETE FROM client_engagements WHERE client_id=' . $oc); $pdo->exec('DELETE FROM clients WHERE id=' . $oc);
    $pdo->exec("DELETE FROM client_meeting_changes WHERE reason='Card request'"); $pdo->exec("DELETE FROM notifications WHERE message LIKE '%Card request%'");
    $pd = $client->req('client-details.php');
    ok(str_contains($pd['body'], 'Every month on the'), 'project details show the monthly rule');

    echo "Website Details settings and client profiles\n";
    $profileForm = 'admin-add-client.php?id=' . $kc;
    $profileUrl = 'client-profile.php?id=' . $kc;
    ok(str_contains($admin->req('website-details.php')['body'], 'Website Details'), 'Website Details is available to the Managing Director');
    $singlePage = ['preset_key' => 'single_page', 'page_count' => '1', 'rate' => '10500', 'description' => 'Landing page'];
    $multiPage = ['preset_key' => 'multiple_page', 'page_count' => '6', 'rate' => '18500.50', 'description' => 'Six-page company website'];
    $mobileApp = ['preset_key' => 'mobile_app', 'name' => 'Customer App', 'platform' => 'android_ios', 'rate' => '0', 'description' => 'Booking and reminders'];
    $software = ['preset_key' => 'software', 'name' => 'Stock Manager', 'rate' => '23000', 'description' => 'Inventory and reports'];
    ok($admin->post('website-details.php', $singlePage)['status'] === 303 && $admin->post('website-details.php', $multiPage)['status'] === 303, 'Single Page and Multiple Page defaults save independently');
    ok($admin->post('website-details.php?service=mobile_app', $mobileApp)['status'] === 303 && $admin->post('website-details.php?service=software', $software)['status'] === 303, 'App and software defaults save');
    ok($admin->post('website-details.php', ['page_count' => '1'] + $multiPage)['status'] === 200 && (int) val("SELECT page_count FROM client_development_presets WHERE preset_key='multiple_page'") === 6, 'invalid Multiple Page count leaves the previous settings intact');
    $addClient = $admin->req('admin-add-client.php')['body'];
    ok(str_contains($addClient, 'Six-page company website') && str_contains($addClient, 'Booking and reminders') && str_contains($addClient, 'Stock Manager'), 'Add client receives saved defaults for each development service');
    ok($admin->post($profileForm, [
        'services' => ['social_media', 'website'], 'client_type' => 'premium', 'client_status' => 'on_hold',
        'domain_name' => 'example.test', 'social_links' => [['platform' => 'Instagram', 'url' => 'https://instagram.com/example']],
        'payments' => [['amount' => '1000', 'date' => date('Y-m-d')]], 'payment_request_key' => bin2hex(random_bytes(16)),
    ] + $fields)['status'] === 303, 'legacy Website selection and Normal fields save');
    $legacyDetails = $client->req('client-details.php')['body'];
    ok(str_contains($legacyDetails, 'Development services') && str_contains($legacyDetails, 'Rate not set') && str_contains($legacyDetails, '₹2,00,000'), 'legacy Website shows as a service with the package amount still visible');
    $websiteFields = array_diff_key($fields, array_flip(['services', 'client_status', 'monthly_reels', 'monthly_posters', 'monthly_carousels', 'monthly_blogs', 'meeting_date', 'meeting_time', 'meeting_mode', 'meeting_place']));
    ok($admin->post($profileForm, [
        'client_category' => 'website',
        'development_services' => ['website', 'mobile_app', 'software'],
        'website_page_type' => 'multiple_page',
        'development_rates' => ['website' => '18500.50', 'mobile_app' => '0', 'software' => ''],
        'development_details' => ['website' => ['page_count' => '6'], 'mobile_app' => ['platform' => 'android_ios', 'name' => 'Customer App'], 'software' => ['name' => 'Stock Manager']],
    ] + $websiteFields)['status'] === 303, 'development services and rates save with the short Website form');
    ok(val("SELECT CONCAT(client_status,'|',client_type,'|',domain_name,'|',monthly_reels,'|',meeting_day,'|',paid_amount) FROM clients WHERE id=?", [$kc]) === 'on_hold|premium|example.test|4|' . $day . '|1000.00' && (int) val('SELECT COUNT(*) FROM client_social_links WHERE client_id=?', [$kc]) === 1, 'saving Website preserves Normal details, meeting and existing payment');
    $websiteForm = $admin->req($profileForm)['body'];
    ok(str_contains($websiteForm, 'data-normal-only data-project-only hidden disabled') && str_contains($websiteForm, 'data-client-login>') && str_contains($websiteForm, 'id="saved-payments" hidden'), 'Website form shows Client login and hides Normal fields and payment history');
    ok(preg_match('/id="saved-payments">\s*<details/', $admin->req($profileForm . '&payments=1')['body']) === 1, 'payment history stays available from an explicit management link');
    ok($admin->post('website-details.php', ['page_count' => '8', 'rate' => '20000'] + $multiPage)['status'] === 303, 'Multiple Page defaults can be updated after a client is saved');
    foreach ([$admin->req($profileUrl), $client->req('client-details.php')] as $profile) {
        ok($profile['status'] === 200 && preg_match('/<dt>\s*Website\s*<small>Multiple Page · 6 pages<\/small>\s*<\/dt>\s*<dd>₹18,500\.50<\/dd>/u', $profile['body']) === 1, 'profile keeps the client website type, page count and rate after defaults change');
        ok(preg_match('/<dt>\s*Mobile App\s*<small>Customer App · Android &amp; iOS<\/small>\s*<\/dt>\s*<dd>₹0<\/dd>/u', $profile['body']) === 1 && str_contains($profile['body'], 'Stock Manager') && str_contains($profile['body'], 'Rate not set'), 'profile shows app and software details with their saved rates');
    }
    $profileEmployee = new B($base); $profileEmployee->login('ravi', 'Secret123!');
    ok($profileEmployee->req('website-details.php')['status'] === 403 && $client->req('website-details.php')['status'] === 403, 'website settings are available only to staff');
    ok(!str_contains($profileEmployee->req($profileUrl)['body'], '₹18,500.50'), 'employee profile access does not reveal development rates');

    $mp = $client->req('client-monthly-meeting.php');
    ok(str_contains($mp['body'], 'Request a change') && str_contains($mp['body'], 'For some months'), 'client change form');
    $newDate = date('Y-m-d', strtotime('+5 days'));
    $r = $client->post('client-monthly-meeting.php', ['action' => 'request_change', 'new_date' => $newDate, 'new_time' => '16:00', 'scope' => 'once', 'reason' => '']);
    ok(str_contains($r['body'], 'is required') || str_contains($r['body'], 'Reason') , 'reason required');
    $r = $client->post('client-monthly-meeting.php', ['action' => 'request_change', 'new_date' => $newDate, 'new_time' => '16:00', 'scope' => 'once', 'reason' => 'Emergency work that day']);
    ok($r['status'] === 303 && (int) val("SELECT COUNT(*) FROM client_meeting_changes WHERE status='pending'") === 1, 'request saved as pending');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title LIKE 'Monthly meeting change requested%'", [$md]) === 1, 'MD notified');

    echo "MD approves; changes for N months and permanently\n";
    $list = $admin->req('client-monthly-meeting.php');
    ok(str_contains($list['body'], 'Emergency work that day') && str_contains($list['body'], 'Approve'), 'MD sees the request');
    $cid = (int) val("SELECT id FROM client_meeting_changes WHERE status='pending'");
    $r = $admin->post('client-monthly-meeting.php', ['action' => 'decide', 'id' => (string) $cid, 'decision' => 'approve', 'decision_note' => 'OK']);
    ok($r['status'] === 303 && val('SELECT status FROM client_meeting_changes WHERE id=?', [$cid]) === 'approved', 'request approved');
    $cp = $admin->req('client-monthly-meeting.php?client=' . $kc);
    $expectNext = date('Y-m', strtotime($newDate)) === date('Y-m', $target) ? date('d-m-Y', strtotime($newDate)) : date('d-m-Y', $target);
    ok(str_contains($cp['body'], $expectNext) && str_contains($cp['body'], 'Moved'), 'next meeting moved for that month only');
    ok((int) val('SELECT meeting_day FROM clients WHERE id=?', [$kc]) === $day, 'usual day unchanged by a one-month change');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title='Monthly meeting change approved'", [$kiran]) === 1, 'client told about approval');
    $r = $admin->post('client-monthly-meeting.php', ['action' => 'change', 'client_id' => (string) $kc, 'new_date' => date('Y-m-10', strtotime('first day of next month')), 'new_time' => '10:00', 'scope' => 'months', 'months' => '5', 'reason' => 'MD travelling', 'notify' => '1']);
    ok($r['status'] === 303 && (int) val("SELECT months FROM client_meeting_changes WHERE reason='MD travelling'") === 5, 'MD moves the meeting for 5 months');
    $cp = $admin->req('client-monthly-meeting.php?client=' . $kc);
    ok(str_contains($cp['body'], 'For 5 months'), 'five-month change listed');
    $r = $admin->post('client-monthly-meeting.php', ['action' => 'change', 'client_id' => (string) $kc, 'new_date' => date('Y-m-15', strtotime('first day of next month')), 'new_time' => '12:00', 'scope' => 'permanent', 'reason' => '']);
    ok($r['status'] === 303 && (int) val('SELECT meeting_day FROM clients WHERE id=?', [$kc]) === 15 && val('SELECT meeting_time FROM clients WHERE id=?', [$kc]) === '12:00:00', 'permanent change updates the usual day/time');
    $undo = (int) val("SELECT id FROM client_meeting_changes WHERE reason='MD travelling'");
    $r = $admin->post('client-monthly-meeting.php', ['action' => 'undo', 'id' => (string) $undo]);
    ok($r['status'] === 303 && val('SELECT status FROM client_meeting_changes WHERE id=?', [$undo]) === 'cancelled', 'temporary change can be removed');
    $r = $admin->post('client-monthly-meeting.php', ['action' => 'change', 'client_id' => (string) $kc, 'new_date' => date('Y-m-d', strtotime('-2 days')), 'new_time' => '12:00', 'scope' => 'once']);
    ok(str_contains($r['body'], 'today or a future date'), 'past date rejected');
    // Client form edit: the new date only for 3 months, then the usual 15th at 12:00 comes back.
    $ef = $admin->req('admin-add-client.php?id=' . $kc);
    ok(str_contains($ef['body'], 'name="meeting_months"') && str_contains($ef['body'], 'Usual date'), 'edit form: how many months + upcoming months list');
    $tmpDate = date('Y-m-23', strtotime('first day of next month'));
    $r = $admin->post('admin-add-client.php?id=' . $kc, ['meeting_date' => $tmpDate, 'meeting_time' => '16:00', 'meeting_scope' => 'months', 'meeting_months' => '3'] + $fields);
    $row = $pdo->query("SELECT * FROM client_meeting_changes WHERE reason='Changed on the client form'")->fetch(PDO::FETCH_ASSOC);
    ok($r['status'] === 303 && $row && (int) $row['months'] === 3 && (int) $row['meeting_day'] === 23 && $row['start_month'] === date('Y-m-01', strtotime($tmpDate)) && $row['status'] === 'approved', 'edit: new date saved for 3 months from its month');
    ok((int) val('SELECT meeting_day FROM clients WHERE id=?', [$kc]) === 15 && val('SELECT meeting_time FROM clients WHERE id=?', [$kc]) === '12:00:00', 'edit: usual date stays for after the 3 months');
    $ef = $admin->req('admin-add-client.php?id=' . $kc);
    ok(str_contains($ef['body'], date('D, d-m-Y', strtotime($tmpDate))) && str_contains($ef['body'], 'For 3 months'), 'edit form lists the changed months');
    $r = $admin->post('admin-add-client.php?id=' . $kc, ['meeting_date' => date('Y-m-d', strtotime('-40 days')), 'meeting_time' => '16:00', 'meeting_scope' => 'months', 'meeting_months' => '2'] + $fields);
    ok(str_contains($r['body'], 'today or a future meeting date'), 'edit: past date for some months rejected');

    echo "Shoots only\n";
    $sf = $admin->req('client-meeting-form.php');
    ok(str_contains($sf['body'], 'New shoot') && !str_contains($sf['body'], 'name="meeting_type"') && !str_contains($sf['body'], 'No shoot'), 'shoot form has no meeting part');
    $r = $admin->post('client-meeting-form.php', ['client_id' => (string) $kc, 'title' => 'Dec shoot', 'shoot_type' => 'our_team', 'shoot_at' => date('Y-m-d\T10:00', strtotime('+4 days')), 'shoot_place' => 'Store', 'notify' => '1']);
    ok($r['status'] === 303 && val("SELECT meeting_type FROM client_engagements WHERE title='Dec shoot'") === 'none', 'shoot saved without meeting');
    $sl = $admin->req('client-meetings.php');
    ok(str_contains($sl['body'], 'Dec shoot') && !str_contains($sl['body'], '<th>Meeting</th>'), 'shoot list has no Meeting column');
    $cs = $client->req('client-meetings.php');
    ok(str_contains($cs['body'], 'Dec shoot') && str_contains($cs['body'], 'Shoots'), 'client sees shoots');

    echo "Dashboard: client meetings & shoots
";
    $reqDate = date('Y-m-d', strtotime('+2 days'));
    $r = $client->post('client-monthly-meeting.php', ['action' => 'request_change', 'new_date' => $reqDate, 'new_time' => '17:00', 'scope' => 'once', 'reason' => 'Out of town that week']);
    ok($r['status'] === 303, 'client asks to move the monthly meeting');
    $d = $admin->req('admin-dashboard.php');
    ok(str_contains($d['body'], 'Client meetings &amp; shoots') && str_contains($d['body'], 'Change requests from clients') && str_contains($d['body'], 'Out of town that week'), 'MD dashboard shows the client change request');
    $d = $admin->req('admin-dashboard.php?mtg_from=' . date('Y-m-01', strtotime($reqDate)) . '&mtg_to=' . date('Y-m-t', strtotime($reqDate)));
    ok(preg_match('#<li class="mtg-item is-meeting is-asked">.*?Kiran Foods.*?class="mtg-change-btn" href="client-monthly-meeting.php\?client=' . $kc . '">✎ Change the date</a>.*?Out of town that week#s', $d['body']) === 1, 'that month\'s meeting shows Client asked to change + Change the date');
    $rid = (int) val("SELECT id FROM client_meeting_changes WHERE reason='Out of town that week'");
    $r = $admin->post('client-monthly-meeting.php', ['action' => 'decide', 'id' => (string) $rid, 'decision' => 'approve', 'decision_note' => '', 'back' => 'dashboard']);
    ok($r['status'] === 303 && str_contains($r['headers']['location'] ?? '', 'admin-dashboard.php') && val('SELECT status FROM client_meeting_changes WHERE id=?', [$rid]) === 'approved', 'approve from the dashboard, back to the dashboard');
    $d = $admin->req('admin-dashboard.php?mtg_from=' . $reqDate . '&mtg_to=' . $reqDate);
    ok(str_contains($d['body'], 'Kiran Foods') && str_contains($d['body'], '5:00 PM') && str_contains($d['body'], 'Moved') && !str_contains($d['body'], 'Out of town that week'), 'date filter: that day shows the moved meeting');
    $shootDay = date('Y-m-d', strtotime('+4 days'));
    $d = $admin->req('admin-dashboard.php?mtg_from=' . date('Y-m-d') . '&mtg_to=' . date('Y-m-d', strtotime('+6 days')));
    ok(str_contains($d['body'], 'Dec shoot') && str_contains($d['body'], date('l, j M Y', strtotime($shootDay))) && str_contains($d['body'], 'is-meeting') && str_contains($d['body'], 'is-shoot'), 'one week: meetings and shoots both listed');
    $d = $admin->req('admin-dashboard.php?mtg_from=' . $shootDay . '&mtg_to=' . $shootDay);
    ok(str_contains($d['body'], 'Dec shoot') && !str_contains($d['body'], '5:00 PM'), 'single day shows only that day');
    $sid = (int) val("SELECT id FROM client_engagements WHERE title='Dec shoot'");
    $client->post('client-meetings.php', ['action' => 'respond', 'id' => (string) $sid, 'response' => 'change_requested', 'client_note' => 'Please make it Sunday']);
    $d = $admin->req('admin-dashboard.php?mtg_from=' . $shootDay . '&mtg_to=' . $shootDay);
    ok(str_contains($d['body'], 'is-shoot is-asked') && str_contains($d['body'], 'href="client-meeting-form.php?id=' . $sid . '">✎ Change the date') && str_contains($d['body'], 'Please make it Sunday'), 'shoot the client wants changed shows Change the date');

    echo "One client a day
";
    $pdo->exec("INSERT INTO clients (client_name,website_url,logo_path,is_active,created_by,package,payment_total,client_type) VALUES ('Ravi Textiles','','',1," . (int) $md . ",'50000',50000,'premium')");
    $rv = (int) val("SELECT id FROM clients WHERE client_name='Ravi Textiles'");
    $check = fn(string $date, string $scope = 'permanent') => json_decode($admin->req('admin-add-client.php?id=' . $rv . '&meeting_check=' . $date . '&scope=' . $scope)['body'], true);
    $c = $check($shootDay, 'months');
    ok($c['ok'] && str_contains(implode(' ', $c['clashes']), 'Kiran Foods — shoot'), 'day with another client\'s shoot is not available');
    $day15 = date('Y-m-15', strtotime('first day of +6 months'));
    $c = $check($day15);
    ok($c['ok'] && str_contains(implode(' ', $c['clashes']), 'Kiran Foods — monthly meeting on the 15th of every month'), 'same day of the month as another client is not available');
    $free = date('Y-m-27', strtotime('first day of +6 months'));
    ok($check($free)['clashes'] === [], 'free day has no clash');
    $rf = ['client_name' => 'Ravi Textiles', 'login_username' => '', 'contact_person' => 'Ravi', 'phone' => '9876500000', 'whatsapp' => '9876500000', 'meeting_mode' => 'live', 'meeting_place' => ''] + $fields;
    $r = $admin->post('admin-add-client.php?id=' . $rv, ['meeting_date' => $day15, 'meeting_time' => '10:00'] + $rf);
    ok($r['status'] === 200 && str_contains($r['body'], 'not available') && val('SELECT meeting_day FROM clients WHERE id=?', [$rv]) === null, 'save refused on a booked day');
    $r = $admin->post('admin-add-client.php?id=' . $rv, ['meeting_date' => $free, 'meeting_time' => '10:00'] + $rf);
    if ($r['status'] !== 303 && preg_match('/class="alert error"[^>]*>(.*?)</s', $r['body'], $em)) echo '    error: ' . strip_tags($em[1]) . "
";
    ok($r['status'] === 303 && (int) val('SELECT meeting_day FROM clients WHERE id=?', [$rv]) === 27, 'free day saved');
    $pdo->exec('DELETE FROM clients WHERE id=' . $rv);

    echo "Bank accounts, GST per service, quotations\n";
    $ba = $admin->req('bank-accounts.php');
    ok(str_contains($ba['body'], 'Add bank account'), 'bank accounts page');
    $r = $admin->post('bank-accounts.php', ['action' => 'save', 'label' => 'SBI current', 'bank_name' => 'SBI Kakinada', 'account_name' => 'Bhavi Creations', 'account_no' => '123456789012', 'ifsc' => 'SBIN0001234', 'upi_id' => 'bhavi@sbi']);
    $sbi = (int) val("SELECT id FROM bank_accounts WHERE label='SBI current'");
    ok($r['status'] === 303 && $sbi > 0, 'second bank account saved');
    $r = $admin->post('bank-accounts.php', ['action' => 'save', 'bank_name' => 'X', 'account_name' => 'Y', 'account_no' => '12345', 'ifsc' => 'bad']);
    ok(str_contains($r['body'], 'valid IFSC'), 'bad IFSC rejected');
    $nf = $admin->req('invoices.php?add=1');
    ok(str_contains($nf['body'], 'Bank account to print') && str_contains($nf['body'], '[gst_rate]') && str_contains($nf['body'], 'SBI current'), 'invoice form: bank account + GST per service');
    $r = $admin->post('invoices.php?add=1', ['action' => 'save_invoice', 'client_id' => (string) $kc, 'invoice_no' => '', 'status' => 'unpaid', 'invoice_date' => date('Y-m-d'), 'due_date' => '', 'gst_type' => 'cgst_sgst', 'bank_account_id' => (string) $sbi, 'advance' => '', 'notes' => '',
        'items' => [['service_name' => 'SEO', 'description' => '', 'quantity' => '1', 'rate' => '10000', 'discount_percent' => '0', 'gst_rate' => '18'], ['service_name' => 'Printing', 'description' => '', 'quantity' => '2', 'rate' => '500', 'discount_percent' => '0', 'gst_rate' => '0']]]);
    $inv = $pdo->query("SELECT * FROM invoices WHERE doc_type='invoice' ORDER BY id DESC LIMIT 1")->fetch();
    ok($r['status'] === 303 && $inv && $inv['subtotal'] === '11000.00' && $inv['tax_amount'] === '1800.00' && $inv['total'] === '12800.00' && (int) $inv['bank_account_id'] === $sbi, 'GST only on the 18% service; bank saved');
    ok(val('SELECT GROUP_CONCAT(gst_rate ORDER BY sort_order) FROM invoice_items WHERE invoice_id=?', [$inv['id']]) === '18.00,0.00', 'each line keeps its GST %');
    ok(str_contains($nf['body'], 'type="number" name="items[0][gst_rate]"') && str_contains($nf['body'], 'list="inv-gst-rates"'), 'GST % can be typed by hand');
    $r = $admin->post('invoices.php?add=1', ['action' => 'save_invoice', 'client_id' => (string) $kc, 'invoice_no' => 'MANUAL-GST-1', 'status' => 'unpaid', 'invoice_date' => date('Y-m-d'), 'gst_type' => 'igst', 'bank_account_id' => (string) $sbi,
        'items' => [['service_name' => 'Custom', 'description' => '', 'quantity' => '1', 'rate' => '1000', 'discount_percent' => '0', 'gst_rate' => '7.5']]]);
    ok($r['status'] === 303 && val("SELECT tax_amount FROM invoices WHERE invoice_no='MANUAL-GST-1'") === '75.00' && val("SELECT i.gst_rate FROM invoice_items i JOIN invoices v ON v.id=i.invoice_id WHERE v.invoice_no='MANUAL-GST-1'") === '7.50', 'manual GST 7.5% saved and calculated');
    $r = $admin->post('invoices.php?add=1', ['action' => 'save_invoice', 'client_id' => (string) $kc, 'invoice_no' => 'MANUAL-GST-2', 'status' => 'unpaid', 'invoice_date' => date('Y-m-d'), 'gst_type' => 'igst',
        'items' => [['service_name' => 'Bad', 'description' => '', 'quantity' => '1', 'rate' => '1000', 'discount_percent' => '0', 'gst_rate' => '150']]]);
    ok(str_contains($r['body'], 'too large'), 'GST above 100% rejected');
    $pr = $admin->req('invoice-print.php?id=' . $inv['id']);
    ok(str_contains($pr['body'], 'SBI Kakinada') && str_contains($pr['body'], '123456789012') && str_contains($pr['body'], '0%') && str_contains($pr['body'], 'CGST') && str_contains($pr['body'], '900.00'), 'invoice prints chosen bank and GST split');
    $r = $admin->post('invoices.php?add=1&type=quotation', ['action' => 'save_invoice', 'client_id' => (string) $kc, 'invoice_no' => '', 'status' => 'pending', 'invoice_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+15 days')), 'gst_type' => 'igst', 'notes' => 'Valid 15 days', 'notify' => '1',
        'items' => [['service_name' => 'Website', 'description' => '5 pages', 'quantity' => '1', 'rate' => '20000', 'discount_percent' => '10', 'gst_rate' => '18']]]);
    $q = $pdo->query("SELECT * FROM invoices WHERE doc_type='quotation' ORDER BY id DESC LIMIT 1")->fetch();
    ok($r['status'] === 303 && $q && str_contains($q['invoice_no'], '_QT_') && $q['total'] === '21240.00' && $q['bank_account_id'] === null, 'quotation saved with its own number, no bank');
    $ql = $admin->req('invoices.php?type=quotation');
    ok(str_contains($ql['body'], $q['invoice_no']) && str_contains($ql['body'], 'Convert to invoice'), 'quotation list with convert button');
    $il = $admin->req('invoices.php');
    ok(!str_contains($il['body'], $q['invoice_no']), 'quotations are not in the invoice list');
    $qp = $client->req('invoice-print.php?id=' . $q['id']);
    ok(str_contains($qp['body'], 'QUOTATION') && !str_contains($qp['body'], 'Payment details') && !str_contains($qp['body'], '123456789012') && str_contains($qp['body'], 'IGST'), 'quotation prints without bank details');
    $cpay = $client->req('client-payments.php');
    ok(str_contains($cpay['body'], $q['invoice_no']) && str_contains($cpay['body'], 'Accept'), 'client sees quotation with Accept');
    $r = $client->post('quotation-respond.php', ['id' => (string) $q['id'], 'response' => 'accepted']);
    ok($r['status'] === 303 && val('SELECT status FROM invoices WHERE id=?', [$q['id']]) === 'accepted', 'client accepted quotation');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title LIKE 'Quotation % accepted by Kiran Foods'", [$md]) === 1, 'MD notified of acceptance');
    $r = $admin->post('invoices.php?type=quotation', ['action' => 'convert_quotation', 'id' => (string) $q['id']]);
    $newId = (int) val('SELECT converted_invoice_id FROM invoices WHERE id=?', [$q['id']]);
    ok($r['status'] === 303 && $newId > 0 && str_contains($r['headers']['location'], 'invoices.php?id=' . $newId), 'converted to an invoice and opened for editing');
    $ni = $pdo->query('SELECT * FROM invoices WHERE id=' . $newId)->fetch();
    ok($ni['doc_type'] === 'invoice' && $ni['total'] === '21240.00' && !str_contains($ni['invoice_no'], '_QT_') && (int) val('SELECT COUNT(*) FROM invoice_items WHERE invoice_id=?', [$newId]) === 1 && val('SELECT status FROM invoices WHERE id=?', [$q['id']]) === 'converted', 'invoice copies items; quotation marked converted');
    $ef = $admin->req('invoices.php?id=' . $newId);
    ok(str_contains($ef['body'], 'Made from quotation') && str_contains($ef['body'], 'Website'), 'converted invoice is editable');
    $r = $admin->post('invoices.php?type=quotation', ['action' => 'convert_quotation', 'id' => (string) $q['id']]);
    ok((int) val("SELECT COUNT(*) FROM invoices WHERE from_quotation_id=?", [$q['id']]) === 1, 'second convert does not duplicate');

    echo "Chat: MD ↔ employee, MD ↔ client, mixed group\n";
    $chat = $admin->req('chat.php');
    ok(str_contains($chat['body'], 'name="chat_kind" value="client"') && str_contains($chat['body'], 'Employee chat') && str_contains($chat['body'], 'Kiran Foods'), 'MD new-chat dialog has employee / client / group');
    $r = $admin->post('chat.php', ['action' => 'create_conversation', 'chat_kind' => 'client', 'user_ids' => [(string) $kiran]]);
    $clientRoom = (int) val("SELECT c.id FROM chat_conversations c JOIN chat_participants p ON p.conversation_id=c.id AND p.user_id=? WHERE c.conversation_type='private'", [$kiran]);
    ok($r['status'] === 303 && $clientRoom > 0, 'MD starts a client chat');
    $admin->req('chat.php?id=' . $clientRoom);
    $admin->post('chat.php?id=' . $clientRoom, ['action' => 'send_message', 'conversation_id' => (string) $clientRoom, 'body' => 'Hello Kiran']);
    $cc = $client->req('chat.php');
    ok(str_contains($cc['body'], 'Chat with Bhavi') && str_contains($cc['body'], 'Hello Kiran'), 'client sees MD message');
    $client->post('chat.php?id=' . $clientRoom, ['action' => 'send_message', 'conversation_id' => (string) $clientRoom, 'body' => 'Thanks sir']);
    ok((int) val('SELECT COUNT(*) FROM chat_messages WHERE conversation_id=?', [$clientRoom]) === 2, 'client replies');

    echo "Chat notifications\n";
    $nId = (int) val('SELECT id FROM notifications WHERE recipient_id=? AND chat_conversation_id=? AND read_at IS NULL', [$md, $clientRoom]);
    ok($nId > 0 && val('SELECT title FROM notifications WHERE id=?', [$nId]) === '💬 Kiran Foods' && val('SELECT message FROM notifications WHERE id=?', [$nId]) === 'Thanks sir', 'MD gets a notification with the sender and the message');
    $client->post('chat.php?id=' . $clientRoom, ['action' => 'send_message', 'conversation_id' => (string) $clientRoom, 'body' => 'One more thing']);
    ok((int) val('SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND chat_conversation_id=? AND read_at IS NULL', [$md, $clientRoom]) === 1 && str_replace("\r", '', val('SELECT message FROM notifications WHERE id=?', [$nId])) === "Thanks sir\nOne more thing", 'one notification per chat, showing the latest messages');
    $poll = json_decode($admin->req('notifications-poll.php?after=0')['body'], true);
    ok($poll['ok'] && $poll['chat_unread'] === 2 && $poll['unread'] >= 1 && str_contains(json_encode($poll['items'], JSON_UNESCAPED_UNICODE), '💬 Kiran Foods') && str_contains(json_encode($poll['items'], JSON_UNESCAPED_UNICODE), 'One more thing'), 'live poll gives chat unread count and the popup item');
    $dashMd = $admin->req('admin-dashboard.php');
    ok(str_contains($dashMd['body'], 'data-live-poll="notifications-poll.php"') && preg_match('#href="chat.php"[^>]*>.*?<em class="nav-badge">2</em>#s', $dashMd['body']) === 1, 'sidebar Chat shows unread badge');
    $open = $admin->req('notification-open.php?id=' . $nId);
    ok(str_contains($open['headers']['location'] ?? '', 'chat.php?id=' . $clientRoom), 'notification opens the chat');
    $admin->req('chat.php?id=' . $clientRoom);
    ok(val('SELECT read_at FROM notifications WHERE id=?', [$nId]) !== null && json_decode($admin->req('notifications-poll.php')['body'], true)['chat_unread'] === 0, 'opening the chat clears it');
    $cn = $client->req('manager-notification.php');
    ok($cn['status'] === 200 && str_contains($cn['body'], '💬 Boss MD'), 'client has a Notifications page with chat alerts');
    $r = $client->post('chat.php', ['action' => 'create_conversation', 'chat_kind' => 'group', 'user_ids' => [(string) $md], 'title' => 'x']);
    ok(str_contains($r['body'], 'Only the Managing Director can create groups'), 'client cannot create groups');
    $r = $client->post('chat.php', ['action' => 'create_conversation', 'chat_kind' => 'employee', 'user_ids' => [(string) $ravi]]);
    ok(str_contains($r['body'], 'unavailable'), 'client cannot chat an employee directly');
    $r = $admin->post('chat.php', ['action' => 'create_conversation', 'chat_kind' => 'group', 'title' => 'Kiran project', 'user_ids' => [(string) $ravi, (string) $kiran]]);
    $group = (int) val("SELECT id FROM chat_conversations WHERE title='Kiran project'");
    ok($r['status'] === 303 && (int) val('SELECT COUNT(*) FROM chat_participants WHERE conversation_id=?', [$group]) === 3, 'MD makes a group with an employee and a client');
    $emp = new B($base); $emp->login('ravi', 'Secret123!');
    $ec = $emp->req('chat.php?id=' . $group);
    ok(str_contains($ec['body'], 'Kiran project') && !str_contains($ec['body'], 'name="chat_kind" value="client"'), 'employee sees the group; no client chat option');
    $r = $emp->post('chat.php', ['action' => 'create_conversation', 'chat_kind' => 'employee', 'user_ids' => [(string) $kiran]]);
    ok(str_contains($r['body'], 'unavailable'), 'employee cannot start a private chat with a client');
    $cg = $client->req('chat.php?id=' . $group);
    ok(str_contains($cg['body'], 'Kiran project'), 'client sees the group');

    echo "Delete chat for me\n";
    $deleteChat = ['action' => 'delete_conversation', 'confirm_delete' => 'me'];
    $idsFor = static fn(B $person) => array_map('intval', array_column(json_decode($person->req('chat.php?conversations=1')['body'], true)['conversations'], 'id'));
    $denied = $emp->post('chat.php', $deleteChat + ['conversation_id' => $clientRoom, 'ajax' => '1']);
    ok($denied['status'] === 400, 'only a participant can delete a chat');
    foreach ([$clientRoom, $group] as $roomId) {
        $admin->post('chat.php', ['action' => 'send_message', 'conversation_id' => $roomId, 'body' => 'Previous chat history']);
        $oldId = (int) val('SELECT MAX(id) FROM chat_messages WHERE conversation_id=?', [$roomId]);
        $result = $client->post('chat.php', $deleteChat + ['conversation_id' => $roomId]);
        ok($result['status'] === 303 && !in_array($roomId, $idsFor($client), true) && in_array($roomId, $idsFor($admin), true), 'delete removes the chat only from this user’s list');
        ok(!(int) val('SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND chat_conversation_id=?', [$kiran, $roomId]), 'old chat notifications are removed for this user');
        $admin->post('chat.php', ['action' => 'send_message', 'conversation_id' => $roomId, 'reply_to_message_id' => $oldId, 'body' => 'New message after deletion']);
        $visible = $client->req('chat.php?id=' . $roomId . '&focus=' . $oldId)['body'];
        $poll = json_decode($client->req('chat.php?id=' . $roomId . '&messages=1&after=0')['body'], true);
        ok(in_array($roomId, $idsFor($client), true) && str_contains($visible, 'New message after deletion') && !str_contains($visible, 'Previous chat history'), 'a new message restores the chat without old messages or quoted text');
        ok(count($poll['messages']) === 1 && $poll['messages'][0]['reply_body'] === null && str_contains($admin->req('chat.php?id=' . $roomId)['body'], 'Previous chat history'), 'polling respects deletion and other members retain history');
        $admin->post('chat.php', ['action' => 'delete_message', 'message_id' => $poll['messages'][0]['id']]);
        foreach ([$admin, $client] as $viewer) {
            $afterDelete = $viewer->req('chat.php?id=' . $roomId)['body'];
            ok(str_contains($afterDelete, 'This message was deleted') && !str_contains($afterDelete, 'New message after deletion'), 'deleting a single sent message still applies to everyone');
        }
    }

    echo "Request work: one file per box\n";
    $rw = $client->req('client-reuirement.php');
    ok(str_contains($rw['body'], 'data-cr-upload-more') && str_contains($rw['body'], 'Add more') && !str_contains($rw['body'], 'data-cr-drop'), 'upload boxes with Add more');
    $f1 = tempnam(sys_get_temp_dir(), 'r1'); file_put_contents($f1, 'reel one'); $tmp[] = $f1;
    $f2 = tempnam(sys_get_temp_dir(), 'r2'); file_put_contents($f2, 'reel two'); $tmp[] = $f2;
    $r = $client->post('client-reuirement.php', ['action' => 'submit_requirement', 'tasks[0][type]' => 'reel', 'tasks[0][due_date]' => date('Y-m-d', strtotime('+2 days')), 'tasks[0][remark]' => 'Two reels', 'task_files_0[0]' => new CURLFile($f1, 'text/plain', 'reel-1.txt'), 'task_files_0[1]' => new CURLFile($f2, 'text/plain', 'reel-2.txt')]);
    foreach ($pdo->query('SELECT file_path FROM requirement_files')->fetchAll(PDO::FETCH_COLUMN) as $path) {
        if (preg_match('~^uploads/files/client-[a-f0-9]{32}\.txt$~D', $path)) $tmp[] = dirname(__DIR__) . '/' . $path;
    }
    ok($r['status'] === 303 && (int) val('SELECT COUNT(*) FROM requirement_files') === 2, 'two files from two boxes saved');

    echo "Client request: assigned → MD told; finished → MD told; Done → client sees Completed\n";
    $reqId = (int) val("SELECT id FROM client_requirements WHERE brief LIKE '%Two reels%' ORDER BY id DESC LIMIT 1");
    $requestDash = $admin->req('admin-dashboard.php')['body'];
    ok(str_contains($requestDash, 'Client work requests') && str_contains($requestDash, '1 open') &&
        str_contains($requestDash, 'Two reels') && str_contains($requestDash, 'client-reuirement.php#request-' . $reqId), 'MD dashboard shows the submitted client request and direct link');
    $mgr = new B($base); $mgr->login('mona', 'Secret123!');
    $mgr->req('client-reuirement.php');
    $r = $mgr->post('client-reuirement.php', ['action' => 'assign_requirement', 'requirement_id' => (string) $reqId, 'employee_id' => (string) $ravi, 'work_date' => date('Y-m-d'), 'priority' => 'normal', 'note' => '']);
    $taskId = (int) val('SELECT id FROM work_assignments WHERE requirement_id=?', [$reqId]);
    foreach ($pdo->query('SELECT file_path FROM work_assignment_attachments')->fetchAll(PDO::FETCH_COLUMN) as $path) {
        if (preg_match('~^uploads/work-assignments/[0-9]{4}/[0-9]{2}/[a-f0-9]{40}\.txt$~D', $path)) $tmp[] = dirname(__DIR__) . '/includes/' . $path;
    }
    ok($r['status'] === 303 && $taskId > 0, 'manager assigns the client request to an employee');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title='Client request assigned · Kiran Foods' AND message LIKE '%Ravi Kumar%by Mona Manager%'", [$md]) === 1, 'MD told who assigned it to whom');
    $rq = $admin->req('client-reuirement.php');
    ok(str_contains($rq['body'], 'complete_requirement') && str_contains($rq['body'], 'When the work is finished'), 'MD sees the Done button');
    $emp->req('employee-assigned-work.php');
    $emp->post('employee-assigned-work.php', ['action' => 'start_assignment', 'assignment_id' => (string) $taskId]);
    $emp->post('employee-assigned-work.php', ['action' => 'end_assignment', 'assignment_id' => (string) $taskId, 'remark' => 'Both reels ready']);
    ok(val('SELECT status FROM work_assignments WHERE id=?', [$taskId]) === 'completed', 'employee finishes the task');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title='Client work done · Kiran Foods'", [$md]) === 1 && (int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title='Client work done · Kiran Foods'", [(int) val("SELECT id FROM users WHERE username='mona'")]) === 1, 'MD and the manager who assigned it are told the work is done');
    $rq = $admin->req('client-reuirement.php');
    ok(str_contains($rq['body'], 'Work finished by the team'), 'request shows work finished, ready for Done');
    $r = $admin->post('client-reuirement.php', ['action' => 'complete_requirement', 'requirement_id' => (string) $reqId, 'note' => 'Reels uploaded to Work reports']);
    ok($r['status'] === 303 && val('SELECT status FROM client_requirements WHERE id=?', [$reqId]) === 'completed', 'Done marks the request completed');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title='Your request is completed ✓'", [$kiran]) === 1, 'client notified: completed');
    $crq = $client->req('client-reuirement.php');
    ok(str_contains($crq['body'], 'Completed ✓') && str_contains($crq['body'], 'Reels uploaded to Work reports'), 'client sees Completed with the message');
    $r = $admin->post('client-reuirement.php', ['action' => 'complete_requirement', 'requirement_id' => (string) $reqId]);
    ok(str_contains($r['body'], 'already completed'), 'cannot complete twice');

    echo "Client follow-ups, reviews and references\n";
    $followUp = 'client-follow-ups.php?client=' . $kc;
    $overview = $admin->req($followUp)['body'];
    ok(str_contains($overview, 'Client follow-up details') && str_contains($overview, 'Client requirements') &&
        str_contains($overview, 'Date the client asked us to come') && str_contains($overview, 'Date we visited') &&
        str_contains($overview, 'Services the client took') && str_contains($overview, '<legend>First payment</legend>') &&
        str_contains($overview, '<legend>Second payment</legend>') && str_contains($overview, 'section=reviews') &&
        !str_contains($overview, 'name="action" value="save_review"'), 'MD follow-up shows the main fields and both payment forms on one page');
    $r = $admin->post($followUp, [
        'action' => 'save_requirement', 'requirement' => 'Private packaging brief',
        'quoted_price' => '18000.50', 'client_offer' => '16500', 'services_taken' => 'Packaging design and printing',
    ]);
    $followUpRecord = $pdo->query('SELECT * FROM client_follow_ups WHERE client_id=' . $kc)->fetch();
    ok(str_contains($r['headers']['location'] ?? '', '#requirement') && $followUpRecord['requirement'] === 'Private packaging brief' &&
        $followUpRecord['quoted_price'] === '18000.50' && $followUpRecord['client_offer'] === '16500.00' &&
        $followUpRecord['services_taken'] === 'Packaging design and printing', 'requirements, both prices and services persist');

    $visitData = [
        'action' => 'save_visit', 'requested_on' => date('Y-m-d', strtotime('-3 days')),
        'visited_on' => date('Y-m-d', strtotime('-2 days')), 'meeting_on' => date('Y-m-d', strtotime('-2 days')),
        'meeting_count' => '2', 'employee_id' => (string) $ravi, 'visitor_name' => 'External consultant',
        'visit_request_key' => bin2hex(random_bytes(16)),
    ];
    ok($admin->post($followUp, $visitData)['status'] === 303 && $admin->post($followUp, $visitData)['status'] === 303 &&
        (int) val('SELECT COUNT(*) FROM client_visits WHERE client_id=?', [$kc]) === 1, 'retry saves one visit');
    $visit = $pdo->query('SELECT * FROM client_visits WHERE client_id=' . $kc)->fetch();
    ok($visit['requested_on'] === $visitData['requested_on'] && $visit['visited_on'] === $visitData['visited_on'] &&
        $visit['meeting_on'] === $visitData['meeting_on'] && (int) $visit['meeting_count'] === 2 &&
        (int) $visit['employee_id'] === $ravi && $visit['visitor_name'] === 'External consultant', 'visit dates, meeting count and both visitor fields persist');
    ok($admin->post($followUp . '&visit=' . $visit['id'], ['visit_id' => (string) $visit['id'], 'meeting_count' => '3'] + $visitData)['status'] === 303 &&
        (int) val('SELECT meeting_count FROM client_visits WHERE id=?', [$visit['id']]) === 3, 'saved visit can be corrected');

    $paidBefore = (float) val('SELECT paid_amount FROM clients WHERE id=?', [$kc]);
    $receipt = [
        'action' => 'save_receipt', 'amount' => '1250.50', 'payment_date' => date('Y-m-d'),
        'initiated_on' => date('Y-m-d', strtotime('-1 day')), 'payment_method' => 'Bank transfer',
        'payment_note' => 'Second installment initiated by the client', 'payment_request_key' => bin2hex(random_bytes(16)),
    ];
    ok($admin->post($followUp, $receipt)['status'] === 303 && $admin->post($followUp, $receipt)['status'] === 303 &&
        (float) val('SELECT paid_amount FROM clients WHERE id=?', [$kc]) === $paidBefore + 1250.50, 'receipt retry does not add a second payment');
    $paymentId = (int) val('SELECT id FROM client_payments WHERE request_key=?', [$receipt['payment_request_key']]);
    ok(val('SELECT initiated_on FROM client_payments WHERE id=?', [$paymentId]) === $receipt['initiated_on'] &&
        val('SELECT payment_method FROM client_payments WHERE id=?', [$paymentId]) === 'Bank transfer' &&
        val('SELECT payment_note FROM client_payments WHERE id=?', [$paymentId]) === $receipt['payment_note'], 'payment initiation date, method and notes persist in the ledger');
    ok($admin->post($followUp . '&payment=' . $paymentId, ['payment_id' => (string) $paymentId, 'amount' => '999999.99'] + $receipt)['status'] === 200 &&
        val('SELECT amount FROM client_payments WHERE id=?', [$paymentId]) === '1250.50', 'overpayment is rejected without changing the saved receipt');
    ok($admin->post('admin-add-client.php?id=' . $kc, [
        'action' => 'update_payment', 'payment_id' => (string) $paymentId, 'amount' => '1251', 'payment_date' => $receipt['payment_date'],
    ])['status'] === 303 && val('SELECT payment_method FROM client_payments WHERE id=?', [$paymentId]) === 'Bank transfer', 'legacy payment edit preserves initiation details');
    $followUpPage = $admin->req($followUp . '&section=payments')['body'];
    ok(str_contains($followUpPage, 'First payment') && str_contains($followUpPage, 'Second payment') &&
        str_contains($client->req('client-payments.php')['body'], '₹1,251'), 'installments share the existing client payment ledger');

    $reviewMonth = date('Y-m');
    $reviewData = ['action' => 'save_review', 'review_month' => $reviewMonth, 'score' => '91.25', 'feedback' => 'Clear updates this month'];
    $reviewsUrl = $followUp . '&section=reviews';
    ok($admin->post($reviewsUrl, $reviewData)['status'] === 403 && $admin->post('client-review.php', $reviewData)['status'] === 403 &&
        (int) val('SELECT COUNT(*) FROM client_monthly_reviews WHERE client_id=?', [$kc]) === 0,
        'the Managing Director cannot submit a client review through either page');
    $pdo->prepare('INSERT INTO client_monthly_reviews (client_id,review_month,score,feedback,updated_by) VALUES (?,?,?,?,?)')
        ->execute([$kc, $reviewMonth.'-01', $reviewData['score'], $reviewData['feedback'], $md]);
    $emptyReviews = $admin->req($reviewsUrl)['body'];
    ok(!str_contains($emptyReviews, 'name="score"') && !str_contains($emptyReviews, $reviewData['feedback']) &&
        !str_contains($client->req('client-dashboard.php')['body'], $reviewData['feedback']) &&
        !str_contains($client->req('client-reports.php?month='.$reviewMonth)['body'], $reviewData['feedback']) &&
        !str_contains($client->req('client-review.php?month='.$reviewMonth)['body'], $reviewData['feedback']),
        'review pages do not display legacy staff entries as client reviews');
    $pdo->prepare("INSERT INTO clients (client_name,website_url,logo_path,created_by) VALUES ('Other Review Client','','',?)")->execute([$md]);
    ok($client->req($followUp)['status'] === 403 && $emp->req($followUp)['status'] === 403 &&
        $mgr->req($followUp)['status'] === 403, 'follow-up management is limited to the Managing Director');

    echo "Add a new client from Client Follow-ups\n";
    $newClientUrl = 'client-follow-ups.php?view=new';
    $followUpsHome = $admin->req('client-follow-ups.php')['body'];
    $newClientForm = $admin->req($newClientUrl)['body'];
    ok(str_contains($followUpsHome, 'Open an existing client') && str_contains($followUpsHome, 'href="'.$newClientUrl.'"') &&
        str_contains($newClientForm, 'Save and open follow-up') && str_contains($newClientForm, 'href="client-follow-ups.php?prospect=new"') &&
        preg_match('/name="client_create_key" value="([a-f0-9]{32})"/', $newClientForm, $clientCreateKey) === 1,
        'the follow-ups home has a direct Add new client action and the short form links to prospect intake');
    $quickClient = ['action'=>'add_follow_up_client', 'client_create_key'=>$clientCreateKey[1], 'client_name'=>'Riverfront Foods',
        'contact_person'=>'Anusha', 'phone'=>'9786500000', 'requirement'=>'Product launch reels'];
    $missingName = $admin->post($newClientUrl, ['client_name'=>''] + $quickClient);
    ok($missingName['status'] === 200 && str_contains($missingName['body'], 'Product launch reels') &&
        $mgr->post($newClientUrl, $quickClient)['status'] === 403 &&
        (int) val('SELECT COUNT(*) FROM clients WHERE follow_up_create_key=?', [$clientCreateKey[1]]) === 0,
        'an invalid form preserves the draft and only the Managing Director can add from follow-ups');
    $newClient = $admin->post($newClientUrl, $quickClient);
    $quickClientId = (int) val('SELECT id FROM clients WHERE follow_up_create_key=?', [$clientCreateKey[1]]);
    $newClientFollowUp = 'client-follow-ups.php?client='.$quickClientId;
    ok($newClient['status'] === 303 && $newClient['headers']['location'] === $newClientFollowUp &&
        $admin->post($newClientUrl, ['requirement'=>'Changed on stale form'] + $quickClient)['headers']['location'] === $newClientFollowUp &&
        (int) val('SELECT COUNT(*) FROM clients WHERE client_name=?', [$quickClient['client_name']]) === 1 &&
        val('SELECT requirement FROM client_follow_ups WHERE client_id=?', [$quickClientId]) === $quickClient['requirement'],
        'saving opens the newly created follow-up and retrying leaves the saved requirements intact');
    $quickClientFollowUp = $admin->req($newClientFollowUp)['body'];
    ok(str_contains($quickClientFollowUp, 'Anusha · 9786500000') && str_contains($quickClientFollowUp, $quickClient['requirement']) &&
        str_contains($admin->req('client-follow-ups.php')['body'], $quickClient['client_name']) &&
        str_contains($admin->req('add-client.php')['body'], $quickClient['client_name']),
        'contact and requirements appear on the follow-up and the new client appears in both directories');

    echo "Prospect follow-ups before confirmation\n";
    $newProspectUrl = 'client-follow-ups.php?prospect=new';
    $prospectForm = $admin->req($newProspectUrl)['body'];
    ok(str_contains($admin->req('client-follow-ups.php?view=prospects')['body'], '+ Add prospect') &&
        preg_match('/name="prospect_request_key" value="([a-f0-9]{32})"/', $prospectForm, $prospectKey) === 1 &&
        $mgr->req($newProspectUrl)['status'] === 403 && $client->req($newProspectUrl)['status'] === 403,
        'the Managing Director can open the prospect form directly from Client Follow-ups');
    $prospectData = [
        'action'=>'save_prospect', 'prospect_request_key'=>$prospectKey[1], 'business_name'=>'Harbour Studio Prospect',
        'contact_person'=>'Anita', 'phone'=>'9123400000', 'visited_on'=>date('Y-m-d', strtotime('-2 days')),
        'next_follow_up_on'=>date('Y-m-d', strtotime('+2 days')), 'status'=>'pending', 'requirements'=>'Website and launch posters',
        'quoted_price'=>'20000', 'notes'=>'Waiting for approval from the owner',
    ];
    $newProspect = $admin->post($newProspectUrl, $prospectData);
    $prospectId = (int) val('SELECT id FROM client_prospects WHERE request_key=?', [$prospectData['prospect_request_key']]);
    $prospectUrl = 'client-follow-ups.php?prospect='.$prospectId;
    ok($newProspect['status'] === 303 && $newProspect['headers']['location'] === $prospectUrl &&
        $admin->post($newProspectUrl, $prospectData)['headers']['location'] === $prospectUrl &&
        (int) val('SELECT COUNT(*) FROM client_prospects WHERE business_name=?', [$prospectData['business_name']]) === 1 &&
        (int) val('SELECT COUNT(*) FROM clients WHERE client_name=?', [$prospectData['business_name']]) === 0,
        'saving or retrying a prospect does not create a client');
    $onHold = ['status'=>'on_hold', 'next_follow_up_on'=>date('Y-m-d')] + $prospectData;
    ok($admin->post($prospectUrl, $onHold)['status'] === 303 &&
        val('SELECT status FROM client_prospects WHERE id=?', [$prospectId]) === 'on_hold' &&
        val('SELECT next_follow_up_on FROM client_prospects WHERE id=?', [$prospectId]) === $onHold['next_follow_up_on'],
        'a prospect can be put on hold and given a follow-up date');
    $prospectQueue = $admin->req('client-follow-ups.php?view=prospects')['body'];
    ok(str_contains($prospectQueue, $prospectData['business_name']) && str_contains($prospectQueue, 'On hold') &&
        str_contains($prospectQueue, 'Due today') && str_contains($admin->req($prospectUrl)['body'], $prospectData['notes']) &&
        !str_contains($admin->req('client-follow-ups.php?view=clients')['body'], $prospectData['business_name']) &&
        !str_contains($admin->req('add-client.php')['body'], $prospectData['business_name']),
        'the prospect queue shows the saved follow-up while keeping it out of client lists');
    ok($admin->post($prospectUrl, ['next_follow_up_on'=>'2026-02-30'] + $onHold)['status'] === 200 &&
        val('SELECT next_follow_up_on FROM client_prospects WHERE id=?', [$prospectId]) === $onHold['next_follow_up_on'] &&
        $emp->post($prospectUrl, ['action'=>'confirm_prospect'])['status'] === 403,
        'invalid dates leave the prospect intact and employees cannot confirm it');
    $confirmed = $admin->post($prospectUrl, ['action'=>'confirm_prospect']);
    $confirmedId = (int) val('SELECT client_id FROM client_prospects WHERE id=?', [$prospectId]);
    $confirmedUrl = 'client-follow-ups.php?client='.$confirmedId;
    ok($confirmed['status'] === 303 && $confirmed['headers']['location'] === $confirmedUrl &&
        $admin->post($prospectUrl, ['action'=>'confirm_prospect'])['headers']['location'] === $confirmedUrl &&
        (int) val('SELECT COUNT(*) FROM clients WHERE client_name=?', [$prospectData['business_name']]) === 1 &&
        val('SELECT status FROM client_prospects WHERE id=?', [$prospectId]) === 'confirmed' &&
        val('SELECT contact_person FROM clients WHERE id=? AND is_active=1 AND user_id IS NULL', [$confirmedId]) === $prospectData['contact_person'],
        'confirmation creates exactly one active client and preserves the original prospect');
    $convertedFollowUp = $admin->req($confirmedUrl)['body'];
    ok(str_contains($admin->req('add-client.php')['body'], $prospectData['business_name']) &&
        str_contains($convertedFollowUp, $prospectData['requirements']) && str_contains($convertedFollowUp, '₹20,000') &&
        str_contains($convertedFollowUp, 'Original prospect') &&
        val('SELECT visited_on FROM client_visits WHERE client_id=? AND initial_visit=1', [$confirmedId]) === $prospectData['visited_on'] &&
        val('SELECT team_notes FROM clients WHERE id=?', [$confirmedId]) === $prospectData['notes'],
        'confirmed clients reach Projects & Clients with the visit, requirements, quote and notes');

    $employeeForm = 'admin-add-employee.php?id=' . $ravi;
    $marketingFields = [
        'employee_name' => 'Ravi Kumar', 'username' => 'ravi', 'email' => '', 'account_status' => 'active',
        'department_id' => (string) $dept, 'designation' => 'Designer', 'joining_date' => date('Y-m-d'), 'is_marketing' => '1',
    ];
    ok(str_contains($admin->req($employeeForm)['body'], 'Marketing person') &&
        $admin->post($employeeForm, $marketingFields)['status'] === 303 &&
        (int) val('SELECT is_marketing FROM employee_profiles WHERE user_id=?', [$ravi]) === 1, 'mark a marketing employee from the employee form');
    $pdo->prepare("INSERT INTO client_references (referrer_name,client_name,client_phone,created_by) VALUES ('Previous referrer','Legacy lead','9876543210',?)")->execute([$md]);
    $referenceFields = $admin->req('references.php')['body'];
    ok(str_contains($referenceFields, 'Marketing person') && str_contains($referenceFields, 'Ravi Kumar') &&
        str_contains($referenceFields, 'Choose a client') && str_contains($referenceFields, 'Previous referrer'), 'reference form has client and marketing choices and keeps legacy entries');
    $referralData = ['action' => 'save_reference', 'client_phone' => '9876543210'];
    foreach ([
        'client' => ['referrer_client_id' => (string) $kc],
        'justdial' => [],
        'marketing' => ['referrer_employee_id' => (string) $ravi],
        'walk_in' => ['referrer_name' => 'Front desk visitor'],
    ] as $source => $fieldsForSource) {
        $r = $admin->post('references.php', ['source' => $source, 'client_name' => 'New ' . $source . ' lead'] + $fieldsForSource + $referralData);
        ok($r['status'] === 303 && (int) val('SELECT COUNT(*) FROM client_references WHERE source=?', [$source]) === 1, "saves the $source reference");
    }
    ok((int) val("SELECT referrer_client_id FROM client_references WHERE source='client'") === $kc &&
        (int) val("SELECT referrer_employee_id FROM client_references WHERE source='marketing'") === $ravi &&
        val("SELECT referrer_name FROM client_references WHERE source='walk_in'") === 'Front desk visitor', 'reference records retain the selected or typed name');
    ok($admin->post($employeeForm, ['is_marketing' => '0'] + $marketingFields)['status'] === 303 &&
        str_contains($admin->req('references.php')['body'], 'No active marketing employees') &&
        val("SELECT referrer_name FROM client_references WHERE source='marketing'") === 'Ravi Kumar', 'unchecking removes the choice and preserves the saved referral');

    echo "Client submissions, intake and publishing schedule\n";
    $clientReview = ['review_month'=>$reviewMonth, 'score'=>'86.75', 'feedback'=>'We liked the December reels'];
    ok($client->post('client-review.php', $clientReview + ['client_id'=>'999999'])['status'] === 303 &&
        val('SELECT score FROM client_monthly_reviews WHERE client_id=? AND updated_by=?', [$kc,$kiran]) === '86.75' &&
        (int) val('SELECT COUNT(*) FROM client_monthly_reviews WHERE client_id=?', [$kc]) === 1,
        'client submits their own monthly rating');
    $reviewNoticeId = (int) val("SELECT id FROM notifications WHERE recipient_id=? AND sender_id=? AND title LIKE 'Client review%'", [$md,$kiran]);
    $reviewNotice = $admin->req('notification-open.php?id='.$reviewNoticeId);
    $adminReview = $admin->req($reviewsUrl)['body'];
    ok($reviewNotice['status'] === 303 && $reviewNotice['headers']['location'] === $reviewsUrl.'#reviews' &&
        str_contains($adminReview, $clientReview['feedback']) && str_contains($adminReview, '86.75%') && !str_contains($adminReview, 'name="score"'),
        'the Managing Director’s notification opens the read-only review with its score and feedback');
    $allReviewsPath = 'client-follow-ups.php?view=clients&section=reviews';
    $dashboardWithReviews = $admin->req('admin-dashboard.php')['body'];
    $allClientReviews = $admin->req($allReviewsPath)['body'];
    ok(str_contains($dashboardWithReviews, 'id="client-reviews"') && str_contains($dashboardWithReviews, $clientReview['feedback']) &&
        preg_match('~<a href="client-follow-ups\.php\?view=clients&amp;section=reviews"[^>]*>.*?<span>Client Payments &amp; Reviews</span></a>~s', $dashboardWithReviews) &&
        str_contains($allClientReviews, '<h1>Client Payments &amp; Reviews</h1>') && str_contains($allClientReviews, 'id="client-review-search"') &&
        str_contains($allClientReviews, 'Kiran Foods') && str_contains($allClientReviews, '86.75%') &&
        str_contains($allClientReviews, $clientReview['feedback']) && str_contains($allClientReviews, '#review-'.$reviewMonth) &&
        $mgr->req($allReviewsPath)['status'] === 403 && $client->req($allReviewsPath)['status'] === 403,
        'Client Payments & Reviews opens the searchable list of submitted reviews for the Managing Director');
    ok($admin->post($reviewsUrl, $reviewData)['status'] === 403 &&
        val('SELECT score FROM client_monthly_reviews WHERE client_id=?', [$kc]) === '86.75',
        'the Managing Director cannot overwrite a submitted review');
    ok($client->post('client-review.php', ['score'=>'101'] + $clientReview)['status'] === 200 &&
        val('SELECT score FROM client_monthly_reviews WHERE client_id=?', [$kc]) === '86.75',
        'invalid client rating leaves the saved review intact');
    ok(str_contains($client->req('client-review.php?month=' . $reviewMonth)['body'], 'value="' . $reviewMonth . '"'),
        'saved review opens with the selected month');

    $intake = [
        'client_profile'=>'1', 'client_intake'=>'1', 'client_name'=>'New Design Client', 'website_url'=>'', 'phone'=>'9123456789',
        'address'=>'14 River Road', 'starting_date'=>date('Y-m-d'), 'payment_total'=>'28000.50', 'quoted_price'=>'35000',
        'services'=>['newsletter','ai_seo'],
        'lead_source'=>'client', 'referrer_client_id'=>(string)$kc, 'intake_requested_on'=>date('Y-m-d', strtotime('-2 days')),
        'intake_visited_on'=>date('Y-m-d', strtotime('-1 day')), 'intake_employee_id'=>(string)$ravi, 'intake_visitor_name'=>'Guest Visitor',
        'lead_note'=>'Lead handoff <internal>', 'login_username'=>'design-client', 'login_password'=>'Secret123!',
        'design_fonts'=>'Poppins', 'design_colors'=>'#223344 and #ffeeaa', 'intro_notes'=>'Use animated logo', 'outro_notes'=>'End card',
        'design_rules'=>'Keep captions in Telugu', 'team_notes'=>'Private-only team note',
    ];
    ok($admin->post('admin-add-client.php', $intake)['status'] === 303, 'new client saves lead and design fields');
    $designId = (int) val("SELECT id FROM clients WHERE client_name='New Design Client'");
    ok(val('SELECT quoted_price FROM client_follow_ups WHERE client_id=?', [$designId]) === '35000.00' &&
        val('SELECT payment_total FROM clients WHERE id=?', [$designId]) === '28000.50' &&
        (int) val('SELECT referrer_client_id FROM client_references WHERE new_client_id=?', [$designId]) === $kc &&
        val('SELECT visitor_name FROM client_visits WHERE client_id=? AND initial_visit=1', [$designId]) === 'Guest Visitor',
        'intake links the referral, visit and both prices to the client');
    $designBrowser = new B($base); $designBrowser->login('design-client', 'Secret123!');
    $directorIntake = $admin->req('client-profile.php?id='.$designId)['body'];
    $clientIntake = $designBrowser->req('client-details.php?id='.$kc)['body'];
    $intakeHeading = 'Lead source, first meeting &amp; quote';
    ok(str_contains($directorIntake, $intakeHeading) && str_contains($clientIntake, $intakeHeading) &&
        str_contains($directorIntake, 'admin-add-client.php?id='.$designId.'#client-intake') &&
        str_contains($clientIntake, 'href="#lead-source-and-quote"') &&
        str_contains($clientIntake, '<dd>Client</dd>') && str_contains($clientIntake, '<dd>Ravi Kumar</dd>') &&
        str_contains($clientIntake, '<dd>Guest Visitor</dd>') && str_contains($clientIntake, '<dd>Kiran Foods</dd>') &&
        str_contains($clientIntake, date('j M Y', strtotime($intake['intake_requested_on']))) &&
        str_contains($clientIntake, date('j M Y', strtotime($intake['intake_visited_on']))) &&
        str_contains($clientIntake, '<dd>₹35,000</dd>') && str_contains($clientIntake, '<dd>₹28,000.50</dd>') &&
        str_contains($directorIntake, '<dd>Kiran Foods</dd>') && str_contains($directorIntake, 'Lead handoff &lt;internal&gt;') &&
        str_contains($clientIntake, 'Lead handoff &lt;internal&gt;') && !str_contains($clientIntake, 'Private-only team note'),
        'Add Client’s lead source, referral, meeting attendees, dates, prices and lead notes are visible in both profiles');
    $otherIntake = $client->req('client-details.php?id='.$designId)['body'];
    ok(!str_contains($otherIntake, '<dd>₹35,000</dd>') && !str_contains($otherIntake, 'Lead handoff'),
        'signing in as another client does not expose the selected client’s intake');
    $empDetails = $emp->req('employee-client-details.php?id=' . $designId)['body'];
    ok(str_contains($empDetails,'Poppins') && str_contains($empDetails,'14 River Road') && str_contains($empDetails,'Keep captions in Telugu') &&
        !str_contains($empDetails,'Private-only team note') && !str_contains($empDetails,'Guest Visitor'),
        'employee sees contact and design guidelines');
    $photo = tempnam(sys_get_temp_dir(), 'bc-logo'); $tmp[] = $photo;
    file_put_contents($photo, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $video = tempnam(sys_get_temp_dir(), 'bc-video'); $tmp[] = $video;
    file_put_contents($video, hex2bin('00000018667479706d703432000000006d70343269736f6d'));
    $files = [
        'client_logo'=>new CURLFile($photo, 'image/png', 'logo.png'),
        'design_intro'=>new CURLFile($video, 'video/mp4', 'intro.mp4'),
        'design_outro'=>new CURLFile($video, 'video/mp4', 'outro.mp4'),
    ];
    ok($admin->post('admin-add-client.php?id=' . $designId, $files + $intake)['status'] === 303, 'logo, intro and outro upload on the client form');
    $tmp[] = dirname(__DIR__).'/'.val('SELECT logo_path FROM clients WHERE id=?', [$designId]);
    foreach (['intro','outro'] as $type) {
        $assetId = (int) val('SELECT id FROM brand_assets WHERE client_id=? AND asset_type=?', [$designId,$type]);
        $tmp[] = dirname(__DIR__).'/'.val('SELECT file_path FROM brand_assets WHERE id=?', [$assetId]);
        $assetResponse = $emp->req('download-asset.php?id=' . $assetId);
        ok($assetResponse['status'] === 200 && $assetResponse['body'] === file_get_contents($video), "employee can download the $type");
    }
    ok($emp->req('client-logo.php?id=' . $designId . '&download=1')['body'] === file_get_contents($photo), 'employee can download the logo');

    echo "Extra meetings and Managing Director payment images\n";
    $monthlyPath = 'client-monthly-meeting.php?client='.$kc;
    $mainMeetings = $admin->req('client-monthly-meeting.php')['body'];
    $extraMeetingsPath = 'client-extra-meetings.php';
    $extraMeetingsForm = $admin->req($extraMeetingsPath)['body'];
    ok(!str_contains($mainMeetings, 'name="extra_meeting_date"') && str_contains($mainMeetings, 'href="client-extra-meetings.php"') &&
        str_contains($extraMeetingsForm, 'id="extra-meeting-client" name="client_id" required') &&
        str_contains($extraMeetingsForm, 'name="extra_meeting_date"') && str_contains($extraMeetingsForm, 'name="extra_meeting_purpose"') &&
        str_contains($extraMeetingsForm, 'name="extra_meeting_remarks"') &&
        str_contains($admin->req('admin-dashboard.php')['body'], 'href="client-extra-meetings.php">Add extra meeting'),
        'Extra meetings has its own page with a client selector, date, purpose and remarks');
    $monthlyBefore = $pdo->query('SELECT meeting_day,meeting_time FROM clients WHERE id=' . $kc)->fetch();
    $extraMeeting = ['action'=>'add_extra_meeting', 'client_id'=>(string)$kc,
        'extra_meeting_date'=>date('Y-m-d', strtotime('-2 days')), 'extra_meeting_purpose'=>"Campaign priorities\nReview the <launch plan>",
        'extra_meeting_remarks'=>'Internal discussion <follow-up>', 'extra_meeting_key'=>bin2hex(random_bytes(16))];
    $emptyPurpose = $admin->post($extraMeetingsPath, ['extra_meeting_purpose'=>''] + $extraMeeting);
    ok($emptyPurpose['status'] === 200 && str_contains($emptyPurpose['body'], 'value="'.$kc.'" selected>Kiran Foods') &&
        str_contains($emptyPurpose['body'], 'Internal discussion &lt;follow-up&gt;') &&
        (int) val('SELECT COUNT(*) FROM client_extra_meetings WHERE client_id=?', [$kc]) === 0,
        'the form keeps the selected client and remarks when purpose is missing');
    $meetingSaved = $admin->post($extraMeetingsPath, $extraMeeting);
    ok($meetingSaved['status'] === 303 && $meetingSaved['headers']['location'] === $extraMeetingsPath.'?client='.$kc.'#meeting-history' &&
        str_contains($admin->req($meetingSaved['headers']['location'])['body'], 'Internal discussion &lt;follow-up&gt;') &&
        $admin->post($monthlyPath, $extraMeeting)['status'] === 303 &&
        (int) val('SELECT COUNT(*) FROM client_extra_meetings WHERE client_id=?', [$kc]) === 1 &&
        val('SELECT remarks FROM client_extra_meetings WHERE client_id=?', [$kc]) === $extraMeeting['extra_meeting_remarks'] &&
        $pdo->query('SELECT meeting_day,meeting_time FROM clients WHERE id='.$kc)->fetch() === $monthlyBefore,
        'saving and retrying an extra meeting keeps its remarks and the regular monthly schedule');
    $clientMeetings = $client->req('client-monthly-meeting.php')['body'];
    $staffProfile = $admin->req('client-profile.php?id='.$kc)['body'];
    $clientDetails = $client->req('client-details.php')['body'];
    ok(str_contains($clientMeetings, 'Review the &lt;launch plan&gt;') &&
        str_contains($clientMeetings, 'datetime="'.$extraMeeting['extra_meeting_date'].'"') &&
        strpos($clientMeetings, 'id="extra-meetings"') < strpos($clientMeetings, '<h2>Schedule</h2>') &&
        str_contains($admin->req($monthlyPath)['body'], 'Internal discussion &lt;follow-up&gt;') &&
        str_contains($staffProfile, 'id="meeting-details"') && str_contains($staffProfile, 'Internal discussion &lt;follow-up&gt;') &&
        str_contains($clientDetails, 'id="meeting-details"') && str_contains($clientDetails, 'Review the &lt;launch plan&gt;') &&
        !str_contains($clientMeetings.$clientDetails, 'Internal discussion') &&
        !str_contains($admin->req('client-monthly-meeting.php?client='.$designId)['body'], 'Campaign priorities'),
        'meeting details show the selected client’s extra meeting and keep remarks in staff views');
    $extraNotice = (int) val("SELECT id FROM notifications WHERE recipient_id=? AND title='Extra meeting added'", [$kiran]);
    ok($client->req('notification-open.php?id='.$extraNotice)['headers']['location'] === 'client-monthly-meeting.php#extra-meetings' &&
        $client->post('client-monthly-meeting.php', $extraMeeting)['status'] === 403 &&
        $mgr->post($extraMeetingsPath, $extraMeeting)['status'] === 403,
        'client gets a direct notification and the Managing Director controls entry');
    $followUpMeetings = $admin->req($followUp.'&section=visits')['body'];
    ok(str_contains($followUpMeetings, 'href="client-extra-meetings.php?client='.$kc.'"') &&
        str_contains($followUpMeetings, 'Campaign priorities') && str_contains($followUpMeetings, 'Internal discussion &lt;follow-up&gt;') &&
        !str_contains($followUpMeetings, 'name="payment_image"'),
        'the selected client’s Follow-ups Meeting details shows the extra meeting and a direct Add action');

    $withImage = [
        'action'=>'save_receipt', 'payment_date'=>date('Y-m-d'), 'amount'=>'501.25',
        'payment_request_key'=>bin2hex(random_bytes(16)), 'payment_image'=>new CURLFile($photo, 'image/png', 'payment.png'),
    ];
    $paymentPage = $followUp.'&section=payments';
    ok($admin->post($paymentPage, $withImage)['status'] === 303 && $admin->post($paymentPage, $withImage)['status'] === 303 &&
        (int) val('SELECT COUNT(*) FROM client_payments WHERE request_key=?', [$withImage['payment_request_key']]) === 1,
        'Managing Director records a payment with an image and retry keeps one receipt');
    $imagePaymentId = (int) val('SELECT id FROM client_payments WHERE request_key=?', [$withImage['payment_request_key']]);
    $imagePath = 'client-payment-image.php?id='.$imagePaymentId;
    ok(str_contains($client->req('client-payments.php')['body'], $imagePath) &&
        str_contains($admin->req($paymentPage)['body'], $imagePath) &&
        $admin->req($imagePath)['body'] === file_get_contents($photo) &&
        $client->req($imagePath)['body'] === file_get_contents($photo),
        'Managing Director and the client can open the same image from payment history');
    $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES ('Other Client','other-payer',?,'client',0)")->execute([$hash]);
    $otherPayerId = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE clients SET user_id=? WHERE client_name='Other Review Client'")->execute([$otherPayerId]);
    $otherClient = new B($base); $otherClient->login('other-payer', 'Secret123!');
    $otherReview = ['feedback'=>'Another client private feedback'] + $clientReview;
    ok($otherClient->post('client-review.php', $otherReview)['status'] === 303 &&
        str_contains($client->req('client-dashboard.php')['body'], $clientReview['feedback']) &&
        str_contains($client->req('client-reports.php?month='.$reviewMonth)['body'], $clientReview['feedback']) &&
        !str_contains($client->req('client-review.php')['body'], $otherReview['feedback']) &&
        !str_contains($admin->req($reviewsUrl)['body'], $otherReview['feedback']) &&
        !str_contains($otherClient->req('client-review.php')['body'], $clientReview['feedback']),
        'reviews stay with the client who submitted them');
    foreach (['  KIRAN foo  ', '(98765) 43210'] as $reviewQuery) {
        $matches = $admin->req($allReviewsPath.'&q='.rawurlencode($reviewQuery))['body'];
        ok(str_contains($matches, 'href="client-follow-ups.php?client='.$kc.'&amp;section=reviews#review-'.$reviewMonth.'"') &&
            str_contains($matches, $clientReview['feedback']) && str_contains($matches, '86.75%') &&
            !str_contains($matches, $otherReview['feedback']), 'review search finds the matching client for '.$reviewQuery);
    }
    $noMatches = $admin->req($allReviewsPath.'&q=unknown-business')['body'];
    ok(str_contains($noMatches, 'No reviews match that client name or phone number.') &&
        !str_contains($noMatches, $clientReview['feedback']) && !str_contains($noMatches, $otherReview['feedback']),
        'review search shows an empty result for an unknown client');
    ok($otherClient->req($imagePath)['status'] === 404 && $emp->req($imagePath)['status'] === 403 &&
        !str_contains($otherClient->req('client-monthly-meeting.php')['body'], 'Campaign priorities'),
        'another client cannot see the extra meeting or download the payment image');
    $existingPaymentEdit = 'admin-add-client.php?id='.$kc.'&edit_payment='.$paymentId;
    ok($admin->post($existingPaymentEdit, ['action'=>'update_payment', 'payment_id'=>(string)$paymentId,
        'payment_date'=>$receipt['payment_date'], 'amount'=>'1251', 'payment_image'=>new CURLFile($photo, 'image/png', 'receipt.png')])['status'] === 303 &&
        $client->req('client-payment-image.php?id='.$paymentId)['body'] === file_get_contents($photo),
        'an existing payment can receive an image through the original payment editor');
    $badImage = ['payment_request_key'=>bin2hex(random_bytes(16)), 'payment_image'=>new CURLFile($f1, 'image/png', 'invalid.png')] + $withImage;
    ok($admin->post($paymentPage, $badImage)['status'] === 200 &&
        (int) val('SELECT COUNT(*) FROM client_payments WHERE request_key=?', [$badImage['payment_request_key']]) === 0,
        'an invalid payment image does not record a payment');
    ok($admin->post($employeeForm, $marketingFields)['status'] === 303, 'marketing staff enabled for lead intake');
    ok($admin->post('admin-add-client.php?id=' . $designId, ['lead_source'=>'marketing','referrer_employee_id'=>(string)$ravi] + $intake)['status'] === 303 &&
        (int) val('SELECT referrer_employee_id FROM client_references WHERE new_client_id=?', [$designId]) === $ravi &&
        (int) val('SELECT COUNT(*) FROM client_visits WHERE client_id=?', [$designId]) === 1,
        'changing the lead source preserves one linked first visit');

    echo "Lead and payment fields on the main follow-up page\n";
    $designFollowUp = 'client-follow-ups.php?client='.$designId;
    $mainFollowUp = $admin->req($designFollowUp)['body'];
    ok(preg_match('/<select id="follow-up-lead"[^>]*>(.*?)<\/select>/s', $mainFollowUp, $leadChoices) === 1 &&
        preg_match_all('/<option value="([^"]+)"/', $leadChoices[1], $leadKeys) === 5 &&
        $leadKeys[1] === ['client','justdial','reference','walk_in','marketing'] &&
        str_contains($mainFollowUp, 'id="follow-up-marketing-lead" name="referrer_employee_id" required') &&
        str_contains($mainFollowUp, 'id="follow-up-meeting-marketing" name="meeting_marketing_id" required'),
        'the five lead choices and separate marketing fields display');
    $leadFields = [
        'action'=>'save_follow_up', 'lead_source'=>'reference', 'referrer_name'=>'Ramesh Events', 'requirement'=>"Monthly reels <priority>\nEvent posters",
        'services_taken'=>'Newsletter, AI-SEO', 'requested_on'=>date('Y-m-d', strtotime('-3 days')), 'visited_on'=>date('Y-m-d', strtotime('-2 days')),
        'attendee_type'=>'marketing', 'meeting_marketing_id'=>(string)$ravi, 'visitor_name'=>'Event coordinator',
        'client_offer'=>'0', 'lead_note'=>'Discussed the launch date',
    ];
    ok($admin->post($designFollowUp, ['referrer_name'=>''] + $leadFields)['status'] === 200 &&
        val('SELECT source FROM client_references WHERE new_client_id=?', [$designId]) === 'marketing',
        'a reference without a name leaves the previous lead intact');
    $savedFollowUp = $admin->post($designFollowUp, $leadFields);
    ok($savedFollowUp['status'] === 303 &&
        val('SELECT referrer_name FROM client_references WHERE new_client_id=?', [$designId]) === 'Ramesh Events' &&
        val('SELECT requirement FROM client_follow_ups WHERE client_id=?', [$designId]) === $leadFields['requirement'] &&
        val('SELECT quoted_price FROM client_follow_ups WHERE client_id=?', [$designId]) === '35000.00' &&
        val('SELECT services_taken FROM client_follow_ups WHERE client_id=?', [$designId]) === 'Newsletter, AI-SEO' &&
        val('SELECT visited_on FROM client_visits WHERE client_id=? AND initial_visit=1', [$designId]) === $leadFields['visited_on'] &&
        (int) val('SELECT employee_id FROM client_visits WHERE client_id=? AND initial_visit=1', [$designId]) === $ravi,
        'reference, requirements, services and the marketing attendee save together');
    $reopenedFollowUp = $admin->req($savedFollowUp['headers']['location'])['body'];
    ok(preg_match('/<dl[^>]+aria-label="Saved follow-up details">(.*?)<\/dl>/s', $reopenedFollowUp, $savedSummary) === 1 &&
        str_contains($savedSummary[1], "Monthly reels &lt;priority&gt;\nEvent posters") && str_contains($savedSummary[1], 'Newsletter, AI-SEO') &&
        str_contains($savedSummary[1], 'Ramesh Events') && str_contains($savedSummary[1], 'Ravi Kumar') &&
        str_contains($savedSummary[1], 'Event coordinator') && str_contains($savedSummary[1], date('d M Y', strtotime($leadFields['visited_on']))) &&
        str_contains($savedSummary[1], '₹35,000') && str_contains($savedSummary[1], '<dd>₹0</dd>') &&
        str_contains($savedSummary[1], 'Discussed the launch date') && str_contains($reopenedFollowUp, '>Edit follow-up details</summary>'),
        'the save redirect displays the saved follow-up details and an edit control');
    ok(str_contains($admin->req('admin-add-client.php?id='.$designId)['body'], 'value="Ramesh Events"') &&
        str_contains($admin->req('references.php')['body'], 'Ramesh Events'), 'the reference name reopens in both management screens');
    ok($admin->post($designFollowUp, ['lead_source'=>'client','referrer_client_id'=>(string)$kc,
        'attendee_type'=>'manual','visitor_name'=>'Priya from the front desk'] + $leadFields)['status'] === 303 &&
        (int) val('SELECT referrer_client_id FROM client_references WHERE new_client_id=?', [$designId]) === $kc &&
        val('SELECT visitor_name FROM client_visits WHERE client_id=? AND initial_visit=1', [$designId]) === 'Priya from the front desk' &&
        (int) val('SELECT COUNT(*) FROM client_visits WHERE client_id=?', [$designId]) === 1,
        'client referral and typed attendee update the same visit');
    foreach (['justdial','walk_in','marketing'] as $leadChoice) {
        ok($admin->post($designFollowUp, ['lead_source'=>$leadChoice,'referrer_employee_id'=>(string)$ravi] + $leadFields)['status'] === 303 &&
            val('SELECT source FROM client_references WHERE new_client_id=?', [$designId]) === $leadChoice, "the main form saves the $leadChoice lead source");
    }

    $secondFollowUpPayment = ['action'=>'save_receipt','payment_slot'=>'2','payment_request_key'=>bin2hex(random_bytes(16)),
        'payment_date'=>date('Y-m-d', strtotime('-1 day')),'amount'=>'800','payment_method'=>'Bank transfer','payment_note'=>'Cleared by NEFT'];
    ok($admin->post($designFollowUp, $secondFollowUpPayment)['status'] === 303 &&
        $admin->post($designFollowUp, $secondFollowUpPayment)['status'] === 303 &&
        (int) val('SELECT COUNT(*) FROM client_payments WHERE client_id=? AND follow_up_slot=2', [$designId]) === 1,
        'recording the second payment first keeps it in the second slot and is safe to retry');
    $firstFollowUpPayment = ['payment_slot'=>'1','payment_request_key'=>bin2hex(random_bytes(16)),
        'payment_date'=>date('Y-m-d'),'amount'=>'1200','payment_method'=>'UPI', 'payment_note'=>'Scan to pay'] + $secondFollowUpPayment;
    ok($admin->post($designFollowUp, $firstFollowUpPayment)['status'] === 303 &&
        val('SELECT payment_method FROM client_payments WHERE client_id=? AND follow_up_slot=1', [$designId]) === 'UPI' &&
        val('SELECT payment_method FROM client_payments WHERE client_id=? AND follow_up_slot=2', [$designId]) === 'Bank transfer' &&
        val('SELECT paid_amount FROM clients WHERE id=?', [$designId]) === '2000.00',
        'both payment methods keep their slots and update the existing payment ledger');
    $paymentSummary = $admin->req($designFollowUp)['body'];
    ok(preg_match('/<dl[^>]+aria-label="Saved first payment">(.*?)<\/dl>/s', $paymentSummary, $firstReceiptSummary) === 1 &&
        str_contains($firstReceiptSummary[1], '₹1,200') && str_contains($firstReceiptSummary[1], 'UPI') &&
        preg_match('/<dl[^>]+aria-label="Saved second payment">(.*?)<\/dl>/s', $paymentSummary, $secondReceiptSummary) === 1 &&
        str_contains($secondReceiptSummary[1], '₹800') && str_contains($secondReceiptSummary[1], 'Cleared by NEFT'),
        'both saved payments are visible on the follow-up page');
    $secondFollowUpId = val('SELECT id FROM client_payments WHERE client_id=? AND follow_up_slot=2', [$designId]);
    ok($admin->post($designFollowUp, ['payment_id'=>(string)$secondFollowUpId] + $firstFollowUpPayment)['status'] === 200 &&
        val('SELECT amount FROM client_payments WHERE id=?', [$secondFollowUpId]) === '800.00',
        'the first-payment form cannot edit the second receipt');

    echo "Managing Director ongoing projects and added services\n";
    $servicePage = $admin->req('admin-add-client.php?id=' . $designId)['body'];
    ok(val('SELECT services FROM clients WHERE id=?', [$designId]) === 'newsletter,ai_seo' &&
        preg_match('/<h3>Services required [^<]+<\/h3>.*?<div class="cl-services">(.*?)<\/div>/s', $servicePage, $serviceBlock) === 1 &&
        str_contains($serviceBlock[1], 'value="newsletter" checked') &&
        str_contains($serviceBlock[1], 'value="ai_seo" checked') &&
        !str_contains($servicePage, 'Technical work'),
        'Newsletter and AI-SEO save and reopen checked in the main services list');
    ok(str_contains($servicePage, '>Intro<textarea name="intro_notes"') &&
        str_contains($servicePage, '>Outro<textarea name="outro_notes"') &&
        str_contains($servicePage, 'Use animated logo</textarea>') && str_contains($servicePage, 'End card</textarea>'),
        'the shorter Intro and Outro labels show the saved guidelines');
    $clientListPage = $admin->req('add-client.php')['body'];
    ok(preg_match('/<span>To-do<\/span>(?:<em[^>]*>\d+<\/em>)?<\/a>.*?<details class="nav-section"[^>]*><summary>.*?<span>Clients<\/span>/s', $clientListPage) &&
        preg_match('~<a href="ongoing-work\.php"[^>]*>.*?<span>Ongoing Work</span></a><a href="add-client\.php"~s', $clientListPage) &&
        preg_match('~<h2 id="ongoing-work-heading">Ongoing Work</h2>.*<h1>Projects &amp; Clients</h1>~s', $clientListPage) &&
        str_contains($clientListPage, 'id="ongoing-client-search"') && str_contains($clientListPage, 'name="project_client"') &&
        str_contains($clientListPage, 'data-phone="9123456789"') &&
        str_contains($clientListPage, 'href="add-client.php?project_client='.$designId.'#ongoing-project" aria-label="Add work for New Design Client"'),
        'Ongoing Work is in the sidebar and above Projects & Clients, with search and a client picker');
    $ongoingPath = 'add-client.php?project_client=' . $designId;
    $ongoing = ['action'=>'save_ongoing_project', 'project_client'=>(string)$designId, 'ongoing_project'=>"Newsletter draft ready.\nAI-SEO audit <in progress>."];
    $updatedProject = $admin->post($ongoingPath, $ongoing);
    ok($updatedProject['status'] === 303 && $updatedProject['headers']['location'] === $ongoingPath.'#ongoing-project' &&
        val('SELECT ongoing_project FROM clients WHERE id=?', [$designId]) === $ongoing['ongoing_project'],
        'Managing Director saves the selected client’s ongoing work');
    $managerList = $mgr->req($ongoingPath)['body'];
    $projectsWithWork = $admin->req('add-client.php')['body'];
    $selectedProject = $admin->req($ongoingPath)['body'];
    ok(!str_contains($projectsWithWork, 'class="client-project-saved"') &&
        str_contains($selectedProject, 'id="current-ongoing-work">Newsletter draft ready.') &&
        str_contains($projectsWithWork, 'href="'.$ongoingPath.'&amp;edit_work=1#ongoing-project"') &&
        str_contains($admin->req($ongoingPath.'&edit_work=1')['body'], '<details class="simple-details" open>') &&
        !str_contains($admin->req('client-profile.php?id='.$designId)['body'], 'id="ongoing-project-heading"') &&
        str_contains($managerList, 'Newsletter draft ready') && !str_contains($managerList, 'name="ongoing_project"'),
        'Projects & Clients opens the selected client’s work and keeps the saved work list on the sidebar page');
    $clientProject = ['project_client'=>(string) $kc, 'ongoing_project'=>'Kiran campaign <in progress>.'] + $ongoing;
    ok($admin->post('add-client.php?project_client='.$kc, $clientProject)['status'] === 303 &&
        str_contains($client->req('client-details.php')['body'], 'Kiran campaign &lt;in progress&gt;.') &&
        !str_contains($otherClient->req('client-details.php')['body'], 'Kiran campaign'),
        'the ongoing project appears in the matching client’s Project details');
    $savedWorkPage = 'ongoing-work.php';
    $savedWorkPath = $savedWorkPage.'?project_client='.$designId;
    $savedWork = $admin->req($savedWorkPage)['body'];
    $selectedWork = $admin->req($savedWorkPath)['body'];
    ok(str_contains($savedWork, '<h1 id="ongoing-work-heading">Ongoing Work</h1>') &&
        str_contains($savedWork, '<h3>Saved work</h3>') &&
        str_contains($savedWork, 'href="'.$savedWorkPath.'#ongoing-project"') &&
        str_contains($savedWork, 'class="client-project-text">Newsletter draft ready.') &&
        str_contains($savedWork, 'class="client-project-text">Kiran campaign') &&
        preg_match('~<textarea id="ongoing-project-text"[^>]*>Newsletter draft ready\.\s+AI-SEO audit &lt;in progress&gt;\.</textarea>~', $selectedWork) &&
        $mgr->req($savedWorkPage)['status'] === 403,
        'the sidebar page lists saved work and opens the selected client’s full update for the Managing Director');
    $sidebarUpdate = 'Newsletter update from Ongoing Work';
    $result = $admin->post($savedWorkPath, ['ongoing_project'=>$sidebarUpdate] + $ongoing);
    ok($result['status'] === 303 && $result['headers']['location'] === $savedWorkPath.'#ongoing-project' &&
        str_contains($admin->req($ongoingPath)['body'], 'id="current-ongoing-work">'.$sidebarUpdate.'</p>'),
        'saving in the sidebar page reopens the client and updates the work in Projects & Clients as well');
    ok($emp->post($ongoingPath, $ongoing)['status'] === 403 && $mgr->post($ongoingPath, $ongoing)['status'] === 403 &&
        $admin->post($ongoingPath, ['ongoing_project'=>str_repeat('x', 5001)] + $ongoing)['status'] === 200 &&
        val('SELECT ongoing_project FROM clients WHERE id=?', [$designId]) === $sidebarUpdate,
        'unauthorized and invalid edits leave ongoing work intact');
    $pdo->prepare("INSERT INTO users (full_name,username,password_hash,role,must_change_password) VALUES ('SEO Analyst','seo-work',?,'employee',0)")->execute([$hash]);
    $seoUserId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO employee_profiles (user_id,department_id) SELECT ?,id FROM departments WHERE code='seo'")->execute([$seoUserId]);
    $seoBrowser = new B($base);
    $seoBrowser->login('seo-work', 'Secret123!');
    ok(str_contains($seoBrowser->req('employee-daily-work.php')['body'], 'name="work_type" value="ai_seo"') &&
        $seoBrowser->post('employee-daily-work.php', ['action'=>'save_entry', 'client_id'=>(string)$designId,
            'work_type'=>'ai_seo', 'task_title'=>'AI visibility audit', 'task_status'=>'completed', 'remark'=>'Audit complete',
            'submit_mode'=>'submitted'])['status'] === 303 &&
        val("SELECT work_type FROM daily_work_entries WHERE task_title='AI visibility audit'") === 'ai_seo',
        'SEO employees can record AI-SEO in daily work');

    $pdo->prepare("UPDATE clients SET client_type='non-premium',package='Non Premium Package' WHERE id=?")->execute([$kc]);
    foreach (['client-dashboard.php','client-details.php','client-payments.php'] as $page) {
        ok(!preg_match('/non[ -]premium/i', $client->req($page)['body']), "non-premium label hidden on $page");
    }
    $proofPost = ['action'=>'submit_requirement', 'return'=>'payments', 'tasks[0][type]'=>'payment', 'tasks[0][proof_entry]'=>'1'];
    ok($client->post('client-reuirement.php', ['tasks[0][proof_url]'=>'https://example.com/upi-proof','tasks[0][payment_method]'=>'UPI'] + $proofPost)['status'] === 303 &&
        val('SELECT payment_proof_url FROM client_requirements WHERE client_id=? AND payment_proof_url IS NOT NULL', [$kc]) === 'https://example.com/upi-proof',
        'client submits a UPI proof link without a transaction ID');
    ok(str_contains($admin->req('client-reuirement.php?client=' . $kc . '&show=payment-proofs')['body'], 'https://example.com/upi-proof'),
        'Managing Director can open the proof link');
    ok($client->post('client-reuirement.php', ['tasks[0][amount]'=>'250.01','tasks[0][paid_on]'=>date('Y-m-d'),'tasks[0][payment_method]'=>'Cash'] + $proofPost)['status'] === 303 &&
        (int) val("SELECT COUNT(*) FROM client_requirements WHERE client_id=? AND brief LIKE '%250.01%Method: Cash%'", [$kc]) === 1,
        'client can enter payment details manually');
    ok($client->post('client-reuirement.php', ['task_files_0[]'=>new CURLFile($photo, 'image/png', 'upi-proof.png')] + $proofPost)['status'] === 303,
        'client can submit a proof photo');
    $proofFileId = (int) val("SELECT f.id FROM requirement_files f JOIN client_requirements r ON r.id=f.requirement_id
        WHERE r.client_id=? AND f.original_file_name='upi-proof.png'", [$kc]);
    $tmp[] = dirname(__DIR__).'/'.val('SELECT file_path FROM requirement_files WHERE id=?', [$proofFileId]);
    $clientPhotoPath = 'download-requirement-file.php?id='.$proofFileId;
    ok($admin->req($clientPhotoPath)['body'] === file_get_contents($photo) &&
        str_contains($client->req('client-payments.php')['body'], $clientPhotoPath),
        'Managing Director can read the uploaded photo and the client sees it in payment history');
    $proofRowId = (int) val('SELECT requirement_id FROM requirement_files WHERE id=?', [$proofFileId]);
    ok($admin->post('client-reuirement.php?client='.$kc, ['action'=>'confirm_payment','requirement_id'=>(string)$proofRowId,
        'amount'=>'250','payment_date'=>date('Y-m-d')])['status'] === 303 &&
        str_contains($client->req('client-payments.php')['body'], $clientPhotoPath),
        'the original client photo remains visible after the payment is confirmed');

    $schedulePath = 'content-schedule.php?add=1';
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $schedule = ['action'=>'save_schedule','client_id'=>(string)$kc,'employee_id'=>(string)$ravi,'content_type'=>'reel','purpose'=>'send',
        'platforms'=>['Instagram'],'items'=>[['title'=>'Approval workflow reel','date'=>$tomorrow,'time'=>'14:00','links'=>'https://example.com/reel.mp4']]];
    ok($admin->post($schedulePath, $schedule)['status'] === 303, 'delivery schedule saves its own date and assignee');
    $sendId = (int) val("SELECT id FROM content_schedule WHERE title='Approval workflow reel' AND purpose='send'");
    ok(!str_contains($client->req('content-schedule.php')['body'], 'Approval workflow reel') &&
        str_contains($emp->req('content-schedule.php')['body'], 'Approval workflow reel'), 'scheduled delivery is visible to the assignee');
    $emp->post('content-schedule.php', ['action'=>'mark_done','id'=>$sendId]);
    ok(val('SELECT status FROM content_schedule WHERE id=?', [$sendId]) === 'done' &&
        str_contains($client->req('content-schedule.php')['body'], 'Approval workflow reel'), 'sent reel is available in client Content');
    $publishPath = 'content-schedule.php?publish=' . $sendId;
    $publish = ['action'=>'schedule_publish','publish_date'=>$tomorrow,'publish_time'=>'16:00'];
    ok($emp->post($publishPath, $publish)['status'] === 200 &&
        !val('SELECT COUNT(*) FROM content_schedule WHERE source_schedule_id=?', [$sendId]), 'approval is required before scheduling the post');
    $r = $client->post($publishPath, ['approved'=>'1'] + $publish);
    ok($r['status'] === 303 && val('SELECT scheduled_at FROM content_schedule WHERE source_schedule_id=?', [$sendId]) === $tomorrow . ' 16:00:00',
        'client approves the reel and chooses an independent posting time');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND sender_id=? AND title LIKE 'Client approved posting%'", [$ravi,$kiran]) === 1,
        'client approval alerts the scheduled employee');
    $postId = (int) val('SELECT id FROM content_schedule WHERE source_schedule_id=?', [$sendId]);
    ok($emp->post($publishPath, ['approved'=>'1','publish_time'=>'17:00'] + $publish)['status'] === 303 &&
        (int) val('SELECT COUNT(*) FROM content_schedule WHERE source_schedule_id=?', [$sendId]) === 1, 'rescheduling updates the existing posting entry');
    $pdo->prepare('UPDATE content_schedule SET scheduled_at=? WHERE id=?')->execute([date('Y-m-d H:i:s', strtotime('+5 minutes')), $postId]);
    $reminderBrowser = new B($base);
    $reminderBrowser->login('ravi', 'Secret123!');
    $reminderBrowser->req('notifications-poll.php?after=0');
    ok((int) val("SELECT COUNT(*) FROM notifications WHERE recipient_id=? AND title LIKE 'Scheduled post due%' AND message LIKE 'Approval workflow reel%'", [$ravi]) === 1,
        'posting reminder goes to the assigned employee once');
    $emp->post('content-schedule.php', ['action'=>'mark_done','id'=>$postId]);
    ok(val('SELECT status FROM content_schedule WHERE id=?', [$postId]) === 'done' &&
        substr_count($client->req('content-schedule.php')['body'], 'Approval workflow reel') === 1, 'posting completion keeps the client delivery history to one item');

    echo "Client Payments & Reviews actions\n";
    $paymentIndex = 'client-follow-ups.php?view=clients&section=payments';
    $kiranPayments = $followUp.'&section=payments';
    $paymentsPage = $admin->req($paymentIndex)['body'];
    ok(str_contains($paymentsPage, 'id="client-payment-search"') && str_contains($paymentsPage, '<th>Paid</th><th>Balance due</th>') &&
        str_contains($paymentsPage, 'Kiran Foods') && str_contains($paymentsPage, 'Other Review Client') &&
        str_contains($paymentsPage, 'section=payments&amp;add=1#payment-form') && $mgr->req($paymentIndex)['status'] === 403,
        'payments directory shows all clients, totals and Add payment for the Managing Director');
    $addReceiptUrl = $kiranPayments.'&add=1';
    $addReceiptPage = $admin->req($addReceiptUrl)['body'];
    ok(str_contains($addReceiptPage, 'id="payment-form" open') && !str_contains($addReceiptPage, 'Payment start date and notes') &&
        !str_contains($addReceiptPage, 'name="initiated_on"') && !str_contains($addReceiptPage, 'name="payment_note"'),
        'Add payment opens the selected client form without the start date and notes fields');
    $paidBeforeDeleteTest = val('SELECT paid_amount FROM clients WHERE id=?', [$kc]);
    $balanceBeforeDeleteTest = val('SELECT remaining_amount FROM clients WHERE id=?', [$kc]);
    $managePayment = ['action'=>'save_receipt', 'payment_request_key'=>bin2hex(random_bytes(16)),
        'payment_date'=>date('Y-m-d'), 'amount'=>'325.50', 'payment_method'=>'UPI', 'payment_note'=>'New payment from directory',
        'payment_image'=>new CURLFile($photo, 'image/png', 'receipt.png')];
    ok($admin->post($addReceiptUrl, $managePayment)['status'] === 303, 'payment saves from the directory form');
    $managedId = (int) val('SELECT id FROM client_payments WHERE request_key=?', [$managePayment['payment_request_key']]);
    $managedImage = 'client-payment-image.php?id='.$managedId;
    $viewManagedPayment = $admin->req($kiranPayments.'&receipt='.$managedId)['body'];
    ok(str_contains($viewManagedPayment, 'id="payment-details-heading">Payment details') &&
        str_contains($viewManagedPayment, '<dt>Payment method</dt><dd>UPI</dd>') &&
        str_contains($viewManagedPayment, '<dt>Date received</dt><dd>'.date('d M Y').'</dd>') &&
        str_contains($viewManagedPayment, $managedImage) && str_contains($viewManagedPayment, $managePayment['payment_note']),
        'View payment shows the date, method, notes and screenshot');
    $editPaymentUrl = $kiranPayments.'&payment='.$managedId;
    unset($managePayment['payment_image']);
    $paymentEdit = array_diff_key($managePayment, ['payment_note'=>true]);
    ok($admin->post($editPaymentUrl, ['payment_id'=>(string)$managedId, 'amount'=>'425.50', 'payment_method'=>'Bank transfer'] + $paymentEdit)['status'] === 303 &&
        val('SELECT paid_amount FROM clients WHERE id=?', [$kc]) === number_format((float)$paidBeforeDeleteTest + 425.50, 2, '.', '') &&
        val('SELECT payment_note FROM client_payments WHERE id=?', [$managedId]) === $managePayment['payment_note'] &&
        str_contains($admin->req($kiranPayments.'&receipt='.$managedId)['body'], '<dt>Payment method</dt><dd>Bank transfer</dd>'),
        'Edit payment updates the detail view and totals while keeping the saved note');
    $deleteReceipt = ['action'=>'delete_receipt', 'payment_id'=>(string)$managedId];
    ok($mgr->post($kiranPayments, $deleteReceipt)['status'] === 403 &&
        $admin->post('client-follow-ups.php?client='.$designId.'&section=payments', $deleteReceipt)['status'] === 200 &&
        val('SELECT deleted_at FROM client_payments WHERE id=?', [$managedId]) === null,
        'payment deletion is scoped to the Managing Director and the selected client');
    ok($admin->post($kiranPayments, $deleteReceipt)['status'] === 303 &&
        $admin->post($kiranPayments, $deleteReceipt)['status'] === 303 &&
        $admin->post($addReceiptUrl, $managePayment)['status'] === 200 &&
        val('SELECT paid_amount FROM clients WHERE id=?', [$kc]) === $paidBeforeDeleteTest &&
        val('SELECT remaining_amount FROM clients WHERE id=?', [$kc]) === $balanceBeforeDeleteTest &&
        !str_contains($admin->req($kiranPayments)['body'], $managePayment['payment_note']) &&
        !str_contains($client->req('client-payments.php')['body'], $managedImage) &&
        $client->req($managedImage)['status'] === 404 && $client->req('client-payment-statement.php?payment='.$managedId)['status'] === 404,
        'Delete payment restores the balance, removes the receipt from both views and survives retries');
    $proofReceiptId = (int) val('SELECT id FROM client_payments WHERE request_key=?', ['proof-'.$proofRowId]);
    ok($admin->post($kiranPayments, ['payment_id'=>(string)$proofReceiptId] + $deleteReceipt)['status'] === 303 &&
        val('SELECT status FROM client_requirements WHERE id=?', [$proofRowId]) === 'cancelled',
        'deleting a confirmed proof receipt updates its payment confirmation');

    $otherReviewClientId = (int) val('SELECT id FROM clients WHERE user_id=?', [$otherPayerId]);
    $otherReviewsUrl = 'client-follow-ups.php?client='.$otherReviewClientId.'&section=reviews';
    $otherReviewDetails = $admin->req($otherReviewsUrl.'&review='.$reviewMonth)['body'];
    ok(str_contains($otherReviewDetails, 'id="review-details-heading">Review details') &&
        str_contains($otherReviewDetails, '<dt>Submitted by</dt><dd>Other Client</dd>') && str_contains($otherReviewDetails, $otherReview['feedback']),
        'View review shows the client author and submitted feedback');
    $reviewEditUrl = $otherReviewsUrl.'&edit_review='.$reviewMonth;
    $reviewEdit = ['action'=>'edit_client_review', 'review_month'=>$reviewMonth, 'score'=>'88.50', 'feedback'=>'Updated review feedback'];
    ok($mgr->post($reviewEditUrl, $reviewEdit)['status'] === 403 &&
        $admin->post($reviewEditUrl, ['score'=>'101'] + $reviewEdit)['status'] === 200 &&
        $admin->post($reviewEditUrl, $reviewEdit)['status'] === 303 &&
        val('SELECT updated_by FROM client_monthly_reviews WHERE client_id=? AND review_month=?', [$otherReviewClientId,$reviewMonth.'-01']) == $otherPayerId &&
        str_contains($otherClient->req('client-review.php')['body'], $reviewEdit['feedback']),
        'Edit review validates the rating and preserves the original client author');
    ok($admin->post($otherReviewsUrl, ['action'=>'delete_client_review','review_month'=>$reviewMonth])['status'] === 303 &&
        !(int) val('SELECT COUNT(*) FROM client_monthly_reviews WHERE client_id=? AND review_month=?', [$otherReviewClientId,$reviewMonth.'-01']) &&
        str_contains($admin->req($allReviewsPath)['body'], $clientReview['feedback']),
        'Delete review removes the selected review and preserves other clients’ reviews');

    echo "Repeat billing entries and saved industries\n";
    $billingClient = [
        'client_profile'=>'1', 'client_name'=>'Custom Industry Billing Client', 'website_url'=>'', 'industry'=>'Solar & storage',
        'starting_date'=>'2026-09-01', 'package'=>'Main project', 'billing_cycle'=>'quarterly', 'billing_status'=>'received',
        'team_notes'=>'Primary billing instructions', 'payment_total'=>'2000', 'client_status'=>'paused',
        'login_username'=>'billing-example', 'login_password'=>'Secret123!', 'client_billing_entries'=>'1',
        'billing_entries'=>[
            ['starting_date'=>'2026-09-15', 'package'=>'Retainer renewal', 'billing_cycle'=>'quarterly', 'billing_status'=>'pending', 'team_notes'=>'Call to confirm'],
            ['starting_date'=>'2026-10-01', 'package'=>'One-off design', 'billing_cycle'=>'one_time', 'billing_status'=>'other', 'team_notes'=>'Separate quote'],
        ],
    ];
    ok($admin->post('admin-add-client.php', $billingClient)['status'] === 303, 'Add Client accepts a typed industry and multiple billing entries');
    $billingId = (int) val('SELECT id FROM clients WHERE user_id=(SELECT id FROM users WHERE username=?)', ['billing-example']);
    $billingEdit = 'admin-add-client.php?id='.$billingId;
    $storedEntries = json_decode((string) val('SELECT billing_entries FROM clients WHERE id=?', [$billingId]), true, 512, JSON_THROW_ON_ERROR);
    $billingPage = $admin->req($billingEdit)['body'];
    ok($storedEntries[0]['billing_status'] === 'pending' && $storedEntries[0]['starting_date'] === '2026-09-15' &&
        $storedEntries[0]['team_notes'] === 'Call to confirm' && $storedEntries[1]['billing_status'] === 'other' &&
        $storedEntries[1]['package'] === 'One-off design' && $storedEntries[1]['billing_cycle'] === 'one_time' &&
        val('SELECT billing_status FROM clients WHERE id=?', [$billingId]) === 'received' &&
        val('SELECT paid_amount FROM clients WHERE id=?', [$billingId]) === '0.00' &&
        str_contains($billingPage, 'name="billing_entries[1][starting_date]" type="date" value="2026-10-01"') &&
        str_contains($billingPage, '<option value="other" selected>Other</option>') &&
        !str_contains($billingPage, '<legend>Billing cycle</legend>') && !str_contains($billingPage, 'name="billing_cycle"') &&
        !str_contains($billingPage, 'Project / invoice name') && !str_contains($billingPage, 'name="package"') &&
        str_contains($billingPage, 'type="hidden" name="billing_entries[1][billing_cycle]" value="one_time"') &&
        str_contains($billingPage, 'type="hidden" name="billing_entries[1][package]" value="One-off design"'),
        'billing status reopens with prior entry details retained');
    $billingBrowser = new B($base); $billingBrowser->login('billing-example', 'Secret123!');
    ok(str_contains($admin->req('admin-add-client.php')['body'], '<option value="Solar &amp; storage"></option>') &&
        str_contains($admin->req('client-profile.php?id='.$billingId)['body'], '<dt>Industry</dt><dd>Solar &amp; storage</dd>') &&
        str_contains($billingBrowser->req('client-details.php')['body'], 'class="pd-industry">Solar &amp; storage</p>'),
        'saved industry is suggested on Add Client and appears on both profile views');
    $clientDirectory = $admin->req('add-client.php')['body'];
    ok(val('SELECT client_status FROM clients WHERE id=?', [$billingId]) === 'paused' &&
        str_contains($billingPage, 'name="client_status" value="paused" checked') &&
        str_contains($clientDirectory, 'data-client-id="'.$billingId.'" data-status="paused"') &&
        str_contains($clientDirectory, 'class="badge client-status is-paused">Paused</span>'),
        'Paused saves in Add Client and appears in the directory status');
    ok(preg_match('~<div class="client-list-controls">.*?<select id="client-list-client".*?<select id="client-list-status".*?<a class="button" href="admin-add-client\.php">\+ Add client</a>~s', $clientDirectory) === 1 &&
        str_contains($clientDirectory, '<option value="active" selected>Active</option>') &&
        str_contains($clientDirectory, '<option value="on_hold">On hold</option>') &&
        str_contains($clientDirectory, '<option value="paused">Paused</option>') &&
        !str_contains($clientDirectory, 'id="clientSearch"'),
        'the client and status dropdowns share the Add client row with Active selected');
    $billingClient['login_password'] = '';
    $invalidBilling = $billingClient;
    $invalidBilling['billing_entries'][0]['billing_status'] = 'invalid';
    ok($admin->post($billingEdit, $invalidBilling)['status'] === 200 &&
        json_decode((string) val('SELECT billing_entries FROM clients WHERE id=?', [$billingId]), true) === $storedEntries,
        'invalid billing status leaves saved entries intact');
    $olderBillingForm = array_diff_key($billingClient, array_flip(['industry', 'billing_status', 'client_billing_entries', 'billing_entries', 'billing_cycle', 'package', 'client_status']));
    ok($admin->post($billingEdit, $olderBillingForm)['status'] === 303 &&
        val('SELECT industry FROM clients WHERE id=?', [$billingId]) === 'Solar & storage' &&
        val('SELECT billing_status FROM clients WHERE id=?', [$billingId]) === 'received' &&
        val('SELECT client_status FROM clients WHERE id=?', [$billingId]) === 'paused' &&
        val('SELECT billing_cycle FROM clients WHERE id=?', [$billingId]) === 'quarterly' &&
        val('SELECT package FROM clients WHERE id=?', [$billingId]) === 'Main project' &&
        json_decode((string) val('SELECT billing_entries FROM clients WHERE id=?', [$billingId]), true) === $storedEntries,
        'submitting the older client form preserves the saved industry and billing entries');
    unset($billingClient['billing_entries']);
    ok($admin->post($billingEdit, $billingClient)['status'] === 303 &&
        val('SELECT billing_entries FROM clients WHERE id=?', [$billingId]) === null &&
        val('SELECT package FROM clients WHERE id=?', [$billingId]) === 'Main project',
        'removing all extra entries keeps the main billing details');

    echo "Managing Director password change\n";
    $directorDashboard = $admin->req('admin-dashboard.php')['body'];
    ok(preg_match('~<a href="change-password\.php"[^>]*><svg[^>]*>.*?</svg><span>Change password</span></a>~s', $directorDashboard) === 1 &&
        $admin->req('change-password.php')['status'] === 200, 'Managing Director sidebar opens Change password');
    $directorPassword = 'Director-Updated-123!';
    $changedPassword = $admin->post('change-password.php', ['current_password'=>'Secret123!',
        'new_password'=>$directorPassword, 'confirm_password'=>$directorPassword]);
    ok($changedPassword['status'] === 303 && $changedPassword['headers']['location'] === 'change-password.php' &&
        password_verify($directorPassword, val('SELECT password_hash FROM users WHERE id=?', [$md])) &&
        str_contains($admin->req('change-password.php')['body'], 'Password updated.'),
        'Managing Director can change their password and continue using the portal');
    $directorLogin = new B($base);
    $directorLogin->login('md', $directorPassword);

    echo "Pages load\n";
    foreach (['admin-dashboard.php', 'client-monthly-meeting.php', 'add-client.php', 'invoices.php?add=1&type=quotation'] as $page) { $p = $admin->req($page); ok($p['status'] === 200, "MD $page"); }
    foreach (['client-dashboard.php', 'client-monthly-meeting.php', 'client-details.php', 'client-payments.php'] as $page) { $p = $client->req($page); ok($p['status'] === 200, "client $page"); }
    if ($dump = getenv('CU_DUMP')) { foreach (['dash' => $dash, 'mm' => $cp, 'inv' => $nf, 'chat' => $chat, 'rw' => $rw, 'pr' => $pr, 'qp' => $qp] as $k => $v) file_put_contents($dump . "-$k.html", $v['body']); }

    echo "\nAll $checks checks passed.\n";
} catch (Throwable $e) {
    echo "\n" . $e->getMessage() . "\n";
    if (isset($log) && is_file($log)) echo "--- server log ---\n" . substr((string) file_get_contents($log), -3000) . "\n";
    $failed = true;
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    if (preg_match('/^bhavi_portal_test_[a-f0-9]{12}$/D', $database)) $pdo->exec("DROP DATABASE IF EXISTS `$database`");
    foreach ($tmp as $t) @unlink($t);
}
exit(!empty($failed) ? 1 : 0);
