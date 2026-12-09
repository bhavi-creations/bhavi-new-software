<?php
// Included by Client Follow-ups after checking Managing Director access.
$formUrl = 'client-follow-ups.php?view=new';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$value = static fn(string $field): string => $isPost && is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
$requestKey = $value('client_create_key');
$validRequestKey = preg_match('/^[a-f0-9]{32}$/D', $requestKey) === 1;
$error = null;

if ($isPost) {
    check_csrf();
    try {
        if (($_POST['action'] ?? '') !== 'add_follow_up_client') throw new InvalidArgumentException('Invalid request.');
        if (!$validRequestKey) throw new InvalidArgumentException('Refresh the form and try saving again.');
        $name = text_input('client_name', 150);
        $contact = optional_text('contact_person', 150);
        $phone = optional_text('phone', 30);
        $requirement = optional_text('requirement', 5000);

        db()->beginTransaction();
        $created = query("INSERT INTO clients (client_name,contact_person,phone,website_url,logo_path,created_by,follow_up_create_key)
            VALUES (?,?,?,'','',?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
            [$name, $contact, $phone, $user['id'], $requestKey])->rowCount() === 1;
        $clientId = (int) db()->lastInsertId();
        if (!$created && !one('SELECT id FROM clients WHERE id=? AND deleted_at IS NULL', [$clientId])) {
            throw new InvalidArgumentException('This client is unavailable. Open a new form to add a client.');
        }
        if ($created && $requirement !== '') {
            query('INSERT INTO client_follow_ups (client_id,requirement) VALUES (?,?)', [$clientId, $requirement]);
        }
        db()->commit();
        flash('Client added. You can continue their follow-up here.');
        redirect('client-follow-ups.php?client='.$clientId);
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = mutation_error($exception);
    }
}

page_start('Client follow-ups', 'client-follow-ups.php');
$renderFollowUpNavigation();
?>
<section class="panel">
    <h2>Add new client</h2>
    <p class="muted">For a business still awaiting confirmation, <a href="client-follow-ups.php?prospect=new">add a prospect</a>.</p>
    <?php error_message($error); ?>
    <form method="post" action="<?= h($formUrl) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_follow_up_client">
        <input type="hidden" name="client_create_key" value="<?= h($validRequestKey ? $requestKey : bin2hex(random_bytes(16))) ?>">
        <div class="fields">
            <div class="field"><label for="follow-up-new-name">Business name *</label><input id="follow-up-new-name" name="client_name" maxlength="150" value="<?= h($value('client_name')) ?>" required></div>
            <div class="field"><label for="follow-up-new-contact">Contact person</label><input id="follow-up-new-contact" name="contact_person" maxlength="150" value="<?= h($value('contact_person')) ?>"></div>
            <div class="field"><label for="follow-up-new-phone">Phone</label><input id="follow-up-new-phone" name="phone" type="tel" maxlength="30" value="<?= h($value('phone')) ?>"></div>
            <div class="field full"><label for="follow-up-new-requirement">Client requirements</label><textarea id="follow-up-new-requirement" name="requirement" rows="3" maxlength="5000"><?= h($value('requirement')) ?></textarea></div>
        </div>
        <div class="actions">
            <button class="primary" type="submit">Save and open follow-up</button>
            <a class="button secondary" href="client-follow-ups.php">Cancel</a>
        </div>
    </form>
</section>
<?php page_end(); ?>
