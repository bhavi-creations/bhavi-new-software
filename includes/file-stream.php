<?php
/** The caller authorizes the user and resolves the path inside the module's private folder. */
function stream_stored_file(string $path, string $mime, string $name, bool $download, string $cacheControl = 'private, max-age=3600', ?int $expectedSize = null): void
{
    $handle = is_file($path) ? @fopen($path, 'rb') : false;
    if (!$handle) fail(404, 'File is missing from storage.');
    if (!$download && ($mime === '' || $mime === 'application/octet-stream')) {
        $mime = upload_detected_mime($path);
    }
    stream_stored_handle($handle, $mime, $name, $download, $cacheControl, $expectedSize);
}

/** The same download headers and range handling apply to disk files and verified backup streams. */
function stream_stored_handle($handle, string $mime, string $name, bool $download, string $cacheControl, ?int $expectedSize = null): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $size = fstat($handle)['size'] ?? null;
    if ($size === null || ($expectedSize !== null && $size !== $expectedSize)) {
        fclose($handle);
        fail(409, 'The stored file is incomplete. Please restore the original file.');
    }
    $mime = strtolower(trim($mime));
    if (!preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~D', $mime) || $mime === 'image/svg+xml') $mime = 'application/octet-stream';
    if (!$download && $mime === 'video/x-matroska') $mime = 'video/webm';
    $inline = !$download && (str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/') || $mime === 'application/pdf');
    $name = trim(basename(str_replace('\\', '/', $name))) ?: 'attachment';
    $fallback = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name);
    while (ob_get_level() > 0) ob_end_clean();
    @set_time_limit(0);
    @ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    header('Cache-Control: ' . $cacheControl);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    $start = 0;
    $end = $size - 1;
    if (!isset($_SERVER['HTTP_IF_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/D', trim($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $start = max(0, $size - (int) $m[2]);
        else {
            $start = (int) $m[1];
            if ($m[2] !== '') $end = min($end, (int) $m[2]);
        }
        if ($start > $end) {
            fclose($handle);
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    if (fseek($handle, $start) !== 0) {
        fclose($handle);
        fail(500, 'Could not read the requested part of the file.');
    }
    $remaining = $end - $start + 1;
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . $remaining);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        while ($remaining > 0 && !feof($handle) && !connection_aborted()) {
            $chunk = fread($handle, min(512 * 1024, $remaining));
            if ($chunk === false || $chunk === '') break;
            $remaining -= strlen($chunk);
            echo $chunk;
            flush();
        }
    }
    fclose($handle);
    exit;
}
