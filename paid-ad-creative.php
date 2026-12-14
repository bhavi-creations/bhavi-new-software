<?php
// Clients can open creatives included in a report published for their account.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/paid-ads.php';
require_once __DIR__ . '/includes/file-stream.php';
$user = require_roles(['admin', 'manager', 'client']);
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) fail(405, 'Method not allowed.');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
// An extra reel / poster from "More details" (of an ad or a monthly plan).
$detailId = filter_var($_GET['detail'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id && !$detailId) fail(404, 'Creative not found.');
if ($user['role'] === 'client') {
    $month = $_GET['month'] ?? '';
    if (!is_string($month) || !preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $month)) fail(404, 'Creative not found.');
    $report = one("SELECT f.paid_ads_snapshot FROM client_report_feedback f JOIN clients c ON c.id=f.client_id
        WHERE c.user_id=? AND c.is_active=1 AND c.deleted_at IS NULL AND f.report_kind='paid_ads' AND f.report_month=?", [$user['id'], $month . '-01']);
    $snapshot = json_decode($report['paid_ads_snapshot'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
    $ad = null;
    foreach ($snapshot['ads'] ?? [] as $entry) {
        if (!$detailId && (int) $entry['id'] === $id) { $ad = $entry; break; }
        if (!$detailId) continue;
        foreach ($entry['details'] as $detail) {
            if ((int) $detail['id'] === $detailId) { $ad = $detail; break 2; }
        }
    }
} else {
    $ad = $detailId ? one('SELECT * FROM client_ad_details WHERE id=?', [$detailId]) : one('SELECT * FROM client_paid_ads WHERE id=? AND deleted_at IS NULL', [$id]);
}
$path = $ad ? paid_ad_file_path($ad) : null;
if (!$path) fail(404, 'Creative not found.');
// Release the session lock: a playing video must not block the user's other pages.
session_write_close();
stream_stored_file($path, (string) $ad['creative_mime'], (string) $ad['creative_name'], ($_GET['mode'] ?? 'view') === 'download');
