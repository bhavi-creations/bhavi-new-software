<?php
// Content schedule file: view or download. Managing Director sees every file; an employee only files of items assigned to them;
// a client only files of their own items once they have been sent.
// Videos stream with HTTP Range so they can start playing at once and be seeked.
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/content-schedule.php';
$user = require_roles(['admin', 'employee', 'client']);
$fileId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$fileId) fail(404, 'File not found.');
$file = match ($user['role']) {
    'admin' => one('SELECT f.* FROM content_schedule_files f JOIN content_schedule s ON s.id=f.schedule_id WHERE f.id=? AND s.deleted_at IS NULL', [$fileId]),
    'client' => one("SELECT f.* FROM content_schedule_files f JOIN content_schedule s ON s.id=f.schedule_id JOIN clients c ON c.id=s.client_id WHERE f.id=? AND c.user_id=? AND c.deleted_at IS NULL AND s.status='done' AND s.purpose='send' AND s.deleted_at IS NULL", [$fileId, $user['id']]),
    default => one('SELECT f.* FROM content_schedule_files f JOIN content_schedule s ON s.id=f.schedule_id WHERE f.id=? AND s.employee_id=? AND s.deleted_at IS NULL', [$fileId, $user['id']]),
};
if (!$file) fail(404, 'File not found.');
session_write_close(); // a playing video must not block the user's other pages

// Images live in uploads/photos, videos / other files in includes/uploads/content-schedule; serve only from those folders.
$path = realpath(schedule_file_abs_path((string) $file['file_path']));
$inRoot = false;
foreach (schedule_file_roots() as $base) if ($path && str_starts_with(strtolower($path), strtolower($base.DIRECTORY_SEPARATOR))) $inRoot = true;
if (!$path || !$inRoot || !is_file($path)) fail(404, 'File is missing from storage.');

$mime = (string) $file['mime_type'] ?: 'application/octet-stream';
$lower = strtolower($mime);
$inline = ($_GET['mode'] ?? 'view') !== 'download' && (str_starts_with($lower, 'image/') || str_starts_with($lower, 'video/') || str_starts_with($lower, 'audio/') || $lower === 'application/pdf') && $lower !== 'image/svg+xml';
$name = (string) $file['original_name'] ?: 'file';
$fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';
$size = (int) filesize($path);
$start = 0; $end = max(0, $size - 1);

while (ob_get_level() > 0) ob_end_clean();
@set_time_limit(0);
header_remove('Cache-Control');
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
header('Accept-Ranges: bytes');
header('Content-Type: '.$mime);
header('Content-Disposition: '.($inline ? 'inline' : 'attachment').'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim((string) $_SERVER['HTTP_RANGE']), $m) && $size > 0) {
    if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int) $m[2]); }
    else { $start = (int) $m[1]; if ($m[2] !== '') $end = min($end, (int) $m[2]); }
    if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */'.$size); exit; }
    http_response_code(206);
    header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
}
header('Content-Length: '.($end - $start + 1));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
$fp = fopen($path, 'rb');
if (!$fp) exit;
fseek($fp, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fp) && !connection_aborted()) {
    $chunk = fread($fp, (int) min(1048576, $left));
    if ($chunk === false) break;
    echo $chunk; flush();
    $left -= strlen($chunk);
}
fclose($fp);
