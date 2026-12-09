<?php
// Included by the Managing Director's Client follow-ups page.
$prospectsUrl = 'client-follow-ups.php';
$selection = $_GET['prospect'] ?? '';
$adding = $selection === 'new';
$prospectId = filter_var($selection, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$prospect = $prospectId ? one('SELECT * FROM client_prospects WHERE id=?', [$prospectId]) : null;
if ($selection !== '' && !$adding && !$prospect) fail(404, 'Prospect not found.');
$prospectUrl = $prospectsUrl . ($selection !== '' ? '?prospect='.($adding ? 'new' : $prospectId) : '');
$statuses = ['pending'=>'Pending', 'on_hold'=>'On hold', 'not_proceeding'=>'Not proceeding'];
$statusLabels = $statuses + ['confirmed'=>'Confirmed'];
$statusClasses = ['pending'=>'lead', 'on_hold'=>'on_hold', 'not_proceeding'=>'inactive', 'confirmed'=>'active'];
$action = '';
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save_prospect' && ($adding || $prospect)) {
            $name = text_input('business_name', 150);
            $status = text_input('status', 20);
            if (!isset($statuses[$status])) throw new InvalidArgumentException('Choose a prospect status.');
            $price = optional_text('quoted_price', 13);
            $values = [
                $name, optional_text('contact_person', 150), optional_text('phone', 30), optional_date('visited_on'),
                optional_date('next_follow_up_on'), $status, optional_text('requirements', 5000),
                $price === '' ? null : decimal_money(money_cents($price)), optional_text('notes', 1000),
            ];
            if ($adding) {
                $requestKey = $_POST['prospect_request_key'] ?? '';
                if (!is_string($requestKey) || !preg_match('/^[a-f0-9]{32}$/D', $requestKey)) {
                    throw new InvalidArgumentException('Refresh the prospect form and try again.');
                }
                query('INSERT INTO client_prospects (business_name,contact_person,phone,visited_on,next_follow_up_on,status,requirements,quoted_price,notes,created_by,request_key)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [...$values, $user['id'], $requestKey]);
                $prospectId = (int) db()->lastInsertId();
            } else {
                $changed = query("UPDATE client_prospects SET business_name=?,contact_person=?,phone=?,visited_on=?,next_follow_up_on=?,status=?,requirements=?,quoted_price=?,notes=?
                    WHERE id=? AND status<>'confirmed'", [...$values, $prospectId])->rowCount();
                if (!$changed && !one("SELECT id FROM client_prospects WHERE id=? AND status<>'confirmed'", [$prospectId])) {
                    throw new InvalidArgumentException('This prospect has already been confirmed.');
                }
            }
            flash('Prospect saved.');
            redirect($prospectsUrl.'?prospect='.$prospectId);
        }
        if ($action === 'confirm_prospect' && $prospect) {
            db()->beginTransaction();
            $saved = one('SELECT * FROM client_prospects WHERE id=? FOR UPDATE', [$prospectId]);
            if (!$saved) throw new InvalidArgumentException('This prospect is no longer available.');
            if ($saved['status'] === 'confirmed') {
                $confirmedId = $saved['client_id'];
                if (!$confirmedId || !one('SELECT id FROM clients WHERE id=? AND deleted_at IS NULL', [$confirmedId])) {
                    throw new InvalidArgumentException('The confirmed client record is unavailable.');
                }
            } else {
                query("INSERT INTO clients (client_name,contact_person,phone,team_notes,website_url,logo_path,created_by)
                    VALUES (?,?,?,?,'','',?)", [$saved['business_name'], $saved['contact_person'], $saved['phone'], $saved['notes'], $user['id']]);
                $confirmedId = (int) db()->lastInsertId();
                if ($saved['requirements'] !== '' || $saved['quoted_price'] !== null) {
                    query('INSERT INTO client_follow_ups (client_id,requirement,quoted_price) VALUES (?,?,?)',
                        [$confirmedId, $saved['requirements'], $saved['quoted_price']]);
                }
                if ($saved['visited_on']) {
                    query('INSERT INTO client_visits (client_id,visited_on,initial_visit,note,request_key) VALUES (?,?,1,?,?)',
                        [$confirmedId, $saved['visited_on'], $saved['notes'], $saved['request_key']]);
                }
                query("UPDATE client_prospects SET status='confirmed',client_id=? WHERE id=?", [$confirmedId, $prospectId]);
            }
            db()->commit();
            flash('Prospect confirmed and added to Projects & Clients.');
            redirect($prospectsUrl.'?client='.$confirmedId);
        }
        throw new InvalidArgumentException('Choose a valid prospect action.');
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = mutation_error($exception);
        if ($prospectId && $prospect) $prospect = one('SELECT * FROM client_prospects WHERE id=?', [$prospectId]);
    }
}

$dateLabel = static fn(?string $date): string => $date ? date('d M Y', strtotime($date)) : '—';
$today = today();
page_start('Client follow-ups', 'client-follow-ups.php');
$renderFollowUpNavigation();
error_message($error);

if (!$adding && !$prospect):
    $prospects = rows("SELECT id,business_name,contact_person,phone,visited_on,next_follow_up_on,status FROM client_prospects
        ORDER BY (status IN ('confirmed','not_proceeding')),next_follow_up_on IS NULL,next_follow_up_on,updated_at DESC,id DESC");
?>
<section class="panel">
    <div class="panel-heading">
        <h2>Prospect follow-ups</h2>
        <a class="button" href="client-follow-ups.php?prospect=new">+ Add prospect</a>
    </div>
    <?php if ($prospects): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Prospect</th><th>Contact</th><th>Visit date</th><th>Next follow-up</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($prospects as $item): ?>
                    <tr>
                        <td><a href="client-follow-ups.php?prospect=<?= (int) $item['id'] ?>"><?= h($item['business_name']) ?></a></td>
                        <td><?= h(implode(' · ', array_filter([$item['contact_person'], $item['phone']], static fn($part) => $part !== '')) ?: '—') ?></td>
                        <td><?= h($dateLabel($item['visited_on'])) ?></td>
                        <td>
                            <?= h($dateLabel($item['next_follow_up_on'])) ?>
                            <?php if (in_array($item['status'], ['pending','on_hold'], true) && $item['next_follow_up_on'] && $item['next_follow_up_on'] <= $today): ?>
                                <span class="badge client-status is-on_hold"><?= $item['next_follow_up_on'] === $today ? 'Due today' : 'Overdue' ?></span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge client-status is-<?= h($statusClasses[$item['status']]) ?>"><?= h($statusLabels[$item['status']]) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">No prospects added yet.</p><?php endif; ?>
</section>
<?php else:
    $isConfirmed = ($prospect['status'] ?? '') === 'confirmed';
    $value = static fn(string $key, $default = ''): string => $action === 'save_prospect' && is_string($_POST[$key] ?? null)
        ? $_POST[$key] : (string) ($prospect[$key] ?? $default);
?>
<div class="toolbar"><a class="button secondary" href="client-follow-ups.php?view=prospects">Back to prospects</a></div>
<section class="panel">
    <div class="panel-heading">
        <h2><?= $adding ? 'Add prospect' : h($prospect['business_name']) ?></h2>
        <?php if ($prospect): ?><span class="badge client-status is-<?= h($statusClasses[$prospect['status']]) ?>"><?= h($statusLabels[$prospect['status']]) ?></span><?php endif; ?>
    </div>
    <?php if ($prospect): ?>
        <dl class="details-list">
            <dt>Contact person</dt><dd><?= h($prospect['contact_person'] ?: '—') ?></dd>
            <dt>Phone</dt><dd><?= h($prospect['phone'] ?: '—') ?></dd>
            <dt>Visit date</dt><dd><?= h($dateLabel($prospect['visited_on'])) ?></dd>
            <dt>Next follow-up</dt><dd><?= h($dateLabel($prospect['next_follow_up_on'])) ?></dd>
            <dt>Requirements discussed</dt><dd><?= h($prospect['requirements'] ?: '—') ?></dd>
            <dt>Quoted price</dt><dd><?= $prospect['quoted_price'] !== null ? h(rupees_label($prospect['quoted_price'])) : '—' ?></dd>
            <dt>Discussion notes</dt><dd><?= h($prospect['notes'] ?: '—') ?></dd>
        </dl>
    <?php endif; ?>

    <?php if (!$isConfirmed): ?>
        <?php if ($prospect): ?>
            <details class="simple-details"<?= $error && $action === 'save_prospect' ? ' open' : '' ?>>
                <summary>Edit prospect</summary>
        <?php endif; ?>
        <form method="post" action="<?= h($prospectUrl) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_prospect">
            <?php if ($adding):
                $requestKey = $value('prospect_request_key');
                if (!preg_match('/^[a-f0-9]{32}$/D', $requestKey)) $requestKey = bin2hex(random_bytes(16));
            ?>
                <input type="hidden" name="prospect_request_key" value="<?= h($requestKey) ?>">
            <?php endif; ?>
            <div class="fields">
                <div class="field"><label for="prospect-business">Business name *</label><input id="prospect-business" name="business_name" maxlength="150" required value="<?= h($value('business_name')) ?>"></div>
                <div class="field"><label for="prospect-status">Status</label><select id="prospect-status" name="status">
                    <?php foreach ($statuses as $key=>$label): ?><option value="<?= h($key) ?>"<?= $value('status', 'pending') === $key ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                </select></div>
                <div class="field"><label for="prospect-contact">Contact person</label><input id="prospect-contact" name="contact_person" maxlength="150" value="<?= h($value('contact_person')) ?>"></div>
                <div class="field"><label for="prospect-phone">Phone</label><input id="prospect-phone" name="phone" type="tel" maxlength="30" value="<?= h($value('phone')) ?>"></div>
                <div class="field"><label for="prospect-visit">Visit date</label><input id="prospect-visit" name="visited_on" type="date" value="<?= h($value('visited_on')) ?>"></div>
                <div class="field"><label for="prospect-next">Next follow-up</label><input id="prospect-next" name="next_follow_up_on" type="date" value="<?= h($value('next_follow_up_on')) ?>"></div>
                <div class="field"><label for="prospect-price">Quoted price (₹)</label><input id="prospect-price" name="quoted_price" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($value('quoted_price')) ?>"></div>
                <div class="field full"><label for="prospect-requirements">Requirements discussed</label><textarea id="prospect-requirements" name="requirements" rows="3" maxlength="5000"><?= h($value('requirements')) ?></textarea></div>
                <div class="field full"><label for="prospect-notes">Discussion notes</label><textarea id="prospect-notes" name="notes" rows="2" maxlength="1000"><?= h($value('notes')) ?></textarea></div>
            </div>
            <button class="primary" type="submit">Save prospect</button>
        </form>
        <?php if ($prospect): ?></details><?php endif; ?>
    <?php endif; ?>
</section>
<?php if ($prospect && !$isConfirmed): ?>
    <section class="panel">
        <form method="post" action="<?= h($prospectUrl) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="confirm_prospect">
            <button class="primary" type="submit">Confirm as client</button>
        </form>
    </section>
<?php elseif ($isConfirmed && $prospect['client_id'] && one('SELECT id FROM clients WHERE id=? AND deleted_at IS NULL', [$prospect['client_id']])): ?>
    <div class="toolbar"><a class="button" href="client-follow-ups.php?client=<?= (int) $prospect['client_id'] ?>">Open client follow-up</a></div>
<?php endif; ?>
<?php endif; page_end(); ?>
