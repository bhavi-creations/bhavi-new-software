<?php
// Where a client's request file (requirement_files row) is on disk.
// New files are saved by type, next to the other uploads: images in uploads/photos, PDFs in uploads/pdf,
// everything else (videos, Word, ZIP …) in uploads/files. These folders are blocked from direct web access;
// files are only given out through download-requirement-file.php.
// Older files were saved in storage/requirements (or bhavi-private/requirements); every file is also looked for
// by its name in these folders, and can be read from a protected backup if the upload is lost.

const REQUIREMENT_UPLOAD_FOLDERS = ['uploads/photos', 'uploads/pdf', 'uploads/files'];
const REQUIREMENT_BACKUP_MAX_BYTES = 30 * 1024 * 1024; // Larger files use a protected disk backup.
const REQUIREMENT_BACKUP_CHUNK = 512 * 1024;

/** Base folder that holds uploads/… (the portal folder by default). */
function requirement_upload_base(): string
{
    $env = getenv('BHAVI_REQUIREMENT_DIR');
    return rtrim(str_replace('\\', '/', is_string($env) && $env !== '' ? $env : dirname(__DIR__)), '/');
}

/** uploads/photos for images, uploads/pdf for PDFs, uploads/files for everything else. */
function requirement_upload_folder(string $mime, string $name): string
{
    $mime = strtolower($mime);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') return 'uploads/photos';
    if ($mime === 'application/pdf' || ($ext === 'pdf' && $mime === 'application/octet-stream')) return 'uploads/pdf';
    return 'uploads/files';
}

function requirement_video_mime(array $file, string $path): ?string
{
    $mime = strtolower(trim((string) ($file['mime_type'] ?? '')));
    if ($mime === '' || $mime === 'application/octet-stream') {
        $extension = strtolower(pathinfo((string) $file['original_file_name'], PATHINFO_EXTENSION));
        if (in_array($extension, ['mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', '3gp', 'mpeg', 'mpg', 'ogv', 'wmv'], true)) {
            $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: '');
        }
    }
    return preg_match('~^video/[a-z0-9.+-]+$~D', $mime) ? $mime : null;
}

/**
 * [relative path saved in the database, absolute path] for a new client file, e.g.
 * ['uploads/photos/client-1a2b….png', '/home/…/public_html/uploads/photos/client-1a2b….png'].
 */
function requirement_upload_target(string $mime, string $name): array
{
    $folder = requirement_upload_folder($mime, $name);
    $dir = requirement_upload_base() . '/' . $folder;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new InvalidArgumentException('Unable to create the ' . $folder . ' folder for client files.');
    if (!is_writable($dir)) throw new InvalidArgumentException('The ' . $folder . ' folder is not writable by PHP. Give it write permission.');
    // Never served directly by the web server (photos/pdf already have this file).
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!preg_match('/^[a-z0-9]{1,8}$/', $ext)) $ext = $folder === 'uploads/pdf' ? 'pdf' : 'bin';
    if (in_array($ext, ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'cgi', 'pl', 'htaccess', 'html', 'htm', 'svg'], true)) $ext = 'bin';
    $stored = 'client-' . bin2hex(random_bytes(16)) . '.' . $ext;
    return [$folder . '/' . $stored, $dir . '/' . $stored];
}

/** Folder shown in Hosting checks / the missing-file message (where new client files go). */
function requirement_storage_dir(): string
{
    return requirement_upload_base() . '/uploads';
}

/** Folders that can hold request files (only these are ever read). */
function requirement_file_roots(): array
{
    $roots = [];
    $dirs = array_map(static fn($f) => requirement_upload_base() . '/' . $f, REQUIREMENT_UPLOAD_FOLDERS);
    array_push($dirs, dirname(dirname(__DIR__)) . '/bhavi-private/requirements', requirement_upload_base() . '/storage/requirements', dirname(__DIR__) . '/storage/requirements', __DIR__ . '/storage/requirements');
    foreach ($dirs as $dir) {
        $real = @realpath($dir);
        if ($real && is_dir($real)) $roots[] = rtrim($real, '/\\') . DIRECTORY_SEPARATOR;
    }
    return array_values(array_unique($roots));
}

