<?php
// The reel / poster of a paid ad: staff can open any; a client only their own. Videos stream with HTTP Range.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/paid-ads.php';
require_once __DIR__ . '/includes/file-stream.php';
$user = require_roles(['admin', 'manager', 'client']);
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) fail(405, 'Method not allowed.');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) fail(404, 'Creative not found.');
$ad = $user['role'] === 'client'
    ? one('SELECT a.* FROM client_paid_ads a JOIN clients c ON c.id=a.client_id WHERE a.id=? AND a.deleted_at IS NULL AND c.deleted_at IS NULL AND c.is_active=1 AND c.user_id=?', [$id, $user['id']])
    : one('SELECT * FROM client_paid_ads WHERE id=? AND deleted_at IS NULL', [$id]);
$path = $ad ? paid_ad_file_path($ad) : null;
if (!$path) fail(404, 'Creative not found.');
// Release the session lock: a playing video must not block the user's other pages.
session_write_close();
stream_stored_file($path, (string) $ad['creative_mime'], (string) $ad['creative_name'], ($_GET['mode'] ?? 'view') === 'download');
