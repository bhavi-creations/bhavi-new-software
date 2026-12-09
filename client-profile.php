<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/client-development.php';
require_once __DIR__ . '/includes/client-services.php';
require_once __DIR__ . '/includes/monthly-meeting.php';
require_once __DIR__ . '/includes/client-design.php';
require_once __DIR__ . '/includes/client-extra-meeting-history.php';
require_once __DIR__ . '/includes/client-billing.php';

$viewer=require_roles(['admin','manager','employee','client']);
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$id) fail(404,'Client not found.');
if ($viewer['role']==='employee') {
    require __DIR__.'/employee-client-details.php';
    exit;
}
$staff=is_staff();
$client=one('SELECT * FROM clients WHERE id=? AND deleted_at IS NULL'.($staff?'':' AND is_active=1'),[$id]);
if (!$client) fail(404,'Client not found.');
if ($viewer['role']==='client' && (int)$client['user_id']!==(int)$viewer['id']) fail(403,'You can only view your own profile.');
$clientCategories=client_categories($client);
$developmentServices=[];
if ($staff || $viewer['role']==='client') {
    $developmentServices=client_development_services($client);
    if (!$developmentServices && in_array('website',explode(',',(string)$client['services']),true)) {
        $developmentServices['website']=['rate'=>null];
    }
}
$socialLinks=rows('SELECT platform_name,url,username,password_cipher FROM client_social_links WHERE client_id=? ORDER BY id',[$id]);
if (!$socialLinks && $client['social_media_url']) $socialLinks[]=['platform_name'=>'Social media','url'=>$client['social_media_url']];

function client_profile_link(string $url): void
{
    if ($url==='') { echo '—'; return; }
    if (!in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)) { echo h($url); return; }
    ?><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h($url) ?></a><?php
}

if ($viewer['role']==='client') {
    // Clients get their own read-only "Project details" view.
    $socialLinks=rows('SELECT id,platform_name,url,username,password_cipher FROM client_social_links WHERE client_id=? ORDER BY id',[$id]);
    page_start('Project details','client-details.php');
    require __DIR__.'/includes/client-details-view.php';
    page_end();
    exit;
}
page_start('Client profile','add-client.php');
?>
<div class="toolbar"><a class="button secondary" href="add-client.php">Back to clients</a>
    <?php if ($viewer['role'] === 'admin' && empty($viewer['real_role'])): ?><a class="button" href="client-follow-ups.php?client=<?= $id ?>">Client follow-up</a><?php endif; ?>