function requirement_backup_dirs(): array
{
    $preferred = getenv('BHAVI_REQUIREMENT_BACKUP_DIR');
    $default = requirement_upload_base() . '/storage/requirements/backups';
    return $preferred ? array_unique([rtrim(str_replace('\\', '/', $preferred), '/'), $default]) : [$default];
}

function requirement_backup_name(int $fileId, string $path): string
{
    // Keep backups for replacement uploads distinct, even if the files have the same size.
    return $fileId . '-' . hash('sha256', basename(str_replace('\\', '/', $path))) . '.backup';
}

function requirement_file_has_size(string $path, int $size): bool
{
    clearstatcache(true, $path);
    return @is_file($path) && @is_readable($path) && @filesize($path) === $size;
}

function requirement_large_backup_path(array $file): ?string
{
    $fileId = (int) ($file['id'] ?? 0);
    $size = (int) ($file['file_size_bytes'] ?? 0);
    if ($fileId <= 0 || $size <= REQUIREMENT_BACKUP_MAX_BYTES) return null;
    $name = requirement_backup_name($fileId, (string) $file['file_path']);
    foreach (requirement_backup_dirs() as $dir) {
        $root = @realpath($dir);
        if (!$root) continue;
        $path = @realpath($root . DIRECTORY_SEPARATOR . $name);
        if ($path && dirname($path) === $root && requirement_file_has_size($path, $size)) return $path;
    }
    return null;
}

/** Hard-link immutable uploads where possible, with a complete disk copy for new uploads on other filesystems. */
function requirement_large_backup(int $fileId, string $path, int $size, bool $allowCopy = true): bool
{
    $name = requirement_backup_name($fileId, $path);
    foreach (requirement_backup_dirs() as $dir) {
        if (!@is_dir($dir) && !@mkdir($dir, 0700, true) && !@is_dir($dir)) continue;
        if (!@is_file($dir . '/.htaccess') && @file_put_contents($dir . '/.htaccess', "Require all denied\n") === false) continue;
        $target = $dir . '/' . $name;
        if (requirement_file_has_size($target, $size)) return true;
        if (function_exists('link') && @link($path, $target) && requirement_file_has_size($target, $size)) return true;
        if (!$allowCopy) continue;

        $temporary = $target . '.' . bin2hex(random_bytes(8)) . '.part';
        try {
            if (@copy($path, $temporary) && requirement_file_has_size($temporary, $size) && @rename($temporary, $target)) return true;
            if (requirement_file_has_size($target, $size)) return true;
        } finally {
            if (@is_file($temporary)) @unlink($temporary);
        }
    }
    if ($allowCopy) error_log('Could not save the disk backup for client request file #' . $fileId . '. Check backup permissions and free disk space.');
    return false;
}

/** Remove only the backup belonging to this version of the upload. */
function requirement_remove_large_backup(int $fileId, string $path): void
{
    $name = requirement_backup_name($fileId, $path);
    foreach (requirement_backup_dirs() as $dir) {
        if (@is_file($dir . '/' . $name)) @unlink($dir . '/' . $name);
    }
}

/** Copies made when this request was assigned. Older copies need staff confirmation. */
function requirement_assignment_copies(array $file, bool $legacy = false, ?int $attachmentId = null): array
{
    $requirementId = (int) ($file['requirement_id'] ?? 0);
    $size = (int) ($file['file_size_bytes'] ?? 0);
    $mime = (string) ($file['mime_type'] ?? '');
    if (!$requirementId || $size <= 0) return [];
    if ($legacy && !str_starts_with($mime, 'video/') && !preg_match('/\.(mp4|m4v|mov|webm|mkv|avi|3gp|mpeg|mpg|ogv|wmv)$/iD', (string) $file['original_file_name'])) return [];

    $sql = 'SELECT f.id,f.original_name,f.file_path,u.full_name AS employee_name
            FROM work_assignments a JOIN client_requirements r ON r.id=a.requirement_id AND r.client_id=a.client_id
            JOIN work_assignment_attachments f ON f.assignment_id=a.id JOIN users u ON u.id=a.employee_id
            WHERE a.requirement_id=? AND f.file_size=? AND f.mime_type=?';
    $params = [$requirementId, $size, $mime];
    if ($legacy) {
        $sql .= " AND f.source_requirement_path IS NULL AND f.original_name LIKE 'task-1-file-%'";
    } else {
        $sql .= ' AND f.source_requirement_path=?';
        $params[] = $file['file_path'];
    }
    if ($attachmentId !== null) {
        $sql .= ' AND f.id=?';
        $params[] = $attachmentId;
    }
    $root = @realpath(__DIR__ . '/uploads/work-assignments');
    if (!$root) return [];
    $prefix = $root . DIRECTORY_SEPARATOR;
    $copies = [];
    foreach (rows($sql . ' ORDER BY a.deleted_at IS NOT NULL,f.id DESC', $params) as $copy) {
        $relative = ltrim(str_replace('\\', '/', $copy['file_path']), '/');
        $path = @realpath(__DIR__ . '/' . $relative);
        if (!$path || !str_starts_with($path, $prefix) || !requirement_file_has_size($path, $size)) continue;
        $copies[$path] ??= $copy + ['path' => $path];
    }
    return array_values($copies);
}

