<?php
/**
 * Send a stored file to the browser: inline for pictures, videos, audio and PDFs (download otherwise),
 * with HTTP Range support so videos start at once and can be seeked.
 * $path must already be checked to be inside the right storage folder.
 */
function stream_stored_file(string $path, string $mime, string $name, bool $download, string $cacheControl = 'private, max-age=3600'): void
{
    if (!is_file($path) || !is_readable($path)) fail(404, 'File is missing from storage.');
    $mime = trim($mime);
    if ($mime === '' || $mime === 'application/octet-stream') $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream');
    $lower = strtolower($mime);
    // Browsers play Matroska (.mkv) as WebM but refuse the video/x-matroska type, so name it WebM for viewing.
    if (!$download && $lower === 'video/x-matroska') { $mime = 'video/webm'; $lower = $mime; }
    $inline = !$download && (str_starts_with($lower, 'image/') || str_starts_with($lower, 'video/') || str_starts_with($lower, 'audio/') || $lower === 'application/pdf');
    if ($lower === 'image/svg+xml') $inline = false;
    $name = trim($name) ?: 'attachment';
    $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'attachment';
    $size = (int) filesize($path);
    $start = 0; $end = max(0, $size - 1);
    while (ob_get_level() > 0) ob_end_clean();
    @set_time_limit(0);
    header_remove('Cache-Control');
    header('Cache-Control: ' . $cacheControl);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') { $start = max(0, $size - (int) $m[2]); }       // last N bytes
        else { $start = (int) $m[1]; if ($m[2] !== '') $end = min($end, (int) $m[2]); }
        if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Length: ' . ($end - $start + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
    $handle = fopen($path, 'rb');
    if (!$handle) fail(500, 'Unable to open the file.');
    if ($start > 0) fseek($handle, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($handle) && !connection_aborted()) {
        $chunk = fread($handle, min(512 * 1024, $remaining));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
    }
    fclose($handle);
    exit;
}
