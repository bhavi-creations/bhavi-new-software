<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/client-development.php';
require_once __DIR__ . '/includes/client-reviews.php';
require_once __DIR__ . '/includes/client-intake.php';
require_once __DIR__ . '/includes/client-extra-meeting-history.php';

$user = require_roles(['admin']);
$view = $_GET['view'] ?? '';
$prospectsView = !isset($_GET['client']) && ($view === 'prospects' || isset($_GET['prospect']));
$addClientView = !isset($_GET['client']) && !$prospectsView && $view === 'new';
$renderFollowUpNavigation = static function (string $section = '') use ($prospectsView, $addClientView): void {
    $paymentsActive = $section === 'payments';
    $reviewsActive = $section === 'reviews';
    $existingClientsActive = !$prospectsView && !$addClientView && !$paymentsActive && !$reviewsActive;
    ?>
    <div class="toolbar">
        <nav class="inv-tabs" aria-label="Client views">
            <a class="inv-tab<?= $paymentsActive ? ' is-on' : '' ?>" href="client-follow-ups.php?view=clients&amp;section=payments"<?= $paymentsActive ? ' aria-current="page"' : '' ?>>Payments</a>
            <a class="inv-tab<?= $reviewsActive ? ' is-on' : '' ?>" href="client-follow-ups.php?view=clients&amp;section=reviews"<?= $reviewsActive ? ' aria-current="page"' : '' ?>>Reviews</a>
            <a class="inv-tab<?= $existingClientsActive ? ' is-on' : '' ?>" href="client-follow-ups.php"<?= $existingClientsActive ? ' aria-current="page"' : '' ?>>Existing clients</a>
            <a class="inv-tab<?= $prospectsView ? ' is-on' : '' ?>" href="client-follow-ups.php?view=prospects"<?= $prospectsView ? ' aria-current="page"' : '' ?>>Prospects</a>
        </nav>
        <?php if (!$addClientView): ?><a class="button" href="client-follow-ups.php?view=new"><?= icon('plus') ?> Add new client</a><?php endif; ?>
    </div>
<?php };
if ($addClientView) {
    require __DIR__.'/includes/client-follow-up-add-client.php';
    return;
}
if ($prospectsView) {
    require __DIR__.'/includes/client-prospects.php';
    return;
}