/** Absolute path of the file, or null when it is not on the server. */
function requirement_file_path(array $file): ?string
{
    $relative = ltrim(str_replace('\\', '/', (string) ($file['file_path'] ?? '')), '/');
    if ($relative === '') return null;
    $roots = requirement_file_roots();
    $size = (int) ($file['file_size_bytes'] ?? 0);
    $ignoreCase = DIRECTORY_SEPARATOR === '\\';
    $inRoot = static function (string|false $path) use ($roots, $size, $ignoreCase): bool {
        if (!$path) return false;
        if ($size > 0 ? !requirement_file_has_size($path, $size) : (!is_file($path) || !is_readable($path))) return false;
        foreach ($roots as $root) {
            if ($ignoreCase ? strncasecmp($path, $root, strlen($root)) === 0 : str_starts_with($path, $root)) return true;
        }
        return false;
    };
    $candidates = [requirement_upload_base() . '/' . $relative, dirname(__DIR__) . '/' . $relative, __DIR__ . '/' . $relative];
    $name = basename($relative);
    if (preg_match('/^[A-Za-z0-9._-]+$/', $name)) foreach ($roots as $root) $candidates[] = $root . $name;
    foreach ($candidates as $candidate) {
        $path = @realpath($candidate);
        if ($inRoot($path)) { requirement_file_keep_backup($file, $path); return $path; }
    }
    return requirement_large_backup_path($file) ?? requirement_file_restore($file) ?? (requirement_assignment_copies($file)[0]['path'] ?? null);
}

/** Save a backup in the database for small files and on protected disk for larger files. */
function requirement_file_backup(int $fileId, string $path): bool
{
    $size = @filesize($path);
    if ($size === false || $size <= 0) return false;
    if ($size > REQUIREMENT_BACKUP_MAX_BYTES) return requirement_large_backup($fileId, $path, $size);
    $handle = @fopen($path, 'rb');
    if (!$handle) return false;
    try {
        query('DELETE FROM requirement_file_chunks WHERE file_id=?', [$fileId]);
        $insert = db()->prepare('INSERT INTO requirement_file_chunks (file_id,seq,data) VALUES (?,?,?)');
        for ($seq = 0, $remaining = $size; $remaining > 0; $seq++) {
            $chunk = fread($handle, min(REQUIREMENT_BACKUP_CHUNK, $remaining));
            if ($chunk === false || $chunk === '') throw new RuntimeException('The file ended before its backup was complete.');
            $insert->bindValue(1, $fileId, PDO::PARAM_INT);
            $insert->bindValue(2, $seq, PDO::PARAM_INT);
            $insert->bindValue(3, $chunk, PDO::PARAM_LOB);
            $insert->execute();
            $remaining -= strlen($chunk);
        }
        return true;
    } catch (Throwable $e) {
        error_log('Request file backup failed for #' . $fileId . ': ' . $e->getMessage());
        try { query('DELETE FROM requirement_file_chunks WHERE file_id=?', [$fileId]); } catch (Throwable $ignored) {}
        return false;
    } finally {
        fclose($handle);
    }
}

