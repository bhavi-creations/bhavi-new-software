<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/client-intake.php';
$user = require_roles(['admin']);
$error = null;
$sources = CLIENT_FOLLOW_UP_LEAD_SOURCES;
$clientList = array_column(rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL ORDER BY client_name,id'), null, 'id');
$marketingTeam = array_column(client_marketing_team(), null, 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'delete_reference') {
            query('DELETE FROM client_references WHERE id=?', [positive_id($_POST['id'] ?? null)]);
            flash('Reference deleted.');
            redirect('references.php');
        }
        if ($action !== 'save_reference') throw new InvalidArgumentException('Invalid request.');
        $source = $_POST['source'] ?? '';
        if (!is_string($source) || !isset($sources[$source])) throw new InvalidArgumentException('Choose a reference source.');
        $referrerClient = $referrerEmployee = null;
        $referrerName = $sources[$source];
        if ($source === 'client') {
            $referrerClient = positive_id($_POST['referrer_client_id'] ?? null);
            if (!isset($clientList[$referrerClient])) throw new InvalidArgumentException('Choose an existing client.');
            $referrerName = $clientList[$referrerClient]['client_name'];
        } elseif ($source === 'marketing') {
            $referrerEmployee = positive_id($_POST['referrer_employee_id'] ?? null);
            if (!isset($marketingTeam[$referrerEmployee])) throw new InvalidArgumentException('Choose an active marketing employee.');
            $referrerName = $marketingTeam[$referrerEmployee]['full_name'];
        } elseif (in_array($source, ['walk_in','reference'], true)) {
            $referrerName = text_input('referrer_name', 150);
        }
        $clientName = text_input('client_name', 150);
        $phone = text_input('client_phone', 20);
        if (!preg_match('/^\+?[0-9 ()-]{6,20}$/', $phone)) throw new InvalidArgumentException('Enter a valid client number (digits only, e.g. 9876543210).');
        query('INSERT INTO client_references (source,referrer_client_id,referrer_employee_id,referrer_name,client_name,client_phone,note,created_by) VALUES (?,?,?,?,?,?,?,?)',
            [$source, $referrerClient, $referrerEmployee, $referrerName, $clientName, $phone, optional_text('note', 500), $user['id']]);
        flash('Reference saved: ' . $clientName . ' (referred by ' . $referrerName . ').');
        redirect('references.php');
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}

