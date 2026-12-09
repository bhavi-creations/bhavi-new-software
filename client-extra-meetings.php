<?php
require_once __DIR__.'/includes/layout.php';
require_once __DIR__.'/includes/client-extra-meeting-history.php';

$user = require_roles(['admin']);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$error = null;
$clientId = filter_var(($isPost ? $_POST['client_id'] ?? null : $_GET['client'] ?? null), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);

if ($isPost) {
    check_csrf();
    try {
        if (($_POST['action'] ?? '') !== 'add_extra_meeting') throw new InvalidArgumentException('Invalid request.');
        if (!$clientId) throw new InvalidArgumentException('Choose a client.');
        $date = date_input('extra_meeting_date');
        $purpose = text_input('extra_meeting_purpose', 1000);
        $remarks = isset($_POST['extra_meeting_remarks']) ? text_input('extra_meeting_remarks', 1000, false) : '';
        $key = $_POST['extra_meeting_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new InvalidArgumentException('Refresh the extra meeting form and try again.');
        }
        db()->beginTransaction();
        $client = one('SELECT id,user_id FROM clients WHERE id=? AND deleted_at IS NULL FOR UPDATE', [$clientId]);
        if (!$client) throw new InvalidArgumentException('Choose an available client.');
        $saved = one('SELECT meeting_date,purpose,remarks FROM client_extra_meetings WHERE client_id=? AND request_key=?', [$clientId, $key]);
        if ($saved) {
            if ($saved['meeting_date'] !== $date || $saved['purpose'] !== $purpose || $saved['remarks'] !== $remarks) {
                throw new InvalidArgumentException('This meeting form was already submitted. Refresh before adding another meeting.');
            }
        } else {
            query('INSERT INTO client_extra_meetings (client_id,meeting_date,purpose,remarks,request_key,created_by) VALUES (?,?,?,?,?,?)',
                [$clientId, $date, $purpose, $remarks, $key, $user['id']]);
            if ($client['user_id']) {
                query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message) VALUES (?,?,'general',?,?)",
                    [$client['user_id'], $user['id'], 'Extra meeting added', date('j M Y', strtotime($date)).' · '.mb_substr($purpose, 0, 350)]);
            }
        }
        db()->commit();
        flash('Extra meeting saved.');
        redirect('client-extra-meetings.php?client='.$clientId.'#meeting-history');
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = mutation_error($exception);
    }
}

$clientOptions = array_column(rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL ORDER BY client_name,id'), null, 'id');
$selectedClient = $clientOptions[$clientId] ?? null;
if (!$isPost && isset($_GET['client']) && !$selectedClient) fail(404, 'Client not found.');
$draft = static fn(string $key): string => $isPost && is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$requestKey = $draft('extra_meeting_key');
if (!preg_match('/^[a-f0-9]{32}$/D', $requestKey)) $requestKey = bin2hex(random_bytes(16));
page_start('Extra meetings', 'client-extra-meetings.php');
error_message($error);
?>
<section class="panel" id="add-extra-meeting">
    <h2>Add extra meeting</h2>
    <?php if ($clientOptions): ?>
        <form method="post" action="client-extra-meetings.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_extra_meeting">
            <input type="hidden" name="extra_meeting_key" value="<?= h($requestKey) ?>">
            <div class="fields">
                <div class="field"><label for="extra-meeting-client">Client</label><select id="extra-meeting-client" name="client_id" required>
                    <option value="">Choose a client</option><?= options($clientOptions, 'client_name', $clientId) ?>
                </select></div>
                <div class="field"><label for="extra-meeting-date">Meeting date</label><input id="extra-meeting-date" type="date" name="extra_meeting_date" value="<?= h($draft('extra_meeting_date')) ?>" required></div>
                <div class="field full"><label for="extra-meeting-purpose">Meeting purpose</label><textarea id="extra-meeting-purpose" name="extra_meeting_purpose" rows="2" maxlength="1000" required><?= h($draft('extra_meeting_purpose')) ?></textarea></div>
                <div class="field full"><label for="extra-meeting-remarks">Internal remarks</label><textarea id="extra-meeting-remarks" name="extra_meeting_remarks" rows="3" maxlength="1000"><?= h($draft('extra_meeting_remarks')) ?></textarea></div>
            </div>
            <p class="help">The client can see the meeting date and purpose.</p>
            <button class="primary" type="submit">Save extra meeting</button>
        </form>
    <?php else: ?>
        <p><a href="admin-add-client.php">Add a client</a> to record an extra meeting.</p>
    <?php endif; ?>
</section>
<?php if ($selectedClient): ?>
    <section class="panel" id="meeting-history">
        <div class="panel-heading">
            <h2>Extra meetings · <?= h($selectedClient['client_name']) ?></h2>
            <a href="client-profile.php?id=<?= $clientId ?>#meeting-details">Client meeting details</a>
        </div>
        <?php extra_meeting_history($clientId, true); ?>
    </section>
<?php endif; page_end(); ?>