/** Writes the database backup copy back to its uploads folder and returns its path, or null when there is no copy. */
function requirement_file_restore(array $file): ?string
{
    $fileId = (int) ($file['id'] ?? 0);
    if ($fileId <= 0) return null;
    $tmp = null;
    $out = null;
    try {
        $stmt = db()->prepare('SELECT c.data FROM requirement_file_chunks c JOIN requirement_files f ON f.id=c.file_id WHERE c.file_id=? AND f.file_path=? ORDER BY c.seq');
        $stmt->execute([$fileId, $file['file_path']]);
        $data = $stmt->fetchColumn();
        if ($data === false) return null;
        $relative = ltrim(str_replace('\\', '/', (string) ($file['file_path'] ?? '')), '/');
        $folder = dirname($relative);
        if (!in_array($folder, REQUIREMENT_UPLOAD_FOLDERS, true)) $folder = requirement_upload_folder((string) ($file['mime_type'] ?? ''), (string) ($file['original_file_name'] ?? ''));
        $dir = requirement_upload_base() . '/' . $folder;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
        if (!is_file($dir . '/.htaccess') && @file_put_contents($dir . '/.htaccess', "Require all denied\n") === false) return null;
        $name = basename($relative);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $name)) $name = bin2hex(random_bytes(20)) . '.dat';
        $target = $dir . '/' . $name;
        $tmp = $target . '.' . bin2hex(random_bytes(8)) . '.part';
        $out = @fopen($tmp, 'xb');
        if (!$out) return null;
        $written = 0;
        do {
            $chunk = is_resource($data) ? stream_get_contents($data) : (string) $data;
            if ($chunk === false || $chunk === '' || fwrite($out, $chunk) !== strlen($chunk)) return null;
            $written += strlen($chunk);
        } while (($data = $stmt->fetchColumn()) !== false);
        if (!fflush($out)) return null;
        fclose($out);
        $out = null;
        $expected = (int) ($file['file_size_bytes'] ?? 0);
        if ($written === 0 || ($expected > 0 && $written !== $expected)) return null;
        if (!@rename($tmp, $target) && !requirement_file_has_size($target, $written)) return null;
        error_log('Request file #' . $fileId . ' restored from the database backup.');
        return realpath($target) ?: null;
    } catch (Throwable $e) {
        error_log('Request file restore failed for #' . $fileId . ': ' . $e->getMessage());
        return null;
    } finally {
        if (is_resource($out)) fclose($out);
        if ($tmp && is_file($tmp)) @unlink($tmp);
    }
}

/**
 * "Attached files" list for a client request, in the original simple look (file links, sizes),
 * plus a "Download all" button when there are 2 or more files.
 * $withHeading: Client requests page (heading + sizes); false: employee dashboard (links only).
 * $staffActions: MD / manager can watch videos, replace missing files or ask the client to send them again.
 */
