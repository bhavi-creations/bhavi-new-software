<?php
require_once __DIR__.'/includes/layout.php';
require_once __DIR__.'/includes/client-design.php';
require_once __DIR__.'/includes/client-services.php';

require_roles(['employee']);
$clients = rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL AND is_active=1 ORDER BY client_name,id');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$client = $id ? one('SELECT id,client_name,starting_date,created_at,phone,address,logo_path,design_fonts,design_colors,design_rules,intro_notes,client_categories,services,monthly_reels,monthly_posters,monthly_carousels,monthly_blogs,monthly_work_remark,development_services,service_items,printing_details,service_guidelines,status_remark
    FROM clients WHERE id=? AND deleted_at IS NULL AND is_active=1', [$id]) : null;
if (isset($_GET['id']) && !$client) fail(404, 'Client not found.');

page_start('Client details', 'employee-client-details.php');
?>
<form class="filters" method="get">
    <div class="field"><label for="employee-client">Client</label><select id="employee-client" name="id" required>
        <option value="">Choose a client</option><?= options($clients, 'client_name', $id) ?>
    </select></div>
    <button type="submit" class="primary">View details</button>
</form>
<?php if ($client): ?>
    <section class="panel">
        <h2><?= h($client['client_name']) ?></h2>
        <dl class="details-list">
            <dt>Client since</dt><dd><?= h(date('d M Y', strtotime($client['starting_date'] ?: $client['created_at']))) ?></dd>
            <dt>Phone number</dt><dd><?= h($client['phone'] ?: '—') ?></dd>
            <dt>Address</dt><dd><?= nl2br(h($client['address'] ?: '—')) ?></dd>
        </dl>
    </section>
    <?php $employeeCategories=client_categories($client); ?>
    <?php if (array_intersect(['branding','digital_marketing','printing','other'],$employeeCategories)) client_design_details($client); ?>
    <?php client_services_details($client, false); ?>
    <?php $employeeDevelopment=client_development_services($client); if ($employeeDevelopment): $developmentServices=$employeeDevelopment; ?>
        <section class="panel" aria-labelledby="employee-development-heading">
            <h2 id="employee-development-heading">Development services</h2>
            <?php require __DIR__.'/includes/client-development-list.php'; ?>
        </section>
    <?php endif; ?>
    <?php if (in_array('digital_marketing',$employeeCategories,true)): ?>
        <section class="panel">
            <h2>Monthly work</h2>
            <div class="money-summary">
                <?php foreach (['monthly_reels'=>'Reels','monthly_posters'=>'Posters','monthly_carousels'=>'Carousels','monthly_blogs'=>'Blogs'] as $key=>$label): ?>
                    <div class="money-card"><span><?= h($label) ?></span><strong><?= h($client[$key]) ?></strong></div>
                <?php endforeach; ?>
            </div>
            <?php if (!empty($client['monthly_work_remark'])): ?><p><strong>Remark:</strong> <?= nl2br(h($client['monthly_work_remark'])) ?></p><?php endif; ?>
        </section>
    <?php endif; ?>
<?php elseif (!$clients): ?>
    <section class="panel"><p>No active clients.</p></section>
<?php endif; ?>
<?php page_end(); ?>