$references = rows('SELECT r.*,c.client_name AS referrer_client,u.full_name AS referrer_employee FROM client_references r
    LEFT JOIN clients c ON c.id=r.referrer_client_id LEFT JOIN users u ON u.id=r.referrer_employee_id
    ORDER BY r.created_at DESC,r.id DESC');
$old = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$picked = $old('source');

page_start('References', 'references.php');
error_message($error);
?>
<div class="ot-page">
    <header class="ot-head">
        <p class="ot-crumb">Dashboard / References</p>
        <h1 class="ot-title">References</h1>
        <p class="ot-sub">Record how a new client found us.</p>
    </header>

    <div class="ot-grid rf-grid">
        <section class="ot-card">
            <h2>Add reference</h2>
            <form method="post" class="ot-form" data-ref-form><?= csrf_field() ?><input type="hidden" name="action" value="save_reference">
                <label><span>Reference source *</span><select name="source" required>
                    <option value="">Choose a source</option>
                    <?php foreach ($sources as $key => $label): ?><option value="<?= h($key) ?>" <?= $picked === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                </select></label>
                <label data-ref-source="client"<?= $picked === 'client' ? '' : ' hidden' ?>><span>Referring client *</span><select name="referrer_client_id">
                    <option value="">Choose a client</option><?= options($clientList, 'client_name', $old('referrer_client_id')) ?>
                </select></label>
                <label data-ref-source="marketing"<?= $picked === 'marketing' ? '' : ' hidden' ?>><span>Marketing employee *</span><select name="referrer_employee_id">
                    <option value=""><?= $marketingTeam ? 'Choose an employee' : 'No active marketing employees' ?></option><?= options($marketingTeam, 'full_name', $old('referrer_employee_id')) ?>
                </select></label>
                <label data-ref-source="walk_in"<?= $picked === 'walk_in' ? '' : ' hidden' ?>><span>Walk-in name *</span><input name="referrer_name" maxlength="150" value="<?= h($old('referrer_name')) ?>"<?= $picked === 'walk_in' ? '' : ' disabled' ?>></label>
                <label data-ref-source="reference"<?= $picked === 'reference' ? '' : ' hidden' ?>><span>Reference name *</span><input name="referrer_name" maxlength="150" value="<?= h($old('referrer_name')) ?>"<?= $picked === 'reference' ? '' : ' disabled' ?>></label>
                <p class="rf-divider">New client details</p>
                <label><span>Client name *</span><input name="client_name" maxlength="150" required value="<?= h($old('client_name')) ?>" placeholder="e.g. Sri Lakshmi Jewellers"></label>
                <label><span>Client number *</span><input name="client_phone" maxlength="20" required inputmode="tel" value="<?= h($old('client_phone')) ?>" placeholder="e.g. 9876543210"></label>
                <label><span>Note <small>(optional)</small></span><input name="note" maxlength="500" value="<?= h($old('note')) ?>" placeholder="e.g. Needs website + social media"></label>
                <div class="ot-actions"><button class="ot-gold" type="submit">Save reference</button></div>
            </form>
        </section>

        <section class="ot-card">
            <div class="ot-card-head"><h2>Saved references</h2><span><?= count($references) ?></span></div>
            <?php if (!$references): ?><p class="ot-help">No references yet.</p><?php else: ?>
            <div class="table-scroll"><table class="rf-table"><thead><tr><th>Client</th><th>Number</th><th>Referred by</th><th>Date</th><th></th></tr></thead><tbody>
                <?php foreach ($references as $r): $source = $r['source'] ?? ($r['referrer_client_id'] !== null ? 'client' : 'other'); ?>
                    <tr>
                        <td><?php if ($r['new_client_id']): ?><a href="admin-add-client.php?id=<?= (int) $r['new_client_id'] ?>#client-intake"><?= h($r['client_name']) ?></a><?php else: ?><strong><?= h($r['client_name']) ?></strong><?php endif; ?><?php if ($r['note'] !== ''): ?><br><small class="muted"><?= h($r['note']) ?></small><?php endif; ?></td>
                        <td><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', $r['client_phone'])) ?>"><?= h($r['client_phone']) ?></a></td>
                        <td><?php if ($r['source'] === null || in_array($source,['client','marketing','walk_in','reference'],true)): ?><?= h($r['referrer_client'] ?? $r['referrer_employee'] ?? $r['referrer_name']) ?><br><?php endif; ?><span class="rf-tag<?= $source === 'client' ? ' is-client' : '' ?>"><?= h(CLIENT_LEAD_SOURCES[$source] ?? 'Other') ?></span></td>
                        <td><?= h(date('d M Y', strtotime($r['created_at']))) ?></td>
                        <td><form method="post" data-confirm="Delete this reference?"><?= csrf_field() ?><input type="hidden" name="action" value="delete_reference"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button type="submit" class="icon-button danger" title="Delete" aria-label="Delete"><?= icon('delete') ?></button></form></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </section>
    </div>
</div>
<script>
(() => {
    const form = document.querySelector('[data-ref-form]');
    const source = form.elements.source;
    const fields = form.querySelectorAll('[data-ref-source]');
    const sync = () => fields.forEach(field => {
        const active = field.dataset.refSource === source.value;
        const input = field.querySelector('input, select');
        field.hidden = !active;
        input.disabled = !active;
        input.required = active;
    });
    source.addEventListener('change', sync);
    sync();
})();
</script>
<?php page_end(); ?>
