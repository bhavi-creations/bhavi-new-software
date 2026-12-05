<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/client-development.php';

$user = require_roles(['admin']);
$clientId = filter_var($_GET['client'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$client = $clientId ? one('SELECT * FROM clients WHERE id=? AND deleted_at IS NULL', [$clientId]) : null;
if (isset($_GET['client']) && !$client) fail(404, 'Client not found.');
$base = 'client-follow-ups.php' . ($client ? '?client=' . $clientId : '');
$action = '';
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$client) fail(400, 'Choose a client first.');
    check_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save_requirement') {
            $requirement = optional_text('requirement', 5000);
            $quotedPrice = ($_POST['quoted_price'] ?? '') === '' ? null : decimal_money(money_cents($_POST['quoted_price']));
            $clientOffer = ($_POST['client_offer'] ?? '') === '' ? null : decimal_money(money_cents($_POST['client_offer']));
            $services = optional_text('services_taken', 1000);
            query('INSERT INTO client_follow_ups (client_id,requirement,quoted_price,client_offer,services_taken) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE requirement=VALUES(requirement),quoted_price=VALUES(quoted_price),client_offer=VALUES(client_offer),services_taken=VALUES(services_taken)',
                [$clientId, $requirement, $quotedPrice, $clientOffer, $services]);
            flash('Requirement and pricing saved.');
            redirect($base . '#requirement');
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
            redirect($base . '#visits');
        }
        if ($action === 'save_receipt') {
            $paymentId = ($_POST['payment_id'] ?? '') === '' ? null : positive_id($_POST['payment_id']);
            save_client_receipt($clientId, (int) $user['id'], $paymentId);
            flash($paymentId ? 'Payment updated.' : 'Payment recorded.');
            redirect($base . '#payments');
        }
        if ($action === 'save_review') {
            $month = $_POST['review_month'] ?? '';
            if (!is_string($month) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) throw new InvalidArgumentException('Choose a valid review month.');
            $score = $_POST['score'] ?? '';
            if (!is_string($score) || !preg_match('/^[0-9]{1,3}(\.[0-9]{1,2})?$/D', $score) || (float) $score > 100) {
                throw new InvalidArgumentException('Enter a review score from 0 to 100%.');
            }
            query('INSERT INTO client_monthly_reviews (client_id,review_month,score,feedback,updated_by) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE score=VALUES(score),feedback=VALUES(feedback),updated_by=VALUES(updated_by)',
                [$clientId, $month . '-01', $score, optional_text('feedback', 1000), $user['id']]);
            flash('Monthly review saved.');
            redirect($base . '&month=' . $month . '#reviews');
        }
        throw new InvalidArgumentException('Invalid request.');
    } catch (Throwable $exception) {
        $error = mutation_error($exception);
    }
}

$clientList = rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL ORDER BY client_name,id');
page_start('Client follow-ups', 'client-follow-ups.php');
if (!in_array($action, ['save_requirement', 'save_visit', 'save_receipt', 'save_review'], true)) error_message($error);
?>
<form class="filters" method="get">
    <div class="field"><label for="follow-up-client">Client</label><select id="follow-up-client" name="client" required>
        <option value="">Choose a client</option><?= options($clientList, 'client_name', $clientId) ?>
    </select></div>
    <button class="primary" type="submit">Open client</button>
</form>
<?php if (!$client): ?>
    <section class="panel"><p class="muted">Choose a client to manage their requirements, visits, payments and monthly reviews.</p></section>
<?php
    page_end();
    return;
endif;