function requirement_files_html(array $files, bool $withHeading = true, bool $staffActions = false): string
{
    if (!$files) return '';
    $out = ($withHeading ? '<h4>Attached files</h4>' : '') . '<ul class="requirement-file-list">';
    $found = 0;
    foreach ($files as $file) {
        $id = (int) $file['id'];
        $name = h($file['original_file_name']);
        $size = $withHeading && isset($file['file_size_bytes']) ? '<span>' . h(number_format((int) $file['file_size_bytes'] / 1024 / 1024, 1)) . ' MB</span>' : '';
        $path = requirement_file_path($file);
        if ($path !== null) {
            $found++;
            $url = 'download-requirement-file.php?id=' . $id;
            $out .= '<li><a href="' . $url . '">' . $name . '</a>' . $size . '<a class="rq-file-btn" href="' . $url . '" title="Download ' . $name . '">⬇ Download</a>';
            if ($staffActions && requirement_video_mime($file, $path)) {
                $out .= '<details class="rq-video-preview"><summary aria-label="Watch video: ' . $name . '">Watch video</summary>'
                    . '<video controls playsinline preload="none" src="' . $url . '&amp;view=video" aria-label="' . $name . '"></video></details>';
            }
            $out .= '</li>';
            continue;
        }
        // Lost from the server folder (and no backup copy): say so, and let the MD / a manager put it back.
        $out .= '<li class="is-missing"><s>' . $name . '</s><span>File missing on server</span>';
        if ($staffActions) {
            $copies = requirement_assignment_copies($file, true);
            if ($copies) {
                $out .= '<details class="rq-video-preview"><summary>Restore from assigned work</summary>';
                foreach ($copies as $copy) {
                    $out .= '<form method="post" class="inline-form">' . csrf_field()
                        . '<input type="hidden" name="action" value="restore_requirement_file"><input type="hidden" name="file_id" value="' . $id . '">'
                        . '<input type="hidden" name="attachment_id" value="' . (int) $copy['id'] . '">'
                        . '<a href="assignment-file.php?id=' . (int) $copy['id'] . '" target="_blank" rel="noopener">' . h($copy['employee_name'] . ' · ' . $copy['original_name']) . '</a>'
                        . '<button type="submit" class="button secondary">Use this copy</button></form>';
                }
                $out .= '</details>';
            }
            $out .= '<form method="post" enctype="multipart/form-data" class="inline-form rq-replace-form" data-upload-progress>' . csrf_field()
                . '<input type="hidden" name="action" value="replace_requirement_file"><input type="hidden" name="file_id" value="' . $id . '">'
                . '<label class="rq-file-btn">⬆ Upload this file<input type="file" name="replacement" required hidden onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()"></label></form>'
                . '<form method="post" class="inline-form">' . csrf_field()
                . '<input type="hidden" name="action" value="ask_resend_file"><input type="hidden" name="file_id" value="' . $id . '">'
                . '<button type="submit" class="button secondary">Ask client to send again</button></form>';
        }
        $out .= '</li>';
    }
    $out .= '</ul>';
    // Only files that are really on the server go in the ZIP, so the button shows only when 2 or more are there.
    if ($found > 1 && !empty($files[0]['requirement_id'])) {
        $out .= '<a class="rq-download-all" href="download-requirement-files.php?id=' . (int) $files[0]['requirement_id'] . '">⬇ Download all (' . $found . ' files)</a>';
    }
    return $out;
}

/**
 * Back up older files that are still readable. A page view can hard-link a large file
 * without copying its contents.
 */
function requirement_file_keep_backup(array $file, string $path): void
{
    static $checked = [];
    $fileId = (int) ($file['id'] ?? 0);
    if ($fileId <= 0 || isset($checked[$fileId])) return;
    $checked[$fileId] = true;
    $ownsTransaction = false;
    try {
        $size = @filesize($path);
        if ($size === false || $size <= 0) return;
        if ($size > REQUIREMENT_BACKUP_MAX_BYTES) {
            // Protect older large uploads without copying gigabytes during a page view.
            requirement_large_backup($fileId, $path, $size, false);
            return;
        }
        if (one('SELECT 1 FROM requirement_file_chunks WHERE file_id=? LIMIT 1', [$fileId])) return;
        if (!db()->inTransaction()) {
            db()->beginTransaction();
            $ownsTransaction = true;
        }
        $current = one('SELECT file_path FROM requirement_files WHERE id=? FOR UPDATE', [$fileId]);
        if ($current && $current['file_path'] === $file['file_path'] && !one('SELECT 1 FROM requirement_file_chunks WHERE file_id=? LIMIT 1', [$fileId])) {
            requirement_file_backup($fileId, $path);
        }
        if ($ownsTransaction) db()->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && db()->inTransaction()) db()->rollBack();
        error_log('Request file backup check failed for #' . $fileId . ': ' . $e->getMessage());
    }
}

/** "uploads/photos: 3 client files · uploads/pdf: 1 · uploads/files: 0" (Hosting checks, missing-file message). */
function requirement_upload_summary(): string
{
    $parts = [];
    foreach (REQUIREMENT_UPLOAD_FOLDERS as $folder) {
        $dir = requirement_upload_base() . '/' . $folder;
        $parts[] = $folder . ': ' . (is_dir($dir) ? count(glob($dir . '/client-*') ?: []) . ' client file(s)' . (is_writable($dir) ? '' : ' (NOT writable)') : 'folder missing');
    }
    return implode(' · ', $parts);
}
