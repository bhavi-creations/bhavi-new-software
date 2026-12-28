<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/credentials.php';
require_once __DIR__ . '/persistent-login.php';
require_once __DIR__ . '/page-access.php';
require_once __DIR__ . '/admin-scope.php';
require_once __DIR__ . '/chunk-upload.php';

date_default_timezone_set('Asia/Kolkata');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('bhavi_portal');
    session_set_cookie_params([
        'lifetime' => PORTAL_COOKIE_LIFETIME, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') chunked_files_apply(); // big files already sent in pieces (upload-chunk.php)
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    try {
        $config = require dirname(__DIR__) . '/config.php';
        $pdo = portal_connect($config);
    } catch (Throwable $e) {
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1049) {
            redirect('setup.php');
        }
        error_log($e->getMessage());
        http_response_code(503);
        exit('Database unavailable. Check config.live.php on your hosting server or config.local.php on localhost, and confirm the database user has access to the database.');
    }
    try {
        require_once dirname(__DIR__) . '/database/install.php';
        portal_ensure_schema($pdo, $config['db_name']);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        http_response_code(503);
        exit('Database update could not finish. Check the PHP error log and database table permissions, then run database/install.php from the terminal or open setup.php to retry.');
    }
    return $pdo;
}
function query(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function rows(string $sql, array $params = []): array { return query($sql, $params)->fetchAll(); }
function one(string $sql, array $params = []): ?array { return query($sql, $params)->fetch() ?: null; }
function count_value(string $sql, array $params = []): int { return (int) query($sql, $params)->fetchColumn(); }
function h($value): string { return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function today(): string { return date('Y-m-d'); }
function redirect(string $path): void { header('Location: ' . $path, true, 303); exit; }
function fail(int $status, string $message): void { http_response_code($status); exit(h($message)); }
function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function check_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { fail(405, 'Use the form to submit this request.'); }
    current_user(); // Restore persistent authentication before checking an open form.
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH']??0)>0) {
        $limit=trim(ini_get('post_max_size')); $bytes=(float)$limit;
        $unit=strtolower(substr($limit,-1));
        $bytes*= match($unit) { 'g'=>1024**3, 'm'=>1024**2, 'k'=>1024, default=>1 };
        if ($bytes>0 && (int)$_SERVER['CONTENT_LENGTH']>$bytes) fail(413,'The upload exceeds the server limit of '.$limit.'. Upload fewer documents at a time.');
    }
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf'])) { fail(419, 'Your form expired. Refresh the page and try again.'); }
}
function flash(string $message, string $type = 'success'): void { $_SESSION['flash'][] = ['message' => $message, 'type' => $type]; }
function current_user(): ?array
{
    static $loaded = false, $user = null;
    if (!$loaded) {
        $loaded = true;
        if (!isset($_SESSION['user_id'])) restore_browser_login();
        if (isset($_SESSION['user_id'])) {
            $user = one('SELECT u.*, ep.department_id, ep.designation, d.code AS department_code, d.name AS department_name FROM users u LEFT JOIN employee_profiles ep ON ep.user_id=u.id LEFT JOIN departments d ON d.id=ep.department_id WHERE u.id=? AND u.account_status=\'active\' AND u.deleted_at IS NULL', [$_SESSION['user_id']]);
            if ($user && $user['role']==='client' && !one('SELECT id FROM clients WHERE user_id=? AND deleted_at IS NULL AND is_active=1',[$user['id']])) $user=null;
            if ($user && !maintain_browser_login($user)) $user=null;
            // An employee on a page the Managing Director gave them works with Managing Director rights there.
            if ($user && $user['role']==='employee' && ($feature=page_access_for_request((int)$user['id']))) { $user['real_role']='employee'; $user['access_feature']=$feature; $user['role']='admin'; }
            if (!$user) { revoke_browser_login(); unset($_SESSION['user_id'],$_SESSION['auth_selector'],$_SESSION['auth_fingerprint']); }
            // Login 1 and Login 2 are limited to their assigned pages; the main MD account can open both areas.
            if ($user && PHP_SAPI !== 'cli' && ($scope = admin_scope($user)) !== 'any' && !admin_scope_allows($scope, (string) ($_SERVER['SCRIPT_NAME'] ?? ''))) {
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { flash('This page is not part of your login (' . ADMIN_SCOPES[$scope] . ').', 'error'); redirect(dashboard_path($user)); }
                fail(403, 'This page is not part of your login.');
            }
        }
    }
    return $user;
}
function require_roles(array $roles = ['admin','manager','employee']): array
{
    $user = current_user();
    if (!$user) { redirect('login.php'); }
    if (!in_array($user['role'], $roles, true)) { fail(403, 'You do not have permission to access this page.'); }
    return $user;
}
function is_staff(): bool { return in_array(current_user()['role'] ?? '', ['admin','manager'], true); }
function is_seo_employee(array $user): bool
{
    return $user['role'] === 'employee' && (($user['department_code'] ?? '') === 'seo'
        || in_array(strtolower(trim($user['department_name'] ?? '')), ['seo', 'search engine optimization', 'search engine optimization (seo)'], true));
}
function dashboard_path(array $user): string
{
    if ($user['role'] === 'admin' && ($home = admin_scope_home(admin_scope($user)))) { return $home; }
    if ($user['role'] !== 'employee') { return $user['role'] . '-dashboard.php'; }
    return [
        'website' => 'website-employee-dashboard.php', 'seo' => 'seo-employee-dashboard.php',
        'design_video' => 'design-employee-dashboard.php', 'social_media' => 'socialmedia-employee-dashboard.php',
        'telecaller' => 'telecaller-employee-dashboard.php',
    ][$user['department_code'] ?? ''] ?? 'employee-dashboard.php';
}
function departments(): array { return rows('SELECT * FROM departments WHERE is_active=1 ORDER BY name'); }
function employees(): array
{
    return rows("SELECT u.id,u.full_name,u.email,u.username,u.account_status,u.avatar_path,u.created_at,ep.role_title,ep.designation,ep.joining_date,ep.department_id,d.name AS department_name,d.code AS department_code FROM users u JOIN employee_profiles ep ON ep.user_id=u.id JOIN departments d ON d.id=ep.department_id WHERE u.role='employee' AND u.deleted_at IS NULL ORDER BY u.full_name");
}
const CLIENT_STATUSES = ['active' => 'Active', 'on_hold' => 'On hold', 'paused' => 'Paused', 'lead' => 'Lead'];

