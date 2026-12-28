<?php
require_once __DIR__ . '/includes/seo.php';
$user = seo_user(true);
$isClient = $user['role'] === 'client';
$isMd = $user['role'] === 'admin';
$isSeo = is_seo_employee($user);
$error = null;
$formValues = [];
$edit = null;
$scope = 'c.deleted_at IS NULL';
$params = [];
if ($isClient) {
    require_once __DIR__ . '/includes/client-portal.php';
    $ownClient = own_client();
    // The history, notification and PDF routes all enforce the same release boundary.
    $scope .= ' AND c.id=? AND r.approved_at IS NOT NULL AND r.sent_at IS NOT NULL';
    $params[] = $ownClient['id'];
}
$source = ' FROM seo_monthly_reports r JOIN clients c ON c.id=r.client_id';
if (isset($_GET['pdf'])) {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) fail(405, 'Read only.');
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT);
    if (!$id) fail(404, 'PDF not found.');
    work_pdf_stream(one('SELECT r.pdf_key,r.pdf_name' . $source . ' WHERE ' . $scope . ' AND r.id=?', [...$params, $id]));
}
if ($isSeo && isset($_GET['edit'])) {
    $edit = one('SELECT r.*' . $source . ' WHERE c.deleted_at IS NULL AND r.id=? AND r.submitted_by=? AND r.approved_at IS NULL AND r.sent_at IS NULL',
        [filter_var($_GET['edit'], FILTER_VALIDATE_INT), $user['id']]);
    if (!$edit) fail(404, 'This report is no longer available for editing.');
    $formValues = $edit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($isSeo && $action === 'submit') {
            $id = seo_submit_report($user);
            flash('Report submitted to the Managing Director for approval.');
        } elseif ($isMd && in_array($action, ['approve', 'send', 'reopen'], true)) {
            $id = seo_review_report($user, $action);
            flash(match ($action) {
                'approve' => 'Report approved. Select Send to client to share it in the client portal.',
                'send' => 'Report delivered to the client portal. The client has been notified.',
                'reopen' => 'The author can now edit the report. Approval is required again.',
            });
        } else {
            fail(403, 'You cannot perform this report action.');
        }
        redirect('seo-reports.php?report_id=' . $id);
    } catch (Throwable $e) {
        $error = mutation_error($e);
        if ($isSeo) $formValues = array_filter($_POST, 'is_string');
    }
}