$followUp = one('SELECT * FROM client_follow_ups WHERE client_id=?', [$clientId]);
$serviceLabels = array_intersect_key(CLIENT_SERVICES, array_flip(explode(',', $client['services'])));
$serviceLabels += array_intersect_key(CLIENT_DEVELOPMENT_SERVICES, client_development_services($client));
$visits = rows('SELECT * FROM client_visits WHERE client_id=? ORDER BY COALESCE(meeting_on,visited_on,requested_on) DESC,id DESC', [$clientId]);
$visitById = array_column($visits, null, 'id');
$editVisit = $visitById[filter_var($_GET['visit'] ?? null, FILTER_VALIDATE_INT)] ?? [];
$employees = rows("SELECT id,full_name FROM users WHERE role='employee' AND account_status='active' AND deleted_at IS NULL ORDER BY full_name,id");
$employeeNames = array_column($employees, 'full_name', 'id');
if (!empty($editVisit['employee_id']) && !isset($employeeNames[$editVisit['employee_id']])) {
    $employees[] = ['id' => $editVisit['employee_id'], 'full_name' => $editVisit['employee_name'] . ' (former or inactive)'];
}
$payments = rows('SELECT * FROM client_payments WHERE client_id=? ORDER BY payment_date,id', [$clientId]);
$paymentById = array_column($payments, null, 'id');
$editPayment = $paymentById[filter_var($_GET['payment'] ?? null, FILTER_VALIDATE_INT)] ?? [];
$reviews = rows('SELECT review_month,score,feedback FROM client_monthly_reviews WHERE client_id=? ORDER BY review_month DESC', [$clientId]);
$reviewByMonth = array_column($reviews, null, 'review_month');
$reviewMonth = $_GET['month'] ?? date('Y-m');
if (!is_string($reviewMonth) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $reviewMonth)) $reviewMonth = date('Y-m');
$editReview = $reviewByMonth[$reviewMonth . '-01'] ?? [];
$old = static function (string $forAction, string $key, $saved = '') use ($action): string {
    if ($action === $forAction && is_string($_POST[$key] ?? null)) return $_POST[$key];
    return (string) $saved;
};
$displayDate = static fn(?string $date): string => $date ? date('d M Y', strtotime($date)) : '—';
$paymentLabels = ['First payment', 'Second payment'];
?>
<div class="toolbar">
    <h2><?= h($client['client_name']) ?></h2>
    <div class="actions">
        <a class="button secondary" href="client-profile.php?id=<?= $clientId ?>">Client profile</a>
        <a class="button secondary" href="client-reuirement.php?client=<?= $clientId ?>">Client requests</a>
    </div>
</div>
<nav class="toolbar" aria-label="Follow-up sections">
    <a href="#requirement">Requirement &amp; pricing</a>
    <a href="#visits">Visits &amp; meetings</a>
    <a href="#payments">Payments</a>
    <a href="#reviews">Monthly reviews</a>
</nav>

<section class="panel" id="requirement">
    <h2>Requirement &amp; pricing</h2>
    <?php if ($action === 'save_requirement') error_message($error); ?>
    <form method="post" action="<?= h($base) ?>#requirement">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_requirement">
        <div class="fields">
            <div class="field full"><label for="requirement-text">Client requirement</label><textarea id="requirement-text" name="requirement" rows="3" maxlength="5000"><?= h($old('save_requirement', 'requirement', $followUp['requirement'] ?? '')) ?></textarea></div>
            <div class="field"><label for="quoted-price">Our quoted price (₹)</label><input id="quoted-price" name="quoted_price" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($old('save_requirement', 'quoted_price', $followUp['quoted_price'] ?? '')) ?>"></div>
            <div class="field"><label for="client-offer">Client's offered price (₹)</label><input id="client-offer" name="client_offer" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($old('save_requirement', 'client_offer', $followUp['client_offer'] ?? '')) ?>"></div>
            <div class="field full"><label for="services-taken">Services taken</label><textarea id="services-taken" name="services_taken" rows="2" maxlength="1000"><?= h($old('save_requirement', 'services_taken', $followUp['services_taken'] ?? implode(', ', $serviceLabels))) ?></textarea></div>
        </div>
        <button class="primary" type="submit">Save requirement</button>
    </form>
</section>

<section class="panel" id="visits">
    <h2>Visits &amp; meetings</h2>
    <?php if ($action === 'save_visit') error_message($error); ?>
    <form method="post" action="<?= h($base . ($editVisit ? '&visit=' . $editVisit['id'] : '') . '#visits') ?>">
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
        <?php if ($editVisit): ?><a class="button secondary" href="<?= h($base) ?>#visits">Cancel</a><?php endif; ?>
    </form>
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
                        <td><a href="<?= h($base) ?>&amp;visit=<?= (int) $visit['id'] ?>#visits">Edit</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">No visits or meetings recorded yet.</p><?php endif; ?>
</section>

