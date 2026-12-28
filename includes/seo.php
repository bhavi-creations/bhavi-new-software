<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/work-pdf.php';

function seo_user(bool $allowClient = false): array
{
    $user = require_roles($allowClient ? ['admin', 'employee', 'client'] : ['admin', 'employee']);
    if (!empty($user['real_role']) || ($user['role'] === 'employee' && !is_seo_employee($user))) {
        fail(403, 'This area is for the SEO team and Managing Director.');
    }
    return $user;
}

function seo_month($value): string
{
    if (!is_string($value) || !preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $value)) {
        throw new InvalidArgumentException('Choose a valid report month.');
    }
    return $value . '-01';
}

function seo_count(string $field, int $min = 0): int
{
    $value = filter_var($_POST[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 1000000]]);
    if ($value === false) throw new InvalidArgumentException('Enter a whole number from ' . $min . ' to 1,000,000 for ' . str_replace('_', ' ', $field) . '.');
    return $value;
}

function seo_save_brief(int $clientId): void
{
    $blogs = seo_count('monthly_blogs');
    $newsletters = seo_count('monthly_newsletters');
    $brief = text_input('seo_brief', 5000, false);
    query('UPDATE clients SET reply_to_comments=?,seo_enabled=?,monthly_blogs=?,monthly_newsletters=?,seo_brief=?,seo_brief_updated_at=NOW()
        WHERE id=? AND deleted_at IS NULL AND is_active=1',
        [(int) isset($_POST['reply_to_comments']), (int) isset($_POST['seo_enabled']), $blogs, $newsletters, $brief, $clientId]);
}

function seo_notify(int $reportId, int $recipient, string $title, string $message): void
{
    query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message,seo_report_id)
        VALUES (?,?,'general',?,?,?)", [$recipient, current_user()['id'], $title, $message, $reportId]);
}

/** The author can correct a pending report. A send always uses the exact approved version. */
function seo_submit_report(array $user): int
{
    $clientId = positive_id($_POST['client_id'] ?? null);
    $month = seo_month($_POST['report_month'] ?? null);
    $plan = text_input('future_plan', 5000);
    $days = ($_POST['result_days'] ?? '') === '' ? null : seo_count('result_days', 1);
    $reason = isset($_POST['result_reason']) ? text_input('result_reason', 5000, false) : '';
    if (!$days && $reason === '') throw new InvalidArgumentException('Enter the expected number of days or explain why the timing is uncertain.');
    $id = empty($_POST['report_id']) ? null : positive_id($_POST['report_id']);
    $pdf = $old = null;
    db()->beginTransaction();
    try {
        $client = one('SELECT client_name FROM clients WHERE id=? AND deleted_at IS NULL AND is_active=1 FOR UPDATE', [$clientId]);
        if (!$client) throw new InvalidArgumentException('Choose an active client.');
        if ($id) {
            $old = one('SELECT * FROM seo_monthly_reports WHERE id=? AND submitted_by=? AND approved_at IS NULL AND sent_at IS NULL FOR UPDATE', [$id, $user['id']]);
            if (!$old || (int) $old['revision'] !== positive_id($_POST['revision'] ?? null)) {
                throw new InvalidArgumentException('This report has changed or is no longer editable. Refresh the report history.');
            }
        }
        if (one('SELECT id FROM seo_monthly_reports WHERE client_id=? AND report_month=? AND id<>?', [$clientId, $month, $id ?: 0])) {
            throw new InvalidArgumentException('A report already exists for this client and month. Check the report history.');
        }
        $pdf = work_pdf_upload('report_pdf');
        if (!$old && !$pdf) throw new InvalidArgumentException('Choose a PDF for the monthly report.');
        $params = [$clientId, $month, $plan, $days, $reason, $pdf['pdf_key'] ?? $old['pdf_key'], $pdf['pdf_name'] ?? $old['pdf_name']];
        if ($old) {
            query('UPDATE seo_monthly_reports SET client_id=?,report_month=?,future_plan=?,result_days=?,result_reason=?,
                pdf_key=?,pdf_name=?,uploaded_at=IF(?,NOW(),uploaded_at),revision=revision+1 WHERE id=?',
                [...$params, (int) ($pdf !== null), $id]);
        } else {
            query('INSERT INTO seo_monthly_reports (client_id,report_month,future_plan,result_days,result_reason,pdf_key,pdf_name,submitted_by,uploaded_at)
                VALUES (?,?,?,?,?,?,?,?,NOW())', [...$params, $user['id']]);
            $id = (int) db()->lastInsertId();
        }
        foreach (rows("SELECT id FROM users WHERE role='admin' AND admin_scope IN ('full','work') AND account_status='active' AND deleted_at IS NULL") as $md) {
            seo_notify($id, (int) $md['id'], 'SEO report for approval', $client['client_name'] . ' · ' . date('F Y', strtotime($month)) . ' · ' . $user['full_name']);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        work_pdf_remove($pdf['pdf_key'] ?? null);
        throw $e;
    }
    if ($pdf && $old) work_pdf_remove($old['pdf_key']);
    return $id;
}

function seo_review_report(array $user, string $action): int
{
    $id = positive_id($_POST['report_id'] ?? null);
    $revision = positive_id($_POST['revision'] ?? null);
    db()->beginTransaction();
    try {
        $report = one('SELECT r.*,c.client_name,c.user_id,c.is_active FROM seo_monthly_reports r JOIN clients c ON c.id=r.client_id
            WHERE r.id=? AND c.deleted_at IS NULL FOR UPDATE', [$id]);
        if (!$report || $report['sent_at'] || (int) $report['revision'] !== $revision) {
            throw new InvalidArgumentException('This report has changed or was already sent. Review the latest report.');
        }
        $month = date('F Y', strtotime($report['report_month']));
        if (!is_readable(work_pdf_path($report['pdf_key'])) && $action !== 'reopen') {
            throw new InvalidArgumentException('The PDF is missing. Ask the SEO team to upload it again.');
        }
        if ($action === 'approve' && !$report['approved_at']) {
            query('UPDATE seo_monthly_reports SET approved_at=NOW(),approved_by=?,revision=revision+1 WHERE id=?', [$user['id'], $id]);
        } elseif ($action === 'reopen' && $report['approved_at']) {
            query('UPDATE seo_monthly_reports SET approved_at=NULL,approved_by=NULL,revision=revision+1 WHERE id=?', [$id]);
            seo_notify($id, (int) $report['submitted_by'], 'SEO report reopened for editing', $report['client_name'] . ' · ' . $month);
        } elseif ($action === 'send' && $report['approved_at']) {
            if (!$report['is_active'] || !one("SELECT id FROM users WHERE id=? AND role='client' AND account_status='active' AND deleted_at IS NULL FOR UPDATE", [$report['user_id']])) {
                throw new InvalidArgumentException('Set up an active client login before sending this report.');
            }
            query('UPDATE seo_monthly_reports SET sent_at=NOW(),sent_by=?,revision=revision+1 WHERE id=?', [$user['id'], $id]);
            seo_notify($id, (int) $report['user_id'], 'SEO report ready · ' . $month, 'Your monthly SEO report, future plan and expected results are ready to view.');
        } else {
            throw new InvalidArgumentException('Approve the pending report before sending it to the client.');
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    return $id;
}