$clients = $isClient ? [] : rows('SELECT id,client_name,is_active FROM clients WHERE deleted_at IS NULL ORDER BY client_name,id');
$clientId = $isClient ? (int) $ownClient['id'] : (int) filter_var($_GET['client_id'] ?? 0, FILTER_VALIDATE_INT);
$month = $_GET['month'] ?? '';
$status = $isClient ? '' : ($_GET['status'] ?? '');
$statuses = ['pending' => 'Pending approval', 'approved' => 'Approved', 'sent' => 'Sent'];
$reportId = filter_var($_GET['report_id'] ?? 0, FILTER_VALIDATE_INT);
if ($reportId) {
    $scope .= ' AND r.id=?';
    $params[] = $reportId;
}
if (!$isClient && $clientId) {
    $scope .= ' AND r.client_id=?';
    $params[] = $clientId;
}
if ($month !== '') {
    try { $params[] = seo_month($month); } catch (InvalidArgumentException $e) { fail(400, $e->getMessage()); }
    $scope .= ' AND r.report_month=?';
}
if ($status !== '') {
    $scope .= match ($status) {
        'pending' => ' AND r.approved_at IS NULL',
        'approved' => ' AND r.approved_at IS NOT NULL AND r.sent_at IS NULL',
        'sent' => ' AND r.sent_at IS NOT NULL',
        default => fail(400, 'Choose a valid status.'),
    };
}
$page = max(1, (int) filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT));
$pageSize = 24;
$reports = rows('SELECT r.*,c.client_name,u.full_name AS author' . $source . ' JOIN users u ON u.id=r.submitted_by
    WHERE ' . $scope . ' ORDER BY r.report_month DESC,c.client_name,r.id LIMIT ? OFFSET ?', [...$params, $pageSize + 1, ($page - 1) * $pageSize]);
if ($reportId && !$reports) fail(404, 'Report not found.');
if ($reportId) $clientId = (int) $reports[0]['client_id'];
$hasNext = count($reports) > $pageSize;
if ($hasNext) array_pop($reports);
$pageLink = static fn(int $n) => '?' . http_build_query(['month' => $month, 'status' => $status, 'client_id' => $isClient ? null : $clientId, 'page' => $n]);
$dateLabel = static fn(string $date) => date('j M Y, g:i a', strtotime($date));
page_start('SEO reports', 'seo-reports.php', false);
?>
<div class="seo-page">
    <header class="seo-head">
        <div>
            <h1>Monthly SEO reports</h1>
            <p><?= $isClient ? 'Open your PDF, future plan and expected results for each month.' : ($isMd ? 'Review each report, approve it and then send it to the client portal.' : 'Submit one report per client each month. You can edit your report until approval.') ?></p>
        </div>
        <?php if (!$isClient): ?><a class="button secondary" href="seo-client-briefs.php<?= $clientId ? '?client_id=' . $clientId : '' ?>">Client briefs &rarr;</a><?php endif; ?>
    </header>
    <?php error_message($error); ?>
    <?php if ($isSeo): ?>
        <details class="panel seo-compose" <?= $edit || $error || (!$reports && !$status) ? 'open' : '' ?>>
            <summary><?= $edit ? 'Edit pending report' : 'Add monthly report' ?></summary>
            <form method="post" enctype="multipart/form-data" data-upload-progress="work-pdf">
                <?= csrf_field() ?><input type="hidden" name="action" value="submit">
                <?php if ($edit): ?>
                    <input type="hidden" name="report_id" value="<?= (int) $edit['id'] ?>">
                    <input type="hidden" name="revision" value="<?= (int) ($formValues['revision'] ?? $edit['revision']) ?>">
                <?php endif; ?>
                <div class="fields">
                    <div class="field">
                        <label for="report-client">Client name</label>
                        <select id="report-client" name="client_id" required><option value="">Choose client</option>
                            <?= options(array_filter($clients, static fn($c) => $c['is_active']), 'client_name', $formValues['client_id'] ?? $clientId) ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="report-month">Report month</label>
                        <input id="report-month" type="month" name="report_month" value="<?= h(substr($formValues['report_month'] ?? ($month ?: date('Y-m')), 0, 7)) ?>" required>
                    </div>
                    <div class="field full">
                        <label for="report-pdf"><?= $edit ? 'Replace PDF (optional)' : 'Report PDF' ?></label>
                        <input id="report-pdf" type="file" accept=".pdf,application/pdf" name="report_pdf" <?= $edit ? '' : 'required' ?>>
                        <small class="muted">Up to 100 MB. The upload date is recorded automatically.
                            <?php if ($edit): ?>Current file <a href="?pdf=<?= (int) $edit['id'] ?>" target="_blank" rel="noopener"><?= h($edit['pdf_name']) ?></a> · Uploaded <?= h($dateLabel($edit['uploaded_at'])) ?><?php endif; ?>
                        </small>
                    </div>
                    <div class="field full">
                        <label for="future-plan">Future plan / work</label>
                        <textarea id="future-plan" name="future_plan" maxlength="5000" placeholder="What will you work on next for this client?" required><?= h($formValues['future_plan'] ?? '') ?></textarea>
                    </div>
                    <div class="field">
                        <label for="result-days">Expected results in days</label>
                        <input id="result-days" name="result_days" type="number" min="1" max="1000000" step="1" placeholder="e.g. 30" value="<?= h($formValues['result_days'] ?? '') ?>">
                        <small class="muted">Enter the number of days, a reason, or both.</small>
                    </div>
                    <div class="field">
                        <label for="result-reason">Results / reason</label>
                        <textarea id="result-reason" name="result_reason" maxlength="5000" placeholder="Describe the results or explain why the timing is uncertain."><?= h($formValues['result_reason'] ?? '') ?></textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="primary" type="submit"><?= $edit ? 'Save changes' : 'Submit for approval' ?></button>
                    <?php if ($edit): ?><a href="?report_id=<?= (int) $edit['id'] ?>">Cancel</a><?php endif; ?>
                </div>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($reportId): ?>
        <nav class="seo-history-links" aria-label="Report history">
            <a href="seo-reports.php">&larr; All reports</a>
            <?php if (!$isClient): ?>
                <a href="?client_id=<?= $clientId ?>">Client history</a>
                <a href="?client_id=<?= $clientId ?>&amp;status=sent">View sent months</a>
            <?php endif; ?>
        </nav>
    <?php else: ?>
    <section class="panel">
        <div class="panel-heading">
            <h2>Report history</h2>
            <?php if (!$isClient && $clientId): ?><a href="?client_id=<?= $clientId ?>&amp;status=sent">View sent months</a><?php endif; ?>
        </div>
        <form class="filters" method="get">
            <?php if (!$isClient): ?>
                <div class="field">
                    <label for="history-client">Client</label>
                    <select id="history-client" name="client_id"><option value="">All clients</option><?= options($clients, 'client_name', $clientId) ?></select>
                </div>
            <?php endif; ?>
            <div class="field">
                <label for="history-month">Month</label>
                <input id="history-month" type="month" name="month" value="<?= h($month) ?>">
            </div>
            <?php if (!$isClient): ?>
                <div class="field">
                    <label for="history-status">Status</label>
                    <select id="history-status" name="status"><option value="">All statuses</option>
                        <?php foreach ($statuses as $value => $label): ?><option value="<?= $value ?>" <?= $status === $value ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <button type="submit" class="primary">View history</button>
            <a class="button secondary" href="seo-reports.php">Show all</a>
        </form>
    </section>
    <?php endif; ?>
    <?php if (!$reports): ?><p class="panel muted"><?= $isClient ? 'No SEO reports have been sent for this selection.' : 'No reports for this selection.' ?></p><?php endif; ?>
    <?php foreach ($reports as $r):
        $id = (int) $r['id'];
        $state = $r['sent_at'] ? 'sent' : ($r['approved_at'] ? 'approved' : 'pending');
    ?>
        <details id="report-<?= $id ?>" class="panel seo-report" <?= count($reports) === 1 ? 'open' : '' ?>>
            <summary>
                <span><?= h(date('F Y', strtotime($r['report_month']))) ?><?= $isClient ? '' : ' · ' . h($r['client_name']) ?></span>
                <span class="seo-state <?= $state ?>"><?= $statuses[$state] ?><?= $r['sent_at'] ? ' · ' . h($dateLabel($r['sent_at'])) : '' ?></span>
            </summary>
            <div class="seo-sub">
                PDF uploaded <?= h($dateLabel($r['uploaded_at'])) ?><?= $isClient ? '' : ' by ' . h($r['author']) ?>
                <?php if (!$isClient && $r['approved_at']): ?> · Approved <?= h($dateLabel($r['approved_at'])) ?><?php endif; ?>
            </div>
            <div class="seo-file">
                <?= icon('document') ?><strong><?= h($r['pdf_name']) ?></strong>
                <a href="?pdf=<?= $id ?>" target="_blank" rel="noopener">View PDF ↗</a>
                <a href="?pdf=<?= $id ?>&amp;download=1">Download</a>
            </div>
            <div class="seo-content">
                <div><h3>Future plan / work</h3><p class="seo-text"><?= h($r['future_plan']) ?></p></div>
                <div><h3>Expected results</h3>
                    <?php if ($r['result_days']): ?><p>Expected in <strong><?= (int) $r['result_days'] ?> <?= (int) $r['result_days'] === 1 ? 'day' : 'days' ?></strong></p><?php endif; ?>
                    <?php if ($r['result_reason'] !== null && $r['result_reason'] !== ''): ?><p class="seo-text"><?= h($r['result_reason']) ?></p><?php endif; ?>
                </div>
            </div>
            <?php if ($isMd && !$r['sent_at']): ?>
                <form method="post" class="seo-foot">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= $id ?>">
                    <input type="hidden" name="revision" value="<?= (int) $r['revision'] ?>">
                    <?php if ($r['approved_at']): ?>
                        <button class="primary" type="submit" name="action" value="send">Send to client</button>
                        <small>Shares this report with <?= h($r['client_name']) ?> and locks it.</small>
                        <button class="secondary" type="submit" name="action" value="reopen">Reopen for editing</button>
                    <?php else: ?>
                        <button class="primary" type="submit" name="action" value="approve">Approve report</button>
                        <small>Only sent reports appear in the client portal.</small>
                    <?php endif; ?>
                </form>
            <?php elseif ($isSeo && (int) $r['submitted_by'] === (int) $user['id'] && !$r['approved_at']): ?>
                <a class="button secondary" href="?edit=<?= $id ?>">Edit report</a>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
    <nav class="form-actions" aria-label="Report history pages">
        <?php if ($page > 1): ?><a class="button secondary" href="<?= h($pageLink($page - 1)) ?>">&larr; Previous</a><?php endif; ?>
        <?php if ($hasNext): ?><a class="button secondary" href="<?= h($pageLink($page + 1)) ?>">Next &rarr;</a><?php endif; ?>
    </nav>
</div>
<?php page_end(); ?>
