<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file-stream.php';

function work_pdf_path(string $key): string
{
    if (!preg_match('/^[a-f0-9]{48}$/D', $key)) throw new InvalidArgumentException('Invalid PDF reference.');
    return dirname(__DIR__) . '/storage/work-pdfs/' . $key . '.bin';
}

/** Accept both a single upload and one file per row in a batch of tasks. */
function work_pdf_upload(string $field, $index = null): ?array
{
    $file = $_FILES[$field] ?? null;
    if (!$file) return null;
    if ($index !== null) {
        if (!is_array($file['error'] ?? null)) throw new InvalidArgumentException('Choose a PDF for each task separately.');
        if (!isset($file['error'][$index])) return null;
        $file = array_map(static fn($values) => $values[$index] ?? null, $file);
    }
    if (($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) return null;
    $tmp = $file['tmp_name'] ?? '';
    $name = $file['name'] ?? '';
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !upload_is_valid($tmp) || !is_string($name)) {
        throw new InvalidArgumentException('PDF upload failed. Choose the file again and check the upload limit.');
    }
    $name = basename(str_replace('\\', '/', $name));
    if (filesize($tmp) > 100 * 1024 * 1024) throw new InvalidArgumentException('Each PDF must be 100 MB or smaller.');
    if (mb_strlen($name) > 255 || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf'
        || file_get_contents($tmp, false, null, 0, 5) !== '%PDF-' || upload_detected_mime($tmp) !== 'application/pdf') {
        throw new InvalidArgumentException('Choose a valid PDF file with a .pdf extension.');
    }
    $key = bin2hex(random_bytes(24));
    chunk_upload_dir('work-pdfs');
    if (!upload_move($tmp, work_pdf_path($key))) throw new InvalidArgumentException('Could not save the PDF. Check storage permissions.');
    return ['pdf_key' => $key, 'pdf_name' => $name];
}

function work_pdf_remove(?string $key): void
{
    if ($key && preg_match('/^[a-f0-9]{48}$/D', $key)) @unlink(work_pdf_path($key));
}

function work_pdf_stream(?array $record): void
{
    if (empty($record['pdf_key'])) fail(404, 'PDF not found.');
    session_write_close();
    stream_stored_file(work_pdf_path($record['pdf_key']), 'application/pdf', $record['pdf_name'], isset($_GET['download']), 'private, no-store');
}

function daily_pdf_link(array $entry): string
{
    if (empty($entry['pdf_key'])) return '';
    return '<a href="daily-work-pdf.php?id=' . (int) $entry['id'] . '" target="_blank" rel="noopener" title="' . h($entry['pdf_name']) . '">View PDF ↗</a>';
}
