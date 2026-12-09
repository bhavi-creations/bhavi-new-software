<?php
// Content schedule: edited reels / posters are sent to the client day by day at a set date & time; the employee gets a reminder.

const SCHEDULE_TYPES = ['reel' => 'Reel', 'poster' => 'Poster', 'carousel' => 'Carousel', 'story' => 'Story', 'video' => 'Video', 'blog' => 'Blog', 'other' => 'Other'];
const SCHEDULE_PLATFORMS = ['Instagram', 'Facebook', 'YouTube', 'LinkedIn', 'X (Twitter)', 'Google Business', 'Pinterest', 'Threads'];
const SCHEDULE_STATUSES = ['scheduled' => 'Scheduled', 'done' => 'Sent', 'cancelled' => 'Cancelled'];
const SCHEDULE_PURPOSES = ['send' => 'Send to client', 'publish' => 'Post after approval'];
/** Reminder goes this many minutes before the scheduled time. */
const SCHEDULE_REMIND_BEFORE_MIN = 10;

/**
 * Sends reminders for schedules that are due (no cron needed: runs on page loads, at most once a minute per session).
 * Each item is claimed with an UPDATE first, so two page loads never send the same reminder twice.
 */
function content_schedule_send_reminders(): void
{
    if (isset($_SESSION['schedule_check']) && $_SESSION['schedule_check'] > time() - 60) return;
    $_SESSION['schedule_check'] = time();
    try {
        $limit = date('Y-m-d H:i:s', time() + SCHEDULE_REMIND_BEFORE_MIN * 60);
        $due = rows("SELECT s.id,s.employee_id,s.purpose,s.content_type,s.title,s.platforms,s.scheduled_at,c.client_name
            FROM content_schedule s JOIN clients c ON c.id=s.client_id
            WHERE c.deleted_at IS NULL AND s.status='scheduled' AND s.reminded_at IS NULL AND s.deleted_at IS NULL AND s.scheduled_at<=?
            ORDER BY s.scheduled_at LIMIT 50", [$limit]);
        if (!$due) return;
        $admins = null;
        foreach ($due as $item) {
            db()->beginTransaction();
            $claimed = query("UPDATE content_schedule SET reminded_at=NOW()
                WHERE id=? AND status='scheduled' AND deleted_at IS NULL AND reminded_at IS NULL AND scheduled_at=? AND employee_id <=> ?",
                [$item['id'], $item['scheduled_at'], $item['employee_id']])->rowCount();
            if (!$claimed) { db()->rollBack(); continue; }
            $prefix = $item['purpose'] === 'publish' ? 'Scheduled post due' : 'Send to client now';
            $title = mb_substr($prefix.' · '.(SCHEDULE_TYPES[$item['content_type']] ?? 'Post').' · '.$item['client_name'], 0, 200);
            $message = $item['title'].' — '.date('d M Y, h:i A', strtotime($item['scheduled_at'])).($item['platforms'] !== '' ? ' — Post on: '.$item['platforms'] : '');
            // Assigned employee gets it; with nobody assigned, the Managing Director(s) get it.
            $recipients = $item['employee_id'] ? [(int) $item['employee_id']] : ($admins ??= array_map('intval', array_column(rows("SELECT id FROM users WHERE role='admin' AND account_status='active' AND deleted_at IS NULL"), 'id')));
            foreach ($recipients as $to) {
                query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message) VALUES (?,NULL,'general',?,?)", [$to, $title, $message]);
            }
            db()->commit();
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        error_log('Content schedule reminders: '.$e->getMessage()); // never break the page for reminders
    }
}

/** Scheduled items that are due or overdue for an employee (sidebar badge). */
function content_schedule_due_count(int $employeeId): int
{
    try {
        return count_value("SELECT COUNT(*) FROM content_schedule WHERE employee_id=? AND status='scheduled' AND deleted_at IS NULL AND scheduled_at<=?", [$employeeId, date('Y-m-d H:i:s', time() + SCHEDULE_REMIND_BEFORE_MIN * 60)]);
    } catch (Throwable $e) {
        return 0;
    }
}

/** Links typed one per line (or separated by spaces / commas) → clean list of http(s) URLs. */
function schedule_links_input(string $text, string $label): array
{
    $links = [];
    foreach (preg_split('/[\s,]+/', trim($text)) ?: [] as $url) {
        if ($url === '') continue;
        if (!preg_match('#^https?://#i', $url)) $url = 'https://'.$url;
        if (mb_strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) throw new InvalidArgumentException('Enter valid links for '.$label.' (one per line).');
        $links[] = $url;
    }
    if (count($links) > 20) throw new InvalidArgumentException('Add up to 20 links for '.$label.'.');
    return array_values(array_unique($links));
}
function schedule_links(?string $stored): array
{
    return array_values(array_filter(preg_split('/\s+/', trim((string) $stored)) ?: []));
}

const SCHEDULE_FILE_TYPES = ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'pdf', 'zip', 'rar', 'psd', 'ai', 'mp3', 'wav', 'doc', 'docx', 'ppt', 'pptx', 'txt'];