<section class="panel" id="payments">
    <div class="panel-heading">
        <h2>Payments</h2>
        <div class="actions">
            <a href="client-reuirement.php?client=<?= $clientId ?>&amp;show=payment-proofs#payment-proofs">Review payment proofs</a>
            <a href="admin-add-client.php?id=<?= $clientId ?>">Edit package amount</a>
        </div>
    </div>
    <?php if ($action === 'save_receipt') error_message($error); ?>
    <div class="money-summary">
        <div class="money-card"><span>Agreed package</span><strong><?= h(rupees_label($client['payment_total'])) ?></strong></div>
        <div class="money-card"><span>Received</span><strong><?= h(rupees_label($client['paid_amount'])) ?></strong></div>
        <div class="money-card highlight"><span>Balance</span><strong><?= h(rupees_label($client['remaining_amount'])) ?></strong></div>
    </div>
    <form method="post" action="<?= h($base . ($editPayment ? '&payment=' . $editPayment['id'] : '') . '#payments') ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_receipt">
        <input type="hidden" name="payment_id" value="<?= h($editPayment['id'] ?? '') ?>">
        <input type="hidden" name="payment_request_key" value="<?= h($old('save_receipt', 'payment_request_key', bin2hex(random_bytes(16)))) ?>">
        <div class="fields">
            <div class="field"><label for="initiated-on">Date payment started</label><input id="initiated-on" type="date" name="initiated_on" value="<?= h($old('save_receipt', 'initiated_on', $editPayment['initiated_on'] ?? '')) ?>"></div>
            <div class="field"><label for="payment-date">Date received *</label><input id="payment-date" type="date" name="payment_date" required value="<?= h($old('save_receipt', 'payment_date', $editPayment['payment_date'] ?? '')) ?>"></div>
            <div class="field"><label for="payment-amount">Amount received (₹) *</label><input id="payment-amount" type="number" name="amount" min="0.01" max="9999999999.99" step="0.01" required value="<?= h($old('save_receipt', 'amount', $editPayment['amount'] ?? '')) ?>"></div>
            <div class="field"><label for="payment-method">Payment method</label><input id="payment-method" name="payment_method" maxlength="80" list="payment-methods" value="<?= h($old('save_receipt', 'payment_method', $editPayment['payment_method'] ?? '')) ?>">
                <datalist id="payment-methods"><option value="UPI"><option value="Bank transfer"><option value="Cash"><option value="Cheque"><option value="Card"></datalist>
            </div>
            <div class="field full"><label for="payment-note">Payment notes</label><textarea id="payment-note" name="payment_note" rows="2" maxlength="500"><?= h($old('save_receipt', 'payment_note', $editPayment['payment_note'] ?? '')) ?></textarea></div>
        </div>
        <button class="primary" type="submit"><?= $editPayment ? 'Save payment changes' : 'Record payment' ?></button>
        <?php if ($editPayment): ?><a class="button secondary" href="<?= h($base) ?>#payments">Cancel</a><?php endif; ?>
    </form>
    <?php if ($payments): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Payment</th><th>Started</th><th>Received</th><th>Amount</th><th>Method</th><th>Notes</th><th>Action</th></tr></thead>
            <tbody>
                <?php foreach ($payments as $index => $payment): ?>
                    <tr>
                        <td><?= h($paymentLabels[$index] ?? 'Payment ' . ($index + 1)) ?></td>
                        <td><?= h($displayDate($payment['initiated_on'])) ?></td><td><?= h($displayDate($payment['payment_date'])) ?></td>
                        <td><?= h(rupees_label($payment['amount'])) ?></td><td><?= h($payment['payment_method'] ?: '—') ?></td><td><?= nl2br(h($payment['payment_note'])) ?></td>
                        <td><a href="<?= h($base) ?>&amp;payment=<?= (int) $payment['id'] ?>#payments">Edit</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">No payments recorded yet.</p><?php endif; ?>
</section>

<section class="panel" id="reviews">
    <h2>Monthly client reviews</h2>
    <?php if ($action === 'save_review') error_message($error); ?>
    <form method="post" action="<?= h($base . '&month=' . $reviewMonth) ?>#reviews">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_review">
        <p class="help">The score and feedback appear in this client's portal. Saving the same month updates that month's review.</p>
        <div class="fields">
            <div class="field"><label for="review-month">Review month *</label><input id="review-month" type="month" name="review_month" required value="<?= h($old('save_review', 'review_month', $reviewMonth)) ?>"></div>
            <div class="field"><label for="review-score">Score given by client (% out of 100) *</label><input id="review-score" type="number" name="score" min="0" max="100" step="0.01" required value="<?= h($old('save_review', 'score', $editReview['score'] ?? '')) ?>"></div>
            <div class="field full"><label for="review-feedback">Client feedback</label><textarea id="review-feedback" name="feedback" rows="2" maxlength="1000"><?= h($old('save_review', 'feedback', $editReview['feedback'] ?? '')) ?></textarea></div>
        </div>
        <button class="primary" type="submit">Save monthly review</button>
    </form>
    <?php if ($reviews): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Month</th><th>Score</th><th>Feedback</th><th>Action</th></tr></thead>
            <tbody>
                <?php foreach ($reviews as $review): ?>
                    <tr>
                        <td><?= h(date('F Y', strtotime($review['review_month']))) ?></td>
                        <td><?= h(rtrim(rtrim($review['score'], '0'), '.')) ?>%</td><td><?= nl2br(h($review['feedback'])) ?></td>
                        <td><a href="<?= h($base) ?>&amp;month=<?= h(substr($review['review_month'], 0, 7)) ?>#reviews">Edit</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">No monthly reviews recorded yet.</p><?php endif; ?>
</section>
<?php page_end(); ?>