/** Client project status, with Inactive reserved for an unavailable client account. */
function client_status_info(array $client): array
{
    if (array_key_exists('is_active', $client) && !(int) $client['is_active']) return ['inactive', 'Inactive'];
    $key = (string) ($client['client_status'] ?? 'active');
    return isset(CLIENT_STATUSES[$key]) ? [$key, CLIENT_STATUSES[$key]] : ['active', 'Active'];
}
/**
 * Package name safe to show to a client: '' when the Package field holds an amount (e.g. "200000", "₹50,000"),
 * because amounts are shown only on the Payments page.
 */
function client_package_name(array $client): string
{
    $package = trim((string) ($client['package'] ?? ''));
    if ($package === '' || preg_match('/^\s*(₹|rs\.?|inr)?\s*[\d,.\s]+(\/-)?\s*(rs\.?|inr|\/-|per\s+month|\/\s*month|pm)?\s*$/iu', $package)) return '';
    return $package;
}
function client_visible_package(array $client): string
{
    $package = client_package_name($client);
    if (preg_match('/^non[\s\p{Pd}]*premium(?:\s+package)?$/iu', $package)) return '';
    return $package ?: (($client['client_type'] ?? '') === 'premium' ? 'Premium' : '');
}
/** Package amount for a client: the "Package amount" field, or a number typed in the Package name field when the amount was left at 0. */
function client_package_amount(array $client): float
{
    $total = (float) ($client['payment_total'] ?? 0);
    if ($total > 0) return $total;
    $digits = preg_replace('/[^0-9.]/', '', str_replace(',', '', (string) ($client['package'] ?? '')));
    return client_package_name($client) === '' && is_numeric($digits) ? (float) $digits : 0.0;
}
function clients(): array { return rows('SELECT * FROM clients WHERE deleted_at IS NULL AND is_active=1 ORDER BY client_name'); }
function text_input(string $name, int $max = 255, bool $required = true): string
{
    if (!is_string($_POST[$name] ?? null)) { throw new InvalidArgumentException('Please enter ' . str_replace('_', ' ', $name) . '.'); }
    $value = trim($_POST[$name]);
    if (($required && $value === '') || mb_strlen($value) > $max) { throw new InvalidArgumentException('Please enter a valid ' . str_replace('_', ' ', $name) . ' (up to ' . $max . ' characters).'); }
    return $value;
}
function password_input(string $name): string
{
    $value = $_POST[$name] ?? null;
    if (!is_string($value) || strlen($value) < 8 || strlen($value) > 72) {
        throw new InvalidArgumentException('Passwords must have 8–72 bytes.');
    }
    return $value;
}
function date_input(string $name, ?array $source = null): string
{
    $value = ($source ?? $_POST)[$name] ?? '';
    $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    if (!$date || $date->format('Y-m-d') !== $value) { throw new InvalidArgumentException('Please choose a valid ' . str_replace('_', ' ', $name) . '.'); }
    return $value;
}
function positive_id($value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) { throw new InvalidArgumentException('Please select a valid record.'); }
    return $id;
}
function options(array $records, string $label, $selected = null, string $key = 'id'): string
{
    $html = '';
    foreach ($records as $record) { $html .= '<option value="' . h($record[$key]) . '"' . ((string) $record[$key] === (string) $selected ? ' selected' : '') . '>' . h($record[$label]) . '</option>'; }
    return $html;
}
function notify_staff(string $type, string $title, string $message, ?int $submission = null, ?int $leave = null): void
{
    foreach (rows("SELECT id FROM users WHERE role IN ('manager','admin') AND account_status='active' AND deleted_at IS NULL") as $recipient) {
        query('INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message,submission_id,leave_request_id) VALUES (?,?,?,?,?,?,?)', [$recipient['id'], current_user()['id'], $type, $title, $message, $submission, $leave]);
    }
}
