<?php
declare(strict_types=1);

/*
 * Big files (long videos…) in small pieces, for every logged-in user.
 *
 * The browser (assets/js/portal.js → bhaviChunkUpload) sends each chosen file to upload-chunk.php in
 * pieces of a few MB, so no single request hits post_max_size / upload_max_filesize / proxy limits and
 * a dropped connection only repeats one piece. Each finished file gets a token kept in this session.
 * The form is then submitted with "__chunked_files[]=TOKEN|field-name" instead of the file itself;
 * chunked_files_apply() (run from bootstrap.php) puts those files back into $_FILES exactly as PHP
 * would have, so page code keeps working — it only has to use upload_is_valid() / upload_move()
 * instead of is_uploaded_file() / move_uploaded_file().
 */

const CHUNK_UPLOAD_MAX_FILE = 5 * 1024 * 1024 * 1024; // 5 GB per file
const CHUNK_UPLOAD_MAX_PIECE = 4 * 1024 * 1024;       // stays under common hosting / proxy body limits

function chunk_upload_ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '') return 0;
    $number = (float) $value;
    return (int) ($number * match (strtolower(substr($value, -1))) { 'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1 });
}

/** Size of one piece the browser should send: under this server's upload limits and at most 4 MB. */
function chunk_upload_piece_bytes(): int
{
    $limits = array_filter([chunk_upload_ini_bytes((string) ini_get('upload_max_filesize')), chunk_upload_ini_bytes((string) ini_get('post_max_size'))], static fn($b) => $b > 0);
    $limit = $limits ? min($limits) : 2 * 1024 * 1024;
    if ($limit < 16 * 1024) return max(512, (int) floor($limit / 2));
    return max(8 * 1024, min(CHUNK_UPLOAD_MAX_PIECE, $limit - 64 * 1024));
}

/** Fileinfo can be unavailable on shared hosting. Never substitute the browser's MIME type. */
function upload_detected_mime(string $path): string
{
    $info = function_exists('finfo_open') && function_exists('finfo_file') ? @finfo_open(FILEINFO_MIME_TYPE) : false;
    return ($info ? @finfo_file($info, $path) : false) ?: 'application/octet-stream';
}

function chunk_upload_dir(string $name): string
{
    $dir = dirname(__DIR__) . '/storage/' . $name;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new InvalidArgumentException('The upload folder storage/' . $name . ' could not be created. Check storage folder permissions.');
    if (!is_writable($dir)) throw new InvalidArgumentException('The upload folder storage/' . $name . ' is not writable. Check storage folder permissions.');
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    return $dir;
}

/** Remove pieces and finished files nobody used within a day. */
function chunk_upload_cleanup(): void
{
    foreach (['upload-parts/*.part', 'upload-ready/*.bin'] as $pattern) {
        foreach (glob(dirname(__DIR__) . '/storage/' . $pattern) ?: [] as $old) if (@filemtime($old) < time() - 86400) @unlink($old);
    }
    foreach ($_SESSION['chunked_uploads'] ?? [] as $token => $item) {
        if ((int) ($item['at'] ?? 0) < time() - 86400) unset($_SESSION['chunked_uploads'][$token]);
    }
}

/** Store one piece (POST upload_id, offset, size, name, chunk). Returns ['done'=>false] or ['done'=>true,'token'=>…]. */
function chunk_upload_receive(int $userId): array
{
    $uploadId = (string) ($_POST['upload_id'] ?? '');
    $offset = filter_var($_POST['offset'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $size = filter_var($_POST['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $name = basename(str_replace('\\', '/', (string) ($_POST['name'] ?? '')));
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: '';
    if (!preg_match('/^[a-f0-9]{32}$/', $uploadId) || $offset === false || $size === false || $name === '') throw new InvalidArgumentException('Invalid file upload. Choose the file again.');
    if (strlen($name) > 255) $name = substr($name, 0, 255);
    if ($size > CHUNK_UPLOAD_MAX_FILE) throw new InvalidArgumentException('"' . $name . '" is larger than 5 GB.');

    // A retry of the last piece after the file was already finished: answer with the same token.
    $finished = $_SESSION['chunked_upload_ids'][$uploadId] ?? null;
    if ($finished && isset($_SESSION['chunked_uploads'][$finished]) && is_file($_SESSION['chunked_uploads'][$finished]['path'])) return ['done' => true, 'token' => $finished];

    $chunk = $_FILES['chunk'] ?? null;
    if (!$chunk || (int) ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($chunk['tmp_name'] ?? ''))) {
        $code = (int) ($chunk['error'] ?? UPLOAD_ERR_NO_FILE);
        if (in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new InvalidArgumentException('The upload piece exceeded the server limit. Refresh the page and try again.');
        throw new InvalidArgumentException('A piece of "' . $name . '" did not arrive. Try again.');
    }
    $pieceSize = (int) ($chunk['size'] ?? 0);
    if ($pieceSize < 1 || $pieceSize > chunk_upload_piece_bytes() || $offset + $pieceSize > $size) throw new InvalidArgumentException('Invalid upload piece for "' . $name . '". Choose the file again.');

    $partsDir = chunk_upload_dir('upload-parts');
    if ($offset === 0) chunk_upload_cleanup();
    $part = $partsDir . '/' . $userId . '_' . $uploadId . '.part';
    clearstatcache(true, $part);
    $have = is_file($part) ? (int) filesize($part) : 0;
    if ($offset === 0 && $have > 0 && $have !== $pieceSize) { @unlink($part); $have = 0; }
    if ($have > $offset && $have < $offset + $pieceSize) { // half-written piece from a broken connection
        $h = @fopen($part, 'c+b');
        if (!$h) throw new InvalidArgumentException('Upload of "' . $name . '" could not be resumed. Check storage folder permissions.');
        flock($h, LOCK_EX); ftruncate($h, $offset); fflush($h); flock($h, LOCK_UN); fclose($h);
        $have = $offset;
    }
    if ($have === $offset) {
        $in = @fopen((string) $chunk['tmp_name'], 'rb'); $out = @fopen($part, 'c+b');
        if (!$in || !$out) { if ($in) fclose($in); if ($out) fclose($out); throw new InvalidArgumentException('A piece of "' . $name . '" could not be saved. Check disk space and storage folder permissions.'); }
        flock($out, LOCK_EX); fseek($out, $offset);
        $copied = stream_copy_to_stream($in, $out);
        fflush($out);
        if ($copied !== $pieceSize) { ftruncate($out, $offset); flock($out, LOCK_UN); fclose($in); fclose($out); throw new InvalidArgumentException('A piece of "' . $name . '" was incomplete. Check disk space and try again.'); }
        flock($out, LOCK_UN); fclose($in); fclose($out);
        $have += $pieceSize;
    } elseif ($have !== $offset + $pieceSize) {
        throw new InvalidArgumentException('Upload of "' . $name . '" got out of order. Choose the file again.');
    } // else: this piece was already written by an earlier try — do not add it twice.
    if ($have < $size) return ['done' => false];
    if ($have !== $size) { @unlink($part); throw new InvalidArgumentException('The uploaded size of "' . $name . '" did not match. Choose the file again.'); }

    $token = bin2hex(random_bytes(16));
    $ready = chunk_upload_dir('upload-ready') . '/' . $token . '.bin';
    if (!@rename($part, $ready)) throw new InvalidArgumentException('"' . $name . '" could not be saved. Check disk space and storage folder permissions.');
    $_SESSION['chunked_uploads'][$token] = ['path' => $ready, 'name' => $name, 'size' => $size, 'user' => $userId, 'at' => time()];
    $_SESSION['chunked_upload_ids'][$uploadId] = $token;
    if (count($_SESSION['chunked_upload_ids']) > 200) $_SESSION['chunked_upload_ids'] = array_slice($_SESSION['chunked_upload_ids'], -100, null, true);
    return ['done' => true, 'token' => $token];
}

/** Paths of finished pieced files handed to this request (so upload_move() trusts them). */
function chunked_upload_paths(?string $add = null): array
{
    static $paths = [];
    if ($add !== null) $paths[$add] = true;
    return $paths;
}

function chunked_files_place(string $field, array $entry): void
{
    if (!preg_match('/^([^\[\]]+)((?:\[[^\[\]]*\])*)$/', $field, $m)) return;
    $base = $m[1];
    preg_match_all('/\[([^\[\]]*)\]/', $m[2], $k);
    $keys = $k[1];
    if (!$keys) { $_FILES[$base] = $entry; return; }
    // Work out the real index for every "[]" from the files already there.
    $node = $_FILES[$base]['name'] ?? [];
    $path = [];
    foreach ($keys as $key) {
        if ($key === '') {
            $ints = is_array($node) ? array_filter(array_keys($node), 'is_int') : [];
            $key = $ints ? max($ints) + 1 : 0;
        } elseif (ctype_digit($key)) {
            $key = (int) $key;
        }
        $path[] = $key;
        $node = is_array($node) ? ($node[$key] ?? []) : [];
    }
    foreach (['name', 'full_path', 'type', 'tmp_name', 'error', 'size'] as $prop) {
        if (!isset($_FILES[$base][$prop]) || !is_array($_FILES[$base][$prop])) $_FILES[$base][$prop] = [];
        $ref = &$_FILES[$base][$prop];
        foreach ($path as $key) {
            if (!isset($ref[$key]) || !is_array($ref[$key])) $ref[$key] = [];
            $ref = &$ref[$key];
        }
        $ref = $entry[$prop];
        unset($ref);
    }
}

/** Put files sent in pieces back into $_FILES for this POST. */
function chunked_files_apply(): void
{
    $items = $_POST['__chunked_files'] ?? null;
    unset($_POST['__chunked_files']);
    if (!is_array($items) || !$items) return;
    foreach (array_slice($items, 0, 100) as $item) {
        if (!is_string($item) || !preg_match('/^([a-f0-9]{32})\|(.{1,200})$/s', $item, $m)) continue;
        $stored = $_SESSION['chunked_uploads'][$m[1]] ?? null;
        unset($_SESSION['chunked_uploads'][$m[1]]); // one use only
        if (!$stored || !is_file($stored['path'])) continue;
        $path = $stored['path'];
        chunked_upload_paths($path);
        $mime = upload_detected_mime($path);
        chunked_files_place($m[2], ['name' => $stored['name'], 'full_path' => $stored['name'], 'type' => $mime, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($path)]);
    }
    // Like PHP's own temporary uploads: whatever the page did not move away is deleted after the request.
    register_shutdown_function(static function (): void {
        foreach (array_keys(chunked_upload_paths()) as $path) if (is_file($path)) @unlink($path);
    });
}

function upload_is_valid(string $tmp): bool
{
    return $tmp !== '' && (is_uploaded_file($tmp) || isset(chunked_upload_paths()[$tmp]));
}

function upload_move(string $tmp, string $destination): bool
{
    if ($tmp === '') return false;
    if (is_uploaded_file($tmp)) return move_uploaded_file($tmp, $destination);
    if (!isset(chunked_upload_paths()[$tmp]) || !is_file($tmp)) return false;
    if (@rename($tmp, $destination)) return true;
    if (@copy($tmp, $destination)) { @unlink($tmp); return true; }
    return false;
}