</div>
<?= $staff && in_array('digital_marketing',$clientCategories,true)?mm_countdown_card($client,false):'' ?>
<div class="client-profile-layout">
    <section class="panel client-profile-card">
        <h2><?= h($client['client_name']) ?></h2>
        <?php if ($client['logo_path']): ?><img class="client-profile-photo" src="client-logo.php?id=<?= $id ?>" alt="<?= h($client['client_name']) ?> logo"><?php endif; ?>
        <dl class="details-list">
            <?php if ($client['industry'] !== ''): ?><dt>Industry</dt><dd><?= h($client['industry']) ?></dd><?php endif; ?>
            <?php foreach (['client_type'=>'Type of client','phone'=>'Phone number','starting_date'=>'Starting date','ending_date'=>'Ending date','created_at'=>'Added on'] as $key=>$label): ?>
                <dt><?= h($label) ?></dt><dd><?= h($client[$key]?:'—') ?></dd>
            <?php endforeach; ?>
            <?php if (in_array('digital_marketing',$clientCategories,true)): ?><dt>Monthly meeting</dt><dd><?php $pmNext=mm_next($client); ?><?= $client['meeting_day']?h(mm_rule_label($client)).'<br><small>Next: '.h(mm_when($pmNext)).' · <b>'.h(mm_countdown($pmNext['date'])).'</b></small>':'Not set' ?><?php if ($staff && $client['meeting_day']): ?> <a href="client-monthly-meeting.php?client=<?= $id ?>">Change</a><?php endif; ?></dd><?php endif; ?>
            <dt>Project age</dt><dd><?= h(project_age($client['starting_date'])) ?></dd><dt>Status</dt><dd><?php [$csKey,$csLabel]=client_status_info($client); ?><span class="badge client-status is-<?= h($csKey) ?>"><?= h($csLabel) ?></span></dd>
            <?php if ($staff || $viewer['role']==='client'): ?><dt>Package</dt><dd><?= h($client['package']?:'—') ?></dd><?php endif; ?>
        </dl>
        <?php if ($staff): ?><a class="button" href="admin-add-client.php?id=<?= $id ?>">Edit client</a><?php endif; ?>
    </section>
    <div class="client-profile-main">
        <?php if ($viewer['role'] === 'admin' && empty($viewer['real_role'])):
            $intakeForDirector = true;
            require __DIR__.'/includes/client-intake-summary.php';
        endif; ?>
        <?php if (in_array('digital_marketing',$clientCategories,true)): ?><section class="panel" id="meeting-details">
            <div class="panel-heading">
                <h2>Meeting details</h2>
                <div class="actions">
                    <a href="client-monthly-meeting.php?client=<?= $id ?>">Monthly meeting</a>
                    <?php if ($viewer['role'] === 'admin' && empty($viewer['real_role'])): ?><a class="button secondary" href="client-extra-meetings.php?client=<?= $id ?>">Add extra meeting</a><?php endif; ?>
                </div>
            </div>
            <?php extra_meeting_history($id, empty($viewer['real_role'])); ?>
        </section><?php endif; ?>
        <?php if (array_intersect(['branding','digital_marketing','printing','other'],$clientCategories)) client_design_details($client); ?>
        <?php if ($staff) client_services_details($client, $viewer['role'] === 'admin' || $viewer['role'] === 'manager'); ?>
        <?php if ($developmentServices): ?>
            <section class="panel" aria-labelledby="development-services-heading">
                <h2 id="development-services-heading">Development services</h2>
                <?php require __DIR__.'/includes/client-development-list.php'; ?>
            </section>
        <?php endif; ?>
