<?php
// Website Details: the type lists shown on the Add client form (Website, App, Software, Branding).
// The Managing Director adds or removes types here; "Other" on the client form also adds a new type.
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/client-services.php';

$user = require_roles(['admin', 'manager']);
$section = $_GET['service'] ?? 'website';
if (!is_string($section) || !isset(CLIENT_TYPE_SERVICES[$section])) $section = 'website';
$url = 'website-details.php?service=' . $section;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $action = $_POST['action'] ?? '';
        if ($action === 'add_type') {
            $name = text_input('name', 100);
            $exists = one('SELECT id FROM client_service_types WHERE service=? AND name=?', [$section, $name]);
            if ($exists) throw new InvalidArgumentException($name . ' is already in the list.');
            $next = count_value('SELECT COALESCE(MAX(sort_order),0)+1 FROM client_service_types WHERE service=? AND sort_order<1000', [$section]);
            query('INSERT INTO client_service_types (service,name,sort_order) VALUES (?,?,?)', [$section, $name, $next]);
            flash($name . ' added to the ' . CLIENT_TYPE_SERVICES[$section] . ' list.');
        } elseif ($action === 'rename_type') {
            $id = positive_id($_POST['id'] ?? null);
            $name = text_input('name', 100);
            if (one('SELECT id FROM client_service_types WHERE service=? AND name=? AND id<>?', [$section, $name, $id])) throw new InvalidArgumentException($name . ' is already in the list.');
            query('UPDATE client_service_types SET name=? WHERE id=? AND service=?', [$name, $id, $section]);
            flash('Type renamed. Clients saved earlier keep the old name.');
        } elseif ($action === 'delete_type') {
            $id = positive_id($_POST['id'] ?? null);
            query('DELETE FROM client_service_types WHERE id=? AND service=?', [$id, $section]);
            flash('Type removed from the list. Clients saved with it are not changed.');
        } else {
            throw new InvalidArgumentException('Invalid action.');
        }
        redirect($url);
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}

$types = rows('SELECT id,name FROM client_service_types WHERE service=? ORDER BY sort_order,name', [$section]);
$label = CLIENT_TYPE_SERVICES[$section];
page_start('Website Details', 'website-details.php');
error_message($error);
?>
<div class="ot-page">
    <header class="ot-head">
        <p class="ot-crumb">Dashboard / Website Details</p>
        <h1 class="ot-title">Website, App, Software &amp; Branding types</h1>
        <p class="ot-sub">These are the choices in the type dropdown on the Add client form. Amount and description are entered on each client. Choosing “Other” on the form and typing a new name also adds it here.</p>
    </header>
    <nav class="inv-tabs" aria-label="Service">
        <?php foreach (CLIENT_TYPE_SERVICES as $key => $tab): ?>
            <a class="inv-tab<?= $section === $key ? ' is-on' : '' ?>" href="website-details.php?service=<?= h($key) ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= h($tab) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="ot-grid pa-grid">
        <section class="ot-card">
            <h2>Add <?= h(strtolower($label)) ?> type</h2>
            <form method="post" action="<?= h($url) ?>" class="ot-form"><?= csrf_field() ?><input type="hidden" name="action" value="add_type">
                <label><span>Type name</span><input name="name" maxlength="100" required placeholder="<?= h(['website' => 'e.g. Hotel booking website', 'mobile_app' => 'e.g. Taxi booking app', 'software' => 'e.g. Restaurant billing software', 'branding' => 'e.g. Menu card design'][$section]) ?>"></label>
                <div class="ot-actions"><button class="ot-gold" type="submit">Add to list</button></div>
            </form>
        </section>
        <section class="ot-card">
            <div class="ot-card-head"><h2><?= h($label) ?> types</h2><span><?= count($types) ?></span></div>
            <?php if (!$types): ?><p class="ot-help">No types yet. Add the first one.</p><?php endif; ?>
            <div class="ot-list">
                <?php foreach ($types as $type): ?>
                    <div class="ot-row is-custom">
                        <form method="post" action="<?= h($url) ?>" class="wd-rename"><?= csrf_field() ?><input type="hidden" name="action" value="rename_type"><input type="hidden" name="id" value="<?= (int) $type['id'] ?>">
                            <input name="name" maxlength="100" required value="<?= h($type['name']) ?>" aria-label="Type name"><button class="ot-dark" type="submit">Save</button>
                        </form>
                        <form method="post" action="<?= h($url) ?>" data-confirm="Remove <?= h($type['name']) ?> from the list?"><?= csrf_field() ?><input type="hidden" name="action" value="delete_type"><input type="hidden" name="id" value="<?= (int) $type['id'] ?>">
                            <button type="submit" class="icon-button danger" title="Remove" aria-label="Remove <?= h($type['name']) ?>"><?= icon('delete') ?></button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>
<?php page_end(); ?>