$clientId = filter_var($_GET['client'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$client = $clientId ? one('SELECT * FROM clients WHERE id=? AND deleted_at IS NULL', [$clientId]) : null;
if (isset($_GET['client']) && !$client) fail(404, 'Client not found.');
$base = 'client-follow-ups.php' . ($client ? '?client=' . $clientId : '');
$sections = ['requirement'=>'Follow-up details', 'visits'=>'Meeting details', 'payments'=>'Payment history', 'reviews'=>'Reviews'];
$actionSections = [
    'save_follow_up'=>'requirement', 'save_requirement'=>'requirement', 'save_visit'=>'visits',
    'save_receipt'=>'payments', 'delete_receipt'=>'payments', 'edit_client_review'=>'reviews', 'delete_client_review'=>'reviews',
];
$sectionUrl = static function (string $section, array $params = [], bool $anchor = true) use ($base): string {
    return $base.'&'.http_build_query(['section'=>$section] + $params).($anchor ? '#'.$section : '');
};
$action = '';
$error = null;
$receiptSlot = null;

$saveRequirements = static function (int $clientId): void {
    $saved = one('SELECT requirement,quoted_price,client_offer,services_taken FROM client_follow_ups WHERE client_id=?', [$clientId]);
    $requirement = array_key_exists('requirement', $_POST) ? optional_text('requirement', 5000) : ($saved['requirement'] ?? '');
    $services = array_key_exists('services_taken', $_POST) ? optional_text('services_taken', 1000) : ($saved['services_taken'] ?? '');
    $price = static function (string $key) use ($saved): ?string {
        if (!array_key_exists($key, $_POST)) return $saved[$key] ?? null;
        $value = optional_text($key, 13);
        return $value === '' ? null : decimal_money(money_cents($value));
    };
    query('INSERT INTO client_follow_ups (client_id,requirement,quoted_price,client_offer,services_taken) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE requirement=VALUES(requirement),quoted_price=VALUES(quoted_price),client_offer=VALUES(client_offer),services_taken=VALUES(services_taken)',
        [$clientId, $requirement, $price('quoted_price'), $price('client_offer'), $services]);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$client) fail(400, 'Choose a client first.');
    check_csrf();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'save_review') fail(403, 'Only clients can submit monthly reviews.');
    try {
        if ($action === 'save_requirement' || $action === 'save_follow_up') {
            db()->beginTransaction();
            $current = one('SELECT client_name,phone FROM clients WHERE id=? AND deleted_at IS NULL FOR UPDATE', [$clientId]);
            if (!$current) throw new InvalidArgumentException('Client is no longer available.');
            $saveRequirements($clientId);
            if ($action === 'save_follow_up') {
                client_save_lead($clientId, $current['client_name'], (string) $current['phone'], (int) $user['id']);
                client_save_follow_up_visit($clientId);
            }
            db()->commit();
            flash($action === 'save_follow_up' ? 'Client follow-up saved.' : 'Requirement and pricing saved.');
            redirect($sectionUrl('requirement'));
        }
        if ($action === 'save_visit') {
            $visitId = ($_POST['visit_id'] ?? '') === '' ? null : positive_id($_POST['visit_id']);
            $visit = $visitId ? one('SELECT * FROM client_visits WHERE id=? AND client_id=?', [$visitId, $clientId]) : null;
            if ($visitId && !$visit) throw new InvalidArgumentException('Visit not found for this client.');
            $requested = optional_date('requested_on');
            $visited = optional_date('visited_on');
            $meeting = optional_date('meeting_on');
            if (!$requested && !$visited && !$meeting) throw new InvalidArgumentException('Enter a requested visit, actual visit or meeting date.');
            $count = filter_var($_POST['meeting_count'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);
            if ($count === false) throw new InvalidArgumentException('Enter a whole meeting count between 0 and 65,535.');
            if ($count > 0 && !$meeting) throw new InvalidArgumentException('Choose the date when the meetings took place.');
            $employeeId = ($_POST['employee_id'] ?? '') === '' ? null : positive_id($_POST['employee_id']);
            $employeeName = '';
            if ($employeeId) {
                $employee = one("SELECT full_name FROM users WHERE id=? AND role='employee' AND account_status='active' AND deleted_at IS NULL", [$employeeId]);
                if (!$employee && $employeeId !== (int) ($visit['employee_id'] ?? 0)) throw new InvalidArgumentException('Choose an active employee.');
                $employeeName = $employee['full_name'] ?? $visit['employee_name'];
            }
            $visitor = optional_text('visitor_name', 150);
            $note = optional_text('visit_note', 1000);
            $values = [$requested, $visited, $meeting, $count, $employeeId, $employeeName, $visitor, $note];
            if ($visitId) {
                query('UPDATE client_visits SET requested_on=?,visited_on=?,meeting_on=?,meeting_count=?,employee_id=?,employee_name=?,visitor_name=?,note=? WHERE id=? AND client_id=?',
                    [...$values, $visitId, $clientId]);
            } else {
                $requestKey = $_POST['visit_request_key'] ?? '';
                if (!is_string($requestKey) || !preg_match('/^[a-f0-9]{32}$/D', $requestKey)) throw new InvalidArgumentException('Refresh the visit form and try again.');
                query('INSERT INTO client_visits (requested_on,visited_on,meeting_on,meeting_count,employee_id,employee_name,visitor_name,note,client_id,request_key)
                    VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id', [...$values, $clientId, $requestKey]);
            }
            flash('Visit and meeting details saved.');
            redirect($sectionUrl('visits'));
        }
        if ($action === 'save_receipt') {
            $paymentId = ($_POST['payment_id'] ?? '') === '' ? null : positive_id($_POST['payment_id']);
            if (array_key_exists('payment_slot', $_POST)) {
                $actionSections['save_receipt'] = 'requirement';
                $receiptSlot = filter_var($_POST['payment_slot'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2]]);
                if (!$receiptSlot) throw new InvalidArgumentException('Choose the first or second payment.');
            }
            save_client_receipt($clientId, (int) $user['id'], $paymentId, $receiptSlot);
            flash($paymentId ? 'Payment updated.' : 'Payment recorded.');
            if ($receiptSlot !== null) redirect($sectionUrl('requirement', [], false).'#follow-up-payments');
            redirect($sectionUrl('payments'));
        }
        if ($action === 'delete_receipt') {
            delete_client_receipt($clientId, positive_id($_POST['payment_id'] ?? null));
            flash('Payment deleted and client balance updated.');
            redirect($sectionUrl('payments'));
        }
        if ($action === 'edit_client_review' || $action === 'delete_client_review') {
            $month = client_review_month_input();
            if ($action === 'edit_client_review') {
                edit_client_submitted_review($clientId, $month);
                flash('Client review updated.');
                redirect($sectionUrl('reviews', ['review'=>$month], false).'#review-details');
            }
            query('DELETE r '.CLIENT_REVIEW_AUTHORS.' WHERE r.client_id=? AND r.review_month=?', [$clientId, $month.'-01']);
            flash('Client review deleted.');
            redirect($sectionUrl('reviews'));
        }
        throw new InvalidArgumentException('Invalid request.');
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = mutation_error($exception);
    }
}

$requestedSection = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
$legacySection = isset($_GET['payment']) || isset($_GET['receipt']) ? 'payments' : (isset($_GET['visit']) ? 'visits' : (isset($_GET['month']) ? 'reviews' : 'requirement'));
$section = $actionSections[$action] ?? (isset($sections[$requestedSection]) ? $requestedSection : $legacySection);
$recordsSection = in_array($section, ['payments', 'reviews'], true);
page_start($recordsSection ? 'Client Payments & Reviews' : 'Client follow-ups', 'client-follow-ups.php');
$renderFollowUpNavigation($section);

if (!$client && $recordsSection) {
    require __DIR__.'/includes/client-follow-up-directory.php';
    page_end();
    return;
}

$clientList = rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL ORDER BY client_name,id');
?>
<?php if (!$client): ?>
<section class="panel">
    <h2>Open an existing client</h2>
<?php endif; ?>
<?php if ($clientList): ?>
<form class="filters" method="get">
    <input type="hidden" name="view" value="clients">
    <?php if ($section !== 'requirement'): ?><input type="hidden" name="section" value="<?= h($section) ?>"><?php endif; ?>
    <div class="field"><label for="follow-up-client">Client name</label><select id="follow-up-client" name="client" required>
        <option value="">Choose a client</option><?= options($clientList, 'client_name', $clientId) ?>
    </select></div>
    <button class="primary" type="submit">Open client</button>
</form>
<?php else: ?><p class="muted">Clients you add will appear here.</p><?php endif; ?>
<?php if (!$client): ?>
</section>
<?php
    page_end();
    return;
endif;

$old = static function (string $forAction, string $key, $saved = '') use ($action): string {
    if ($action === $forAction && is_string($_POST[$key] ?? null)) return $_POST[$key];
    return (string) $saved;
};
$displayDate = static fn(?string $date): string => $date ? date('d M Y', strtotime($date)) : '—';
$originProspect = one('SELECT id FROM client_prospects WHERE client_id=?', [$clientId]);
$contact = implode(' · ', array_filter([$client['contact_person'], $client['phone']], static fn($value) => $value !== '' && $value !== null));
?>
<div class="toolbar">
    <div>
        <h2><?= h($client['client_name']) ?></h2>
        <?php if ($contact !== ''): ?><p class="muted"><?= h($contact) ?></p><?php endif; ?>
    </div>
    <div class="actions">
        <a class="button secondary" href="client-profile.php?id=<?= $clientId ?>">Client profile</a>
        <a class="button secondary" href="client-reuirement.php?client=<?= $clientId ?>">Client requests</a>
        <?php if ($originProspect): ?><a class="button secondary" href="client-follow-ups.php?prospect=<?= (int) $originProspect['id'] ?>">Original prospect</a><?php endif; ?>
    </div>
</div>
<nav class="inv-tabs follow-up-tabs" aria-label="Client follow-up sections">
    <?php foreach ($sections as $key=>$label): ?>
        <a class="inv-tab<?= $section === $key ? ' is-on' : '' ?>" href="<?= h($sectionUrl($key, [], false)) ?>" data-section="<?= h($key) ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($section === 'requirement'):
    require __DIR__.'/includes/client-follow-up-details.php';
elseif ($section === 'visits'):
    $visits = rows('SELECT * FROM client_visits WHERE client_id=? ORDER BY COALESCE(meeting_on,visited_on,requested_on) DESC,id DESC', [$clientId]);
    $editVisit = array_column($visits, null, 'id')[filter_var($_GET['visit'] ?? null, FILTER_VALIDATE_INT)] ?? [];
    $employees = rows("SELECT id,full_name FROM users WHERE role='employee' AND account_status='active' AND deleted_at IS NULL ORDER BY full_name,id");
    if (!empty($editVisit['employee_id']) && !in_array($editVisit['employee_id'], array_column($employees, 'id'), true)) {
        $employees[] = ['id' => $editVisit['employee_id'], 'full_name' => $editVisit['employee_name'] . ' (former or inactive)'];
    }
    $meetingsUrl = 'client-monthly-meeting.php?client='.$clientId;
?>
<section class="panel" id="visits">
    <div class="panel-heading">
        <h2>Meetings &amp; visits</h2>
        <div class="actions">
            <a class="button secondary" href="<?= h($meetingsUrl) ?>">Monthly meeting schedule</a>
            <a class="button" href="client-extra-meetings.php?client=<?= $clientId ?>">Add extra meeting</a>
        </div>
    </div>
    <?php error_message($error); ?>
    <h3>Extra meetings</h3>
    <?php extra_meeting_history($clientId, true); ?>
    <h3>Visit records</h3>
    <details class="simple-details"<?= $editVisit || $action === 'save_visit' ? ' open' : '' ?>>
        <summary><?= $editVisit ? 'Edit visit' : 'Add a visit' ?></summary>
    <form method="post" action="<?= h($sectionUrl('visits', $editVisit ? ['visit'=>$editVisit['id']] : [])) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_visit">
        <input type="hidden" name="visit_id" value="<?= h($editVisit['id'] ?? '') ?>">
        <input type="hidden" name="visit_request_key" value="<?= h($old('save_visit', 'visit_request_key', bin2hex(random_bytes(16)))) ?>">
        <div class="fields">
            <div class="field"><label for="requested-on">Date client asked us to come</label><input id="requested-on" type="date" name="requested_on" value="<?= h($old('save_visit', 'requested_on', $editVisit['requested_on'] ?? '')) ?>"></div>
            <div class="field"><label for="visited-on">Date we visited</label><input id="visited-on" type="date" name="visited_on" value="<?= h($old('save_visit', 'visited_on', $editVisit['visited_on'] ?? '')) ?>"></div>
            <div class="field"><label for="meeting-on">Date meetings took place</label><input id="meeting-on" type="date" name="meeting_on" value="<?= h($old('save_visit', 'meeting_on', $editVisit['meeting_on'] ?? '')) ?>"></div>
            <div class="field"><label for="meeting-count">Meetings on that date</label><input id="meeting-count" type="number" name="meeting_count" min="0" max="65535" step="1" required value="<?= h($old('save_visit', 'meeting_count', $editVisit['meeting_count'] ?? 0)) ?>"></div>
            <div class="field"><label for="visit-employee">Employee who visited</label><select id="visit-employee" name="employee_id"><option value="">Choose an employee</option><?= options($employees, 'full_name', $old('save_visit', 'employee_id', $editVisit['employee_id'] ?? '')) ?></select></div>
            <div class="field"><label for="visitor-name">Visitor name (manual entry)</label><input id="visitor-name" name="visitor_name" maxlength="150" value="<?= h($old('save_visit', 'visitor_name', $editVisit['visitor_name'] ?? '')) ?>"></div>
            <div class="field full"><label for="visit-note">Visit notes</label><textarea id="visit-note" name="visit_note" rows="2" maxlength="1000"><?= h($old('save_visit', 'visit_note', $editVisit['note'] ?? '')) ?></textarea></div>
        </div>
        <button class="primary" type="submit"><?= $editVisit ? 'Save visit changes' : 'Add visit' ?></button>
        <?php if ($editVisit): ?><a class="button secondary" href="<?= h($sectionUrl('visits')) ?>">Cancel</a><?php endif; ?>
    </form>
    </details>
    <?php if ($visits): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Requested visit</th><th>Actual visit</th><th>Meeting date</th><th>Meetings</th><th>Who went</th><th>Notes</th><th>Action</th></tr></thead>
            <tbody>
                <?php foreach ($visits as $visit): ?>
                    <tr>
                        <td><?= h($displayDate($visit['requested_on'])) ?></td><td><?= h($displayDate($visit['visited_on'])) ?></td>
                        <td><?= h($displayDate($visit['meeting_on'])) ?></td><td><?= (int) $visit['meeting_count'] ?></td>
                        <td><?= h(implode(', ', array_filter([$visit['employee_name'], $visit['visitor_name']], static fn($name) => $name !== '')) ?: '—') ?></td>
                        <td><?= nl2br(h($visit['note'])) ?></td>
                        <td><a href="<?= h($sectionUrl('visits', ['visit'=>$visit['id']])) ?>">Edit</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">No visits or meetings recorded yet.</p><?php endif; ?>
</section>

<?php elseif ($section === 'payments'):
    require __DIR__.'/includes/client-follow-up-payments.php';

else:
    $reviews = rows(CLIENT_SUBMITTED_REVIEWS.' ORDER BY r.review_month DESC', [$clientId]);
    $editReview = isset($_GET['edit_review']);
    $reviewMonth = $_GET['edit_review'] ?? $_GET['review'] ?? null;
    $selectedReview = is_string($reviewMonth) ? (array_column($reviews, null, 'review_month')[$reviewMonth.'-01'] ?? null) : null;
    if ($reviewMonth !== null && !$selectedReview) $error ??= 'Client review is no longer available.';
?>
<section class="panel" id="reviews">
    <h2>Monthly client reviews</h2>
    <?php error_message($error); ?>
    <?php if ($selectedReview): ?>
        <section id="review-details" class="client-record-details" aria-labelledby="review-details-heading">
            <h3 id="review-details-heading"><?= $editReview ? 'Edit review' : 'Review details' ?></h3>
            <dl class="details-list">
                <dt>Client</dt><dd><?= h($client['client_name']) ?></dd>
                <dt>Month</dt><dd><?= h(date('F Y', strtotime($selectedReview['review_month']))) ?></dd>
                <dt>Submitted by</dt><dd><?= h($selectedReview['reviewer_name']) ?></dd>
                <dt>Last updated</dt><dd><?= h(date('d M Y, g:i A', strtotime($selectedReview['updated_at']))) ?></dd>
                <?php if (!$editReview): ?>
                    <dt>Rating</dt><dd><?= h(rtrim(rtrim($selectedReview['score'], '0'), '.')) ?>%</dd>
                    <dt>Feedback</dt><dd><?= nl2br(h($selectedReview['feedback'] ?: '—')) ?></dd>
                <?php endif; ?>
            </dl>
            <?php if ($editReview): ?>
                <form method="post" action="<?= h($sectionUrl('reviews', ['edit_review'=>$reviewMonth], false).'#review-details') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="edit_client_review">
                    <input type="hidden" name="review_month" value="<?= h($reviewMonth) ?>">
                    <div class="fields">
                        <div class="field"><label for="client-review-score">Rating out of 100%</label><input id="client-review-score" name="score" type="number" min="0" max="100" step="0.01" required value="<?= h($old('edit_client_review', 'score', $selectedReview['score'])) ?>"></div>
                        <div class="field full"><label for="client-review-feedback">Feedback</label><textarea id="client-review-feedback" name="feedback" rows="4" maxlength="1000"><?= h($old('edit_client_review', 'feedback', $selectedReview['feedback'])) ?></textarea></div>
                    </div>
                    <button class="primary" type="submit">Save review changes</button>
                    <a class="button secondary" href="<?= h($sectionUrl('reviews', ['review'=>$reviewMonth], false).'#review-details') ?>">Cancel</a>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($reviews): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Month</th><th>Score</th><th>Feedback</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($reviews as $review): $month = substr($review['review_month'], 0, 7); ?>
                    <tr id="review-<?= h($month) ?>">
                        <td><?= h(date('F Y', strtotime($review['review_month']))) ?></td>
                        <td><?= h(rtrim(rtrim($review['score'], '0'), '.')) ?>%</td>
                        <td><?= nl2br(h($review['feedback'])) ?></td>
                        <td><?php render_client_review_actions($clientId, $month); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">This client hasn’t submitted a monthly review yet.</p><?php endif; ?>
</section>
<?php endif; ?>
<script>
const followUpSection = location.hash.slice(1);
if (followUpSection && !document.getElementById(followUpSection)) {
    const tabs = document.querySelectorAll('.follow-up-tabs a');
    for (const tab of tabs) {
        if (tab.dataset.section === followUpSection) {
            location.replace(tab.href);
            break;
        }
    }
}
</script>
<?php page_end(); ?>
