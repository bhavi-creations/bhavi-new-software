<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__.'/finance.php';
require_once __DIR__.'/client-services.php';
$user = require_roles();
$ongoingWorkOnly = $ongoingWorkOnly ?? false;
$canManageProjects = $user['role'] === 'admin' && empty($user['real_role']);
if ($ongoingWorkOnly && !$canManageProjects) fail(403, 'Only the Managing Director can open Ongoing Work.');
if ($user['role']==='employee' && in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) {
    require dirname(__DIR__).'/employee-client-details.php';
    exit;
}
$error = null;
$projectPage = $ongoingWorkOnly ? 'ongoing-work.php' : 'add-client.php';
$projectSelection = $_GET['project_client'] ?? null;
if ($canManageProjects && $_SERVER['REQUEST_METHOD'] === 'GET' && $projectSelection === 'none') {
    redirect($projectPage.'#ongoing-project');
}
$projectClientId = filter_var($projectSelection, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$projectDraft = null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_roles(['admin','manager']); check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save_ongoing_project' && !$canManageProjects) fail(403, 'Only the Managing Director can update ongoing projects.');
    try {
        if ($action === 'save_ongoing_project') {
            $projectClientId = positive_id($_POST['project_client'] ?? null);
            $projectDraft = is_string($_POST['ongoing_project'] ?? null) ? $_POST['ongoing_project'] : '';
            $project = text_input('ongoing_project', 5000, false);
            $changed = query('UPDATE clients SET ongoing_project=? WHERE id=? AND is_active=1 AND deleted_at IS NULL',
                [$project === '' ? null : $project, $projectClientId])->rowCount();
            if (!$changed && !one('SELECT id FROM clients WHERE id=? AND is_active=1 AND deleted_at IS NULL', [$projectClientId])) {
                throw new InvalidArgumentException('Choose an active client.');
            }
            flash('Ongoing work saved.');
            redirect($projectPage.'?project_client='.$projectClientId.'#ongoing-project');
        }
        if ($action !== 'delete_client' || $ongoingWorkOnly) { throw new InvalidArgumentException('Invalid action.'); }
        $id=positive_id($_POST['id'] ?? null);
        query('UPDATE clients SET deleted_at=NOW(),is_active=0 WHERE id=? AND deleted_at IS NULL',[$id]);
        flash('Client deleted.'); redirect('add-client.php');
    } catch (Throwable $e) { $error=mutation_error($e); }
}
$clients=clients();
$projectClient = $canManageProjects && $projectClientId ? (array_column($clients, null, 'id')[$projectClientId] ?? null) : null;
if ($canManageProjects && isset($_GET['project_client']) && !$projectClient) $error ??= 'Choose an active client.';
page_start($ongoingWorkOnly ? 'Ongoing Work' : 'Projects & Clients', $projectPage, !$canManageProjects);
if (!$projectClient) error_message($error);
if ($canManageProjects):
?>
<section class="panel" id="ongoing-project" aria-labelledby="ongoing-work-heading">
    <?php if ($ongoingWorkOnly): ?>
        <h1 id="ongoing-work-heading">Ongoing Work</h1>
    <?php else: ?>
        <h2 id="ongoing-work-heading">Ongoing Work</h2>
    <?php endif; ?>
    <div class="client-project-controls">
        <form class="client-project-picker" method="get" action="<?= h($projectPage) ?>#ongoing-project">
            <div class="field">
                <label for="ongoing-client">Client</label>
                <select id="ongoing-client" name="project_client" required <?= $clients ? '' : 'disabled' ?>>
                    <option value="" disabled <?= $projectClient ? '' : 'selected' ?>><?= $clients ? 'Select client' : 'No active clients' ?></option>
                    <option value="none">No client</option>
                    <?php foreach ($clients as $client): ?>
                        <option value="<?= (int) $client['id'] ?>" <?= (int) $client['id'] === $projectClientId ? 'selected' : '' ?>
                            data-project="<?= h(client_package_name($client)) ?>"
                            data-work="<?= h($client['ongoing_project']) ?>"
                            data-phone="<?= h($client['phone']) ?>"
                            data-whatsapp="<?= h($client['whatsapp']) ?>"><?= h($client['client_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="primary" type="submit" <?= $clients ? '' : 'disabled' ?>>Open work</button>
        </form>
        <div class="field">
            <label for="ongoing-client-search">Search clients</label>
            <input id="ongoing-client-search" type="search" placeholder="Client name, project or phone number" autocomplete="off"
                aria-controls="ongoing-client-results" <?= $clients ? '' : 'disabled' ?>>
        </div>
    </div>
    <p id="ongoing-client-status" class="muted" role="status" hidden></p>
    <ul id="ongoing-client-results" class="client-project-results" aria-label="Matching clients" hidden></ul>
    <?php if ($projectClient):
        $currentWork = (string) $projectClient['ongoing_project'];
        $editOpen = $currentWork === '' || $error !== null || ($_GET['edit_work'] ?? '') === '1';
    ?>
        <div class="client-project-editor">
            <h3><?= h($projectClient['client_name']) ?></h3>
            <?php if ($currentWork !== ''): ?>
                <p class="client-project-text" id="current-ongoing-work"><?= h($currentWork) ?></p>
            <?php endif; ?>
            <?php error_message($error); ?>
            <details class="simple-details"<?= $editOpen ? ' open' : '' ?>>
                <summary><?= $currentWork === '' ? 'Add ongoing work' : 'Edit ongoing work' ?></summary>
                <form method="post" action="<?= h($projectPage) ?>?project_client=<?= (int) $projectClient['id'] ?>#ongoing-project">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_ongoing_project">
                    <input type="hidden" name="project_client" value="<?= (int) $projectClient['id'] ?>">
                    <div class="field">
                        <label for="ongoing-project-text">Work in progress</label>
                        <textarea id="ongoing-project-text" name="ongoing_project" rows="4" maxlength="5000" aria-describedby="ongoing-project-visibility"><?= h($projectDraft ?? $currentWork) ?></textarea>
                        <p class="help" id="ongoing-project-visibility">The client can see this update in Project details.</p>
                    </div>
                    <button class="primary" type="submit">Save ongoing work</button>
                </form>
            </details>
        </div>
    <?php elseif ($ongoingWorkOnly):
        $savedWork = array_filter($clients, static fn(array $client): bool => (string) $client['ongoing_project'] !== '');
    ?>
        <div class="client-project-saved">
            <h3>Saved work</h3>
            <div class="table-scroll"><table>
                <thead><tr><th>Client</th><th>Work in progress</th></tr></thead>
                <tbody>
                    <?php if (!$savedWork) empty_row(2, 'No ongoing work saved yet.'); ?>
                    <?php foreach ($savedWork as $client): ?>
                        <tr>
                            <td><a href="<?= h($projectPage) ?>?project_client=<?= (int) $client['id'] ?>#ongoing-project"><?= h($client['client_name']) ?></a></td>
                            <td class="wrap"><p class="client-project-text"><?= h($client['ongoing_project']) ?></p></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    <?php endif; ?>
</section>
<script>
(() => {
    const search = document.getElementById('ongoing-client-search');
    const select = document.getElementById('ongoing-client');
    const results = document.getElementById('ongoing-client-results');
    const status = document.getElementById('ongoing-client-status');
    const digitsOnly = value => value.replace(/\D/g, '');
    const normalize = value => value.trim().toLocaleLowerCase().replace(/\s+/g, ' ');
    const clients = Array.from(select.querySelectorAll('option[data-project]')).map(option => ({
        id: option.value,
        name: option.textContent,
        project: option.dataset.project,
        text: [option.textContent, option.dataset.project, option.dataset.work].map(normalize),
        numbers: [option.dataset.phone, option.dataset.whatsapp].map(digitsOnly)
    }));

    function showMatches() {
        const query = normalize(search.value);
        const number = /^[\d+().\s-]+$/.test(query) ? digitsOnly(query) : '';
        const matches = document.createDocumentFragment();
        if (query) {
            for (const client of clients) {
                if (!client.text.some(value => value.includes(query)) &&
                    !(number && client.numbers.some(value => value.includes(number)))) continue;

                const item = document.createElement('li');
                const link = document.createElement('a');
                const url = new URL(select.form.action);
                url.searchParams.set('project_client', client.id);
                link.href = url.href;
                link.textContent = client.project ? client.name + ' · ' + client.project : client.name;
                item.append(link);
                matches.append(item);
            }
        }
        const count = matches.childElementCount;
        results.replaceChildren(matches);
        results.hidden = count === 0;
        status.hidden = query === '';
        status.textContent = count ? count + (count === 1 ? ' matching client' : ' matching clients') : 'No clients match your search.';
    }

    select.addEventListener('change', () => {
        if (select.value) select.form.requestSubmit();
    });
    window.addEventListener('pageshow', () => select.form.reset());

    // Open client links once so refreshing starts at the default view.
    const pageUrl = new URL(window.location.href);
    if (pageUrl.searchParams.has(select.name)) {
        pageUrl.searchParams.delete(select.name);
        pageUrl.searchParams.delete('edit_work');
        window.history.replaceState(window.history.state, '', pageUrl);
    }

    search.addEventListener('input', showMatches);
    showMatches();
})();
</script>
<?php endif;
if ($ongoingWorkOnly) {
    page_end();
    return;
}
$brandAssets=rows("SELECT a.*,c.client_name FROM brand_assets a JOIN clients c ON c.id=a.client_id WHERE c.deleted_at IS NULL AND c.is_active=1 AND a.asset_type NOT IN ('intro','outro') ORDER BY c.client_name,a.asset_type,a.title");
?>
<?php if ($canManageProjects): ?><div class="page-heading"><h1>Projects &amp; Clients</h1></div><?php endif; ?>
<div class="toolbar">
    <p class="muted">Client details are shared with your team.</p>
</div>
<section class="panel">
    <div class="client-list-controls">
        <div class="field">
            <label for="client-list-client">Client</label>
            <select id="client-list-client" aria-controls="clientTable">
                <option value="">All clients</option>
                <?php foreach ($clients as $client): ?>
                    <option value="<?= (int) $client['id'] ?>" data-status="<?= h(client_status_info($client)[0]) ?>"><?= h($client['client_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="client-list-status">Status</label>
            <select id="client-list-status" aria-controls="clientTable">
                <?php foreach (CLIENT_STATUSES as $key=>$label): ?>
                    <option value="<?= h($key) ?>"<?= $key === 'active' ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
                <option value="">All statuses</option>
            </select>
        </div>
        <?php if (is_staff()): ?><a class="button" href="admin-add-client.php">+ Add client</a><?php endif; ?>
        <span class="muted" id="client-list-count" role="status"></span>
    </div>
    <div class="table-scroll client-table-scroll">
        <table id="clientTable">
            <thead><tr>
                <th>Logo</th><th>Client name</th><th>Category</th><th>Status</th>
                <?php if (is_staff()): ?>
                    <th>Ongoing Work</th><th>Billing</th>
                <?php endif; ?>
                <th>Actions</th>
            </tr></thead>
            <tbody>
                <?php if (!$clients) empty_row(is_staff() ? 7 : 5); foreach ($clients as $client):
                    $clientId = (int) $client['id'];
                    $ongoingProject = (string) $client['ongoing_project'];
                    [$clStatusKey,$clStatusLabel] = client_status_info($client);
                ?>
                <tr data-client-id="<?= $clientId ?>" data-status="<?= h($clStatusKey) ?>">
                    <td><?php if ($client['logo_path']): ?><img class="client-logo" src="client-logo.php?id=<?= $clientId ?>" alt="<?= h($client['client_name']) ?> logo"><?php else: ?>—<?php endif; ?></td>
                    <td class="cl-list-name"><strong><?= h($client['client_name']) ?></strong><?php if ($client['website_url']): ?><a href="<?= h($client['website_url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($client['website_url']) ?></a><?php endif; ?><?php if (client_package_name($client) !== '' && is_staff()): ?><small><?= h($client['package']) ?></small><?php endif; ?></td>
                    <td><span class="cs-chips cl-list-cats"><?php foreach (client_categories($client) as $categoryKey): ?><span><?= h(CLIENT_CATEGORIES[$categoryKey]) ?></span><?php endforeach; ?></span></td>
                    <td><span class="badge client-status is-<?= h($clStatusKey) ?>"><?= h($clStatusLabel) ?></span><?php if (is_staff() && !empty($client['status_remark'])): ?><small class="cl-list-remark"><?= h($client['status_remark']) ?></small><?php endif; ?></td>
                    <?php if (is_staff()): ?>
                        <td>
                            <?php if ($ongoingProject !== ''): ?>
                                <div class="client-project-preview"><?= h($ongoingProject) ?></div>
                            <?php elseif (!$canManageProjects): ?>—<?php endif; ?>
                            <?php if ($canManageProjects): ?>
                                <a href="add-client.php?project_client=<?= $clientId ?><?= $ongoingProject === '' ? '' : '&amp;edit_work=1' ?>#ongoing-project" aria-label="<?= $ongoingProject === '' ? 'Add work for ' : 'Edit work for ' ?><?= h($client['client_name']) ?>"><?= $ongoingProject === '' ? '+ Add work' : 'Edit work' ?></a>
                            <?php endif; ?>
                        </td>
                        <td><dl class="cl-list-billing"><dt>Total</dt><dd><?= h(rupees_label($client['payment_total'])) ?></dd><dt>Paid</dt><dd><?= h(rupees_label($client['paid_amount'])) ?></dd><dt>Remaining</dt><dd class="is-due"><?= h(rupees_label($client['remaining_amount'])) ?></dd></dl></td>
                    <?php endif; ?>
                    <td><div class="actions">
                        <a class="button secondary" href="client-profile.php?id=<?= $clientId ?>">Profile</a>
                        <?php detail_button('client-'.$clientId); ?>
                        <?php if (is_staff()): ?>
                            <a class="icon-button" href="admin-add-client.php?id=<?= $clientId ?>" title="Edit client" aria-label="Edit client"><?= icon('edit') ?></a>
                            <?php delete_button($clientId, 'delete_client', 'Delete this client?'); ?>
                        <?php endif; ?>
                    </div></td>
                </tr>
                <?php endforeach; ?>
                <tr class="client-no-match" hidden><td colspan="<?= is_staff() ? 7 : 5 ?>" class="empty">No clients match the selected filters.</td></tr>
            </tbody>
        </table>
    </div>
</section>
<script>
(() => {
    const client = document.getElementById('client-list-client');
    const status = document.getElementById('client-list-status');
    const table = document.getElementById('clientTable');
    const count = document.getElementById('client-list-count');
    const noMatch = table.querySelector('.client-no-match');
    const rows = table.tBodies[0].querySelectorAll('[data-client-id]');
    const selectedClientStatus = () => client.selectedOptions[0]?.dataset.status;

    function filterClients() {
        let visible = 0;
        rows.forEach(row => {
            const matches = (!client.value || row.dataset.clientId === client.value) &&
                (!status.value || row.dataset.status === status.value);
            row.hidden = !matches;
            if (matches) visible++;
        });
        noMatch.hidden = visible > 0 || !rows.length;
        count.textContent = rows.length ? visible + (visible === 1 ? ' client' : ' clients') : '';
    }

    client.addEventListener('change', () => {
        const pickedStatus = selectedClientStatus();
        if (status.value && pickedStatus) status.value = pickedStatus;
        filterClients();
    });
    status.addEventListener('change', () => {
        if (status.value && client.value && selectedClientStatus() !== status.value) client.value = '';
        filterClients();
    });
    filterClients();
})();
</script>
<?php foreach ($clients as $client) {
    $fields=['Client name'=>$client['client_name'],'Client type'=>ucfirst($client['client_type']),'Status'=>client_status_info($client)[1],'Project age'=>project_age($client['starting_date']),'Phone'=>$client['phone'],'Starting date'=>$client['starting_date'],'Ending date'=>$client['ending_date'],'Website'=>$client['website_url'],'Domain name'=>$client['domain_name']??'','Domain provider'=>$client['domain_provider']??'','Domain is with'=>['client'=>'Client','us'=>'Us (Bhavi Creations)'][$client['domain_owner']??'']??'','Domain username'=>$client['domain_username']??'','Domain password'=>is_staff()?(credential_decrypt($client['domain_password_cipher']??null)?:'Not set'):'','Domain expiry'=>$client['domain_expiry']??'','Google Business Profile URL'=>$client['gmb_url'],'GMB username'=>$client['gmb_username']??'','GMB password'=>is_staff()?(credential_decrypt($client['gmb_password_cipher']??null)?:'Not set'):'','GMB access granted'=>!empty($client['gmb_access_granted'])?'Yes':'No','Monthly reels'=>(string)$client['monthly_reels'],'Monthly posters'=>(string)$client['monthly_posters'],'Monthly carousels'=>(string)$client['monthly_carousels'],'Monthly blogs'=>(string)$client['monthly_blogs'],'Monthly work remark'=>$client['monthly_work_remark']];
    $socialLinks=rows('SELECT platform_name,url,username,password_cipher FROM client_social_links WHERE client_id=? ORDER BY id',[$client['id']]);
    foreach ($socialLinks as $index=>$link) $fields['Social · '.$link['platform_name'].' #'.($index+1)]=$link['url'];
    if (is_staff()) foreach ($socialLinks as $index=>$link) {
        $prefix=$link['platform_name'].' #'.($index+1);
        $fields[$prefix.' username']=$link['username']?:'Not set';
        $fields[$prefix.' password']=credential_decrypt($link['password_cipher'])?:'Not set';
    }
    if (!$socialLinks && $client['social_media_url']) $fields['Social media']=$client['social_media_url'];
    if (is_staff()) {
        $fields['Ongoing Work']=$client['ongoing_project'];
        $login=$client['user_id']?one('SELECT username,credential_cipher FROM users WHERE id=?',[$client['user_id']]):null;
        $fields['Client login username']=$login['username']??'Login not created. Use Edit client to create credentials.';
        if ($user['role']==='admin') $fields['Client login password']=$login?(credential_decrypt($login['credential_cipher'])?:'Not recoverable. Set a new password in Edit client.'):'Not set';
        $fields['Remaining']=money_label($client['remaining_amount']);
        $fields['Package']=$client['package']; $fields['Total payment']=money_label($client['payment_total']); $fields['Paid']=money_label($client['paid_amount']);
        foreach (rows('SELECT * FROM client_payments WHERE client_id=? AND deleted_at IS NULL ORDER BY payment_date,id',[$client['id']]) as $payment) $fields['Payment #'.$payment['id'].' · '.$payment['payment_date']]=money_label($payment['amount']);
    }
    detail_dialog('client-'.$client['id'],$client['client_name'],$fields);
} ?><section class="panel" id="brand-assets"><div class="panel-heading"><h2>Client brand assets</h2><span class="badge"><?= count($brandAssets) ?> files</span></div><p class="muted">Client logos and saved brand files are collected here.</p><div class="table-scroll"><table><thead><tr><th>Client</th><th>Asset type</th><th>File</th><th>Download</th></tr></thead><tbody><?php if (!$brandAssets) empty_row(4,'No brand files have been saved.'); foreach ($brandAssets as $asset): ?><tr><td><?= h($asset['client_name']) ?></td><td><?= h($asset['asset_type']) ?></td><td><?= h($asset['title']) ?></td><td><a href="download-asset.php?id=<?= (int)$asset['id'] ?>" class="icon-button" aria-label="Download file" title="Download file"><?= icon('download') ?></a></td></tr><?php endforeach; ?></tbody></table></div><h3>Client logos</h3><div class="brand-logo-grid"><?php foreach ($clients as $client): ?><article><?php if ($client['logo_path']): ?><img src="client-logo.php?id=<?= (int)$client['id'] ?>" alt="<?= h($client['client_name']) ?> logo"><?php else: ?><span class="muted">No logo</span><?php endif; ?><strong><?= h($client['client_name']) ?></strong><span><?= h($client['website_url']?:'') ?></span></article><?php endforeach; ?></div></section><?php page_end(); ?>
