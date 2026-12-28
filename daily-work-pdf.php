<?php
require_once __DIR__ . '/includes/work-pdf.php';
$user = require_roles(['admin', 'manager', 'employee']);
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) fail(405, 'Read only.');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id) fail(404, 'PDF not found.');
$record = one("SELECT e.pdf_key,e.pdf_name FROM daily_work_entries e
    JOIN daily_work_submissions s ON s.id=e.submission_id JOIN users u ON u.id=s.employee_id
    WHERE e.id=? AND u.deleted_at IS NULL AND (s.employee_id=? OR (s.submission_status='submitted' AND ?=1))",
    [$id, $user['id'], (int) is_staff()]);
work_pdf_stream($record);
