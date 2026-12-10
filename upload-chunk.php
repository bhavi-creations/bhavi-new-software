<?php
// One piece of a big file (video…) from any logged-in user. See includes/chunk-upload.php.
require_once __DIR__ . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
$respond = static function (int $status, array $body): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $respond(405, ['error' => 'Use POST.']);
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
$postLimit = chunk_upload_ini_bytes((string) ini_get('post_max_size'));
if (empty($_POST) && $contentLength > 0 && $postLimit > 0 && $contentLength > $postLimit) $respond(413, ['error' => 'The server rejected an upload piece (post_max_size is too small). Refresh the page and try again.']);
$user = current_user();
if (!$user) $respond(401, ['error' => 'You are signed out. Sign in again and retry.']);
if (!is_string($_POST['csrf'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf'])) $respond(419, ['error' => 'Your session expired. Refresh the page and try again.']);
@set_time_limit(300);
try {
    $respond(200, chunk_upload_receive((int) $user['id']));
} catch (Throwable $e) {
    $respond(400, ['error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'The upload piece could not be saved. Please try again.']);
}