/**
 * Uploaded files for one item, from <input type="file" name="item_files[INDEX][]" multiple>.
 * Returns [['tmp'=>..,'name'=>..,'size'=>..,'mime'=>..,'ext'=>..], ...] after checking each one.
 */
function schedule_uploaded_files(int $index, string $label): array
{
    $f = $_FILES['item_files'] ?? null;
    if (!$f || !isset($f['name'][$index])) return [];
    $files = [];
    foreach ((array) $f['name'][$index] as $k => $name) {
        $error = (int) ($f['error'][$index][$k] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) continue;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException('"'.$name.'" ('.$label.') is too big. Maximum per file is '.ini_get('upload_max_filesize').'. For big videos add a Google Drive link instead.');
        if ($error !== UPLOAD_ERR_OK) throw new InvalidArgumentException('"'.$name.'" ('.$label.') could not be uploaded. Please try again.');
        $tmp = (string) $f['tmp_name'][$index][$k];
        $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
        if (!in_array($ext, SCHEDULE_FILE_TYPES, true)) throw new InvalidArgumentException('"'.$name.'" ('.$label.'): this file type is not allowed. Use video, image, PDF or ZIP files.');
        if (!is_uploaded_file($tmp)) throw new InvalidArgumentException('Invalid upload for '.$label.'.');
        $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream');
        $files[] = ['tmp' => $tmp, 'name' => mb_substr(basename((string) $name), 0, 255), 'size' => (int) $f['size'][$index][$k], 'mime' => $mime, 'ext' => $ext];
    }
    if (count($files) > 10) throw new InvalidArgumentException('Add up to 10 files for '.$label.'.');
    return $files;
}

/** Image extensions saved in the shared uploads/photos folder (like client logos and request photos). */
const SCHEDULE_PHOTO_TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'];

/** Video extensions saved in uploads/video. */
const SCHEDULE_VIDEO_TYPES = ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi'];
/** Largest single file accepted by the chunked upload (big reels / raw videos). */
const SCHEDULE_MAX_FILE_BYTES = 5 * 1024 * 1024 * 1024;

/**
 * Absolute path of a stored schedule file.
 * Images: "uploads/photos/cs-....jpg", videos: "uploads/video/cs-....mp4" (project root).
 * Other files (and older uploads): "uploads/content-schedule/YYYY/MM/..." (inside includes/).
 */
function schedule_file_abs_path(string $stored): string
{
    $rel = ltrim(str_replace('\\', '/', $stored), '/');
    return str_starts_with($rel, 'uploads/photos/') || str_starts_with($rel, 'uploads/video/') ? dirname(__DIR__).'/'.$rel : __DIR__.'/'.$rel;
}

/** Folders a schedule file may be served from (for the realpath check). */
function schedule_file_roots(): array
{
    return array_values(array_filter([realpath(dirname(__DIR__).'/uploads/photos'), realpath(dirname(__DIR__).'/uploads/video'), realpath(__DIR__.'/uploads/content-schedule')]));
}

/** Where a file of this type is stored: [relative folder, label for error messages, file-name prefix]. */
function schedule_file_folder(string $ext, string $mime): array
{
    $mime = strtolower($mime);
    if (in_array($ext, SCHEDULE_PHOTO_TYPES, true) && str_starts_with($mime, 'image/')) return ['uploads/photos', 'uploads/photos', 'cs-'];
    if (in_array($ext, SCHEDULE_VIDEO_TYPES, true) && (str_starts_with($mime, 'video/') || $mime === 'application/octet-stream')) return ['uploads/video', 'uploads/video', 'cs-'];
    return ['uploads/content-schedule/'.date('Y/m'), 'includes/uploads', ''];
}

/** Creates a folder (with a deny-all .htaccess for uploads/video: files are served only through content-schedule-file.php). */
function schedule_ensure_folder(string $abs, string $label): void
{
    if (!is_dir($abs) && !@mkdir($abs, 0755, true) && !is_dir($abs)) throw new InvalidArgumentException('Hosting upload error: the '.$label.' folder could not be created. Check its permissions.');
    $videoRoot = dirname(__DIR__).'/uploads/video';
    if (str_starts_with(str_replace('\\', '/', $abs), str_replace('\\', '/', $videoRoot)) && !is_file($videoRoot.'/.htaccess')) @file_put_contents($videoRoot.'/.htaccess', "Require all denied\n");
}