<?php if (($staff || $viewer['role']==='client') && !$client['user_id']): ?><section class="panel"><h2>Client login</h2><p>Login credentials have not been created yet.</p><?php if ($staff): ?><a class="button secondary" href="admin-add-client.php?id=<?= $id ?>">Create client login</a><?php endif; ?></section><?php endif; ?>
<?php if (($staff || $viewer['role']==='client') && $client['user_id']): $loginDetails=one('SELECT username,credential_cipher FROM users WHERE id=?',[$client['user_id']]); ?><section class="panel"><h2>Client login</h2><p>Username: <?= h($loginDetails['username']) ?></p><?php if ($viewer['role']==='admin'): ?><details><summary>Show password</summary><p><?= h(credential_decrypt($loginDetails['credential_cipher']) ?: 'Not available') ?></p></details><?php endif; ?></section><?php endif; ?>
        <?php if (in_array('digital_marketing',$clientCategories,true)): ?><section class="panel">
            <h2>Monthly work</h2>
            <div class="money-summary">
                <?php foreach (['monthly_reels'=>'Reels','monthly_posters'=>'Posters','monthly_carousels'=>'Carousels','monthly_blogs'=>'Blogs'] as $key=>$label): ?>
                    <div class="money-card"><span><?= h($label) ?></span><strong><?= h($client[$key]) ?></strong></div>
                <?php endforeach; ?>
            </div>
            <p><strong>Remark:</strong> <?= nl2br(h($client['monthly_work_remark']?:'No remark')) ?></p>
        </section><?php endif; ?>
        <?php $showWebsiteDetails=in_array('website',$clientCategories,true); $showMarketingAccounts=in_array('digital_marketing',$clientCategories,true); if ($showWebsiteDetails || $showMarketingAccounts): ?>
        <section class="panel">
            <h2><?= $showWebsiteDetails && $showMarketingAccounts ? 'Website &amp; marketing accounts' : ($showWebsiteDetails ? 'Website details' : 'Marketing accounts') ?></h2>
            <dl class="details-list">
                <?php if ($showWebsiteDetails): ?><dt>Website</dt><dd><?php client_profile_link($client['website_url']); ?></dd><?php endif; ?>
                <?php if ($showMarketingAccounts): ?>
                    <?php if ($client['gmb_url']): ?><dt>Google Business Profile</dt><dd><?php client_profile_link($client['gmb_url']); ?></dd><?php endif; ?>
                    <?php foreach ($socialLinks as $link): ?><dt><?= h($link['platform_name']) ?></dt><dd><?php client_profile_link($link['url']); ?><?php if ($staff || $viewer['role']==='client'): ?><p>Username: <?= h($link['username']??'') ?></p><details><summary>Show password</summary><p><?= h(credential_decrypt($link['password_cipher']??null) ?: 'Not set') ?></p></details><?php endif; ?></dd><?php endforeach; ?>
                <?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>
        <?php if ($staff): ?>
            <?php
            $profileBillingRows = [['starting_date'=>$client['starting_date'],'billing_status'=>$client['billing_status'],'amount'=>$client['payment_total']]];
            $profileBillingEntries = json_decode((string)($client['billing_entries']??''),true);
            if (is_array($profileBillingEntries)) $profileBillingRows = array_merge($profileBillingRows,array_values(array_filter($profileBillingEntries,'is_array')));
            ?>
            <section class="panel">
                <h2>Billing</h2>
                <div class="table-scroll"><table><thead><tr><th>Date</th><th>Billing status</th><th>Amount</th></tr></thead><tbody>
                    <?php foreach ($profileBillingRows as $billingRow): ?><tr><td><?= h($billingRow['starting_date']??'—') ?></td><td><?= h(CLIENT_BILLING_STATUSES[$billingRow['billing_status']??'']??'—') ?></td><td><?= isset($billingRow['amount']) && $billingRow['amount']!=='' && $billingRow['amount']!==null ? h(money_label($billingRow['amount'])) : '—' ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </section>
            <section class="panel">
                <h2>Client payments</h2>
                <div class="money-summary">
                    <?php foreach (['payment_total'=>'Total payment','paid_amount'=>'Paid','remaining_amount'=>'Remaining'] as $key=>$label): ?>
                        <div class="money-card <?= $key==='remaining_amount'?'highlight':'' ?>"><span><?= h($label) ?></span><strong><?= h(money_label($client[$key])) ?></strong></div>
                    <?php endforeach; ?>
                </div>
                <?php if ($viewer['role'] === 'admin' && empty($viewer['real_role'])): ?>
                    <a class="button secondary" href="client-follow-ups.php?client=<?= $id ?>&amp;section=payments#payments">Manage payments</a>
                <?php else: ?><a class="button secondary" href="admin-add-client.php?id=<?= $id ?>&amp;payments=1#saved-payments">Manage payments</a><?php endif; ?>
            </section>
            <section class="panel">
                <h2>Payment history</h2>
                <?php $payments=rows('SELECT p.*,u.full_name AS recorded_by,i.payment_id AS image_id FROM client_payments p JOIN users u ON u.id=p.created_by
                    LEFT JOIN client_payment_images i ON i.payment_id=p.id WHERE p.client_id=? AND p.deleted_at IS NULL ORDER BY p.payment_date,p.id',[$id]); ?>
                <div class="table-scroll"><table>
                    <thead><tr><th>Date</th><th>Amount</th><th>Recorded by</th><th>Image</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php if (!$payments) empty_row(5,'No payments saved yet.'); foreach ($payments as $payment): ?>
                            <tr><td><?= h($payment['payment_date']) ?></td><td><?= h(money_label($payment['amount'])) ?></td><td><?= h($payment['recorded_by']) ?></td><td><?php if ($payment['image_id']): payment_image_link((int) $payment['id']); else: ?>—<?php endif; ?></td><td><a class="button secondary" href="admin-add-client.php?id=<?= $id ?>&amp;edit_payment=<?= (int)$payment['id'] ?>#saved-payments">Edit payment</a></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            </section>
        <?php endif; ?>
    </div>
</div>
<?php page_end(); ?>