/** Chunk size the browser should send: under this server's upload and POST limits (8 MB at most). */
function schedule_chunk_bytes(): int
{
    $toBytes = static function (string $v): int {
        $v = trim($v); $n = (float) $v;
        return (int) ($n * match (strtolower(substr($v, -1))) { 'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1 });
    };
    $limits = array_filter([$toBytes((string) ini_get('upload_max_filesize')), $toBytes((string) ini_get('post_max_size'))], static fn($b) => $b > 0);
    $limit = $limits ? min($limits) : 2 * 1024 * 1024;
    return max(256 * 1024, min(8 * 1024 * 1024, $limit - 256 * 1024));
}

/**
 * One piece of a big file sent by the browser (POST action=upload_chunk: upload_id, offset, size, name, chunk).
 * Pieces are appended to uploads/video/.parts/<id>.part; after the last one the file is checked and moved to its folder.
 * Returns ['done'=>false] for a middle piece, or ['done'=>true,'token'=>..,'name'=>..] when the file is complete.
 * The finished file waits in the session until the schedule is saved (see schedule_pending_files()).
 */
function schedule_receive_chunk(): array
{
    $uploadId = (string) ($_POST['upload_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) throw new InvalidArgumentException('Invalid upload.');
    $offset = filter_var($_POST['offset'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $size = filter_var($_POST['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $name = mb_substr(basename(str_replace('\\', '/', (string) ($_POST['name'] ?? ''))), 0, 255);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($offset === false || $size === false || $name === '') throw new InvalidArgumentException('Invalid upload.');
    if (!in_array($ext, SCHEDULE_FILE_TYPES, true)) throw new InvalidArgumentException('"'.$name.'": this file type is not allowed. Use video, image, PDF or ZIP files.');
    if ($size > SCHEDULE_MAX_FILE_BYTES) throw new InvalidArgumentException('"'.$name.'" is too big. Maximum is '.(SCHEDULE_MAX_FILE_BYTES / 1024 ** 3).' GB per file.');
    $chunk = $_FILES['chunk'] ?? null;
    if (!$chunk || (int) $chunk['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $chunk['tmp_name'])) throw new InvalidArgumentException('Part of "'.$name.'" did not arrive. Please try again.');
    $len = (int) $chunk['size'];
    if ($len < 1 || $offset + $len > $size) throw new InvalidArgumentException('Invalid upload.');

    $partsDir = dirname(__DIR__).'/uploads/video/.parts';
    schedule_ensure_folder($partsDir, 'uploads/video');
    if ($offset === 0) foreach (glob($partsDir.'/*.part') ?: [] as $old) if (filemtime($old) < time() - 86400) @unlink($old); // forgotten half uploads
    $part = $partsDir.'/'.$uploadId.'.part';
    clearstatcache(true, $part);
    $have = is_file($part) ? (int) filesize($part) : 0;
    if ($offset === 0 && $have > 0 && $have !== $len) { @unlink($part); $have = 0; } // started again from the beginning
    if ($have === $offset) {
        $in = fopen((string) $chunk['tmp_name'], 'rb'); $out = fopen($part, 'ab');
        if (!$in || !$out || stream_copy_to_stream($in, $out) !== $len) throw new InvalidArgumentException('Hosting upload error: "'.$name.'" could not be saved. Check disk space and uploads/video permissions.');
        fclose($in); fclose($out);
        $have += $len;
    } elseif ($have !== $offset + $len) {
        throw new InvalidArgumentException('Upload of "'.$name.'" got out of order. Please choose the file again.');
    } // else: this piece was already received (browser retried), nothing to add
    if ($have < $size) return ['done' => false];

    $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->file($part) ?: 'application/octet-stream');
    [$relDir, $label, $prefix] = schedule_file_folder($ext, $mime);
    $rel = $relDir.'/'.$prefix.bin2hex(random_bytes(16)).'.'.$ext;
    $abs = schedule_file_abs_path($rel);
    schedule_ensure_folder(dirname($abs), $label);
    if (!@rename($part, $abs)) { @unlink($part); throw new InvalidArgumentException('Hosting upload error: "'.$name.'" could not be saved. Check disk space and '.$label.' permissions.'); }
    $token = bin2hex(random_bytes(16));
    $_SESSION['schedule_uploads'][$token] = ['path' => $rel, 'name' => $name, 'size' => $size, 'mime' => $mime, 'at' => time()];
    // Keep the list short: drop (and delete) uploads never saved within a day.
    foreach ($_SESSION['schedule_uploads'] as $t => $u) if ($u['at'] < time() - 86400) { @unlink(schedule_file_abs_path($u['path'])); unset($_SESSION['schedule_uploads'][$t]); }
    return ['done' => true, 'token' => $token, 'name' => $name];
}

/** Finished chunked uploads chosen for one item (hidden inputs items[i][uploaded][]), checked against this session. */
function schedule_pending_files(array $tokens): array
{
    $out = [];
    foreach (array_unique(array_map('strval', $tokens)) as $t) {
        $u = $_SESSION['schedule_uploads'][$t] ?? null;
        if ($u && is_file(schedule_file_abs_path($u['path']))) $out[] = ['token' => $t, 'ready' => $u['path'], 'name' => $u['name'], 'size' => (int) $u['size'], 'mime' => $u['mime']];
    }
    return $out;
}

/**
 * Saves an item's files and records them: images in uploads/photos, videos in uploads/video, other files in includes/uploads/content-schedule/YYYY/MM.
 * $files holds normal uploads (from schedule_uploaded_files()) and finished chunked uploads (['ready'=>path,...] from schedule_pending_files()).
 * Returns the paths copied here (for cleanup on failure); if one file fails, those already copied are removed.
 * Chunked uploads are never deleted here: their session entry stays until the save commits, so the form can be sent again.
 */
function schedule_save_files(int $scheduleId, array $files, int $userId): array
{
    $saved = [];
    if (!$files) return $saved;
    try {
        foreach ($files as $file) {
            if (isset($file['ready'])) {
                query('INSERT INTO content_schedule_files (schedule_id,original_name,file_path,mime_type,file_size,uploaded_by) VALUES (?,?,?,?,?,?)', [$scheduleId, $file['name'], $file['ready'], $file['mime'], $file['size'], $userId]);
                continue;
            }
            [$relDir, $folderLabel, $prefix] = schedule_file_folder($file['ext'], $file['mime']);
            $rel = $relDir.'/'.$prefix.bin2hex(random_bytes(16)).'.'.$file['ext'];
            $abs = schedule_file_abs_path($rel);
            schedule_ensure_folder(dirname($abs), $folderLabel);
            if (!@move_uploaded_file($file['tmp'], $abs)) throw new InvalidArgumentException('Hosting upload error: "'.$file['name'].'" could not be saved. Check disk space and '.$folderLabel.' permissions.');
            $saved[] = $abs;
            query('INSERT INTO content_schedule_files (schedule_id,original_name,file_path,mime_type,file_size,uploaded_by) VALUES (?,?,?,?,?,?)', [$scheduleId, $file['name'], $rel, $file['mime'], $file['size'], $userId]);
        }
    } catch (Throwable $e) {
        foreach ($saved as $p) @unlink($p); // the caller rolls back, so nothing points to these files
        throw $e;
    }
    return $saved;
}

/** Files of several schedule items, grouped by schedule id. */
function schedule_files_for(array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $out = [];
    foreach (rows('SELECT id,schedule_id,original_name,mime_type,file_size FROM content_schedule_files WHERE schedule_id IN ('.implode(',', array_fill(0, count($ids), '?')).') ORDER BY id', $ids) as $f) $out[(int) $f['schedule_id']][] = $f;
    return $out;
}

function schedule_file_size(int $bytes): string
{
    return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
}

/** Small list of an item's files (download) and links (open), shown in tables and on the employee dashboard. */
function schedule_media_list(array $files, array $links): void
{
    if (!$files && !$links) return;
    echo '<span class="sc-media">';
    foreach ($files as $f) {
        echo '<a class="sc-file" href="content-schedule-file.php?id='.(int) $f['id'].'" target="_blank" rel="noopener" title="'.h($f['original_name'].' · '.schedule_file_size((int) $f['file_size'])).'">📎 '.h(mb_strimwidth($f['original_name'], 0, 28, '…')).'</a>';
        echo '<a class="sc-dl" href="content-schedule-file.php?id='.(int) $f['id'].'&amp;mode=download" title="Download" aria-label="Download '.h($f['original_name']).'">⬇</a>';
    }
    foreach ($links as $i => $url) {
        echo '<a class="sc-link" href="'.h($url).'" target="_blank" rel="noopener noreferrer" title="'.h($url).'">🔗 Link'.(count($links) > 1 ? ' '.($i + 1) : '').'</a>';
    }
    echo '</span>';
}
