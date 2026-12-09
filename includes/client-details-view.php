<?php
// Client "Project details" view. Receives $client, $socialLinks and $developmentServices from client-profile.php.
/** "2 yrs 10 months" since the start date. */
function cdv_partner_for(?string $date): string
{
    if (!$date) return '—';
    $start=new DateTimeImmutable($date); $now=new DateTimeImmutable('today');
    if ($start>$now) return 'Starts '.$start->format('j M Y');
    $d=$start->diff($now); $parts=[];
    if ($d->y) $parts[]=$d->y.' '.($d->y===1?'yr':'yrs');
    if ($d->m) $parts[]=$d->m.' '.($d->m===1?'month':'months');
    return $parts?implode(' ',$parts):($d->d.' '.($d->d===1?'day':'days'));
}
function cdv_safe_url(string $url): ?string
{
    return in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)?$url:null;
}
/** Platform key, short badge text, display name, and the handle to show under it. */
function cdv_platform(string $name, string $url): array
{
    $host=strtolower((string)parse_url($url,PHP_URL_HOST)); $host=preg_replace('/^(www\.|m\.)/','',$host);
    $path=trim((string)parse_url($url,PHP_URL_PATH),'/'); $first=$path!==''?explode('/',$path)[0]:'';
    $hay=strtolower($name.' '.$host);
    $map=[
        'instagram'=>['instagram','IG','Instagram'],'facebook'=>['facebook|fb\.com','FB','Facebook'],'linkedin'=>['linkedin','LI','LinkedIn'],
        'youtube'=>['youtube|youtu\.be','YT','YouTube'],'pinterest'=>['pinterest|pin\.it','PI','Pinterest'],'x'=>['twitter|x\.com|^x\b|\bx\s','X','X (Twitter)'],
        'whatsapp'=>['whatsapp|wa\.me','WA','WhatsApp'],'threads'=>['threads','TH','Threads'],
    ];
    $key='other'; $short=strtoupper(mb_substr(trim($name)?:'L',0,2)); $label=trim($name)?:'Link';
    foreach ($map as $k=>[$pattern,$s,$l]) if (preg_match('/'.$pattern.'/i',$hay)) { $key=$k; $short=$s; $label=$l; break; }
    $handle=$host.($path!==''?'/'.$path:'');
    switch ($key) {
        case 'instagram': case 'x': case 'threads': if ($first!=='' && !in_array($first,['p','reel','status','i'],true)) $handle='@'.ltrim($first,'@'); break;
        case 'facebook': if ($first!=='' && !in_array($first,['share','posts','watch','profile.php'],true)) $handle='/'.$first; break;
        case 'youtube': if ($first!=='' && str_starts_with($first,'@')) $handle=$first; elseif (in_array($first,['c','channel','user'],true)) $handle=explode('/',$path)[1]??$handle; break;
        case 'linkedin': $handle='View on LinkedIn'; break;
    }
    // A link to a single post/video rather than the account page.
    $isPost=(bool)preg_match('~/(p|reel|reels|posts|feed/update|status|watch|shorts|pin)/|[?&]v=|/share/~i','/'.$path.'/'.(string)parse_url($url,PHP_URL_QUERY));
    if ($key==='x' && preg_match('~/status/~',$url)) $isPost=true;
    return [$key,$short,$label,$handle,$isPost];
}

$cdName=(string)$client['client_name'];
$cdCategories=client_categories($client);
$cdIsMarketing=in_array('digital_marketing',$cdCategories,true);
$cdHasWebsite=in_array('website',$cdCategories,true);
$cdHasAccounts=$cdIsMarketing || $cdHasWebsite;
$cdInitials=strtoupper(implode('',array_map(static fn($w)=>mb_substr($w,0,1),array_slice(preg_split('/\s+/',trim(preg_replace('/[^\p{L}\p{N}\s]/u',' ',$cdName)))?:[],0,2)))) ?: 'B';
$cdPackage=client_visible_package($client);
$cdFacts=[
    'Phone'=>$client['phone']?:'—',
    'Started'=>$client['starting_date']?date('j M Y',strtotime($client['starting_date'])):'—',
    'Partner for'=>cdv_partner_for($client['starting_date']),
    'Contract ends'=>$client['ending_date']?date('j M Y',strtotime($client['ending_date'])):'Ongoing',
];
$cdAmount=client_package_amount($client);
$cdPaid=(float)($client['paid_amount']??0);
$cdBalance=max(0,$cdAmount-$cdPaid);
$cdPaidPercent=$cdAmount>0 ? (int) floor(max(0, min(100, 100*$cdPaid/$cdAmount))) : 0;
$cdBilling=['monthly'=>'Monthly retainer','one_time'=>'One-time project','quarterly'=>'Quarterly'][(string)($client['billing_cycle']??'')]??'';
$cdPlan=[
    'Reels'=>['video', (int) $client['monthly_reels']],
    'Posters'=>['image', (int) $client['monthly_posters']],
    'Carousels'=>['carousel', (int) $client['monthly_carousels']],
    'Blogs'=>['document', (int) $client['monthly_blogs']],
];
$cdNote=trim((string)($client['monthly_work_remark']??''));
$ongoingProject = (string) $client['ongoing_project'];
$cdHasSecrets=(bool)array_filter($socialLinks,static fn($l)=>!empty($l['password_cipher']));
[$cdStatusKey, $cdStatusLabel] = client_status_info($client);
?>
<div class="pd-page">
    <header class="pd-head">
        <div class="pd-hero">
            <div class="pd-hero-copy">
                <nav class="pd-crumb" aria-label="Breadcrumb">
                    <a href="client-dashboard.php">Dashboard</a><span aria-hidden="true">/</span><span aria-current="page">Project details</span>
                </nav>
                <h1 class="pd-title">Project details</h1>
                <div class="pd-identity">
                    <span class="pd-logo" aria-hidden="true"><?= h($cdInitials) ?><?php if ($client['logo_path']): ?><img src="client-logo.php?id=<?= (int)$client['id'] ?>" alt="" onerror="this.remove()"><?php endif; ?></span>
                    <div>
                        <p class="pd-client-name"><?= h($cdName) ?></p>
                        <?php if ($client['industry'] !== ''): ?><p class="pd-industry"><?= h($client['industry']) ?></p><?php endif; ?>
                        <span class="pd-status is-<?= h($cdStatusKey) ?>"><?= h($cdStatusLabel) ?></span>
                    </div>
                </div>
            </div>
            <a class="pd-change" href="client-reuirement.php?type=other"><?= icon('edit') ?> Request a change to details</a>
        </div>
        <dl class="pd-facts">
            <?php foreach ($cdFacts as $label=>$value): ?><div><dt><?= h($label) ?></dt><dd><?= h($value) ?></dd></div><?php endforeach; ?>
        </dl>
    </header>

    <nav class="pd-section-nav" aria-label="On this page">
        <a href="#ongoing-work"><?= icon('tasks') ?> Ongoing Work</a>
        <a href="#project-package"><?= icon('card') ?> Package</a>
        <a href="#lead-source-and-quote"><?= icon('document') ?> First meeting &amp; quote</a>
        <?php if ($cdIsMarketing): ?><a href="#monthly-plan"><?= icon('chart') ?> Monthly plan</a>
        <a href="#meeting-details"><?= icon('calendar') ?> Meetings</a><?php endif; ?>
        <?php if ($developmentServices): ?><a href="#development-services"><?= icon('code') ?> Development</a><?php endif; ?>
        <?php if ($cdHasAccounts): ?><a href="#project-accounts"><?= icon('lock') ?> Accounts</a><?php endif; ?>
    </nav>

    <div class="pd-overview">
        <section class="pd-card pd-work" id="ongoing-work" aria-labelledby="ongoing-project-heading">
            <div class="pd-card-head"><h2 id="ongoing-project-heading"><?= icon('tasks') ?> Ongoing Work</h2></div>
            <?php if ($ongoingProject !== ''): ?>
                <p class="client-project-text"><?= h($ongoingProject) ?></p>
            <?php else: ?>
                <p class="pd-muted">Project updates will appear here as your team shares them.</p>
            <?php endif; ?>
        </section>
        <section class="pd-card" id="project-package" aria-labelledby="project-package-heading">
            <div class="pd-card-head">
                <h2 id="project-package-heading"><?= icon('card') ?> Your package</h2>
                <a href="client-payments.php">Payments &amp; receipts <span aria-hidden="true">→</span></a>
            </div>
            <?php if ($cdPackage !== '' || $cdBilling !== ''): ?>
                <p class="pd-package-summary">
                    <?php if ($cdPackage !== ''): ?><strong><?= h($cdPackage) ?></strong><?php endif; ?>
                    <?php if ($cdBilling !== ''): ?><span><?= h($cdBilling) ?></span><?php endif; ?>
                </p>
            <?php endif; ?>
            <dl class="pd-package">
                <div><dt>Agreed total</dt><dd><?= h(rupees_label($cdAmount)) ?></dd></div>
                <div><dt>Paid</dt><dd><?= h(rupees_label($cdPaid)) ?></dd></div>
                <div class="<?= $cdBalance > 0 ? 'is-due' : '' ?>"><dt>Balance due</dt><dd><?= h(rupees_label($cdBalance)) ?></dd></div>
            </dl>
            <?php
            $cdBillingRows = [['starting_date'=>$client['starting_date'],'billing_status'=>$client['billing_status'],'amount'=>$client['payment_total']]];
            $cdSavedBillingRows = json_decode((string)($client['billing_entries']??''),true);
            if (is_array($cdSavedBillingRows)) $cdBillingRows = array_merge($cdBillingRows,array_values(array_filter($cdSavedBillingRows,'is_array')));
            ?>
            <div class="table-scroll"><table><thead><tr><th>Date</th><th>Billing status</th><th>Amount</th></tr></thead><tbody>
                <?php foreach ($cdBillingRows as $billingRow): ?>
                    <tr><td><?= h($billingRow['starting_date']??'—') ?></td><td><?= h(CLIENT_BILLING_STATUSES[$billingRow['billing_status']??'']??'—') ?></td><td><?= isset($billingRow['amount']) && $billingRow['amount']!=='' && $billingRow['amount']!==null ? h(money_label($billingRow['amount'])) : '—' ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <?php if ($cdAmount > 0): ?>
                <div class="pd-payment-progress">
                    <progress value="<?= $cdPaidPercent ?>" max="100" aria-label="Payment progress"></progress>
                    <span><?= $cdPaidPercent ?>% paid</span>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <?php
    $intakeForDirector = false;
    require __DIR__.'/client-intake-summary.php';
    ?>
    <?php if (array_intersect(['branding','digital_marketing','printing','other'],$cdCategories)) client_design_details($client); ?>
    <?php client_services_details($client,false); ?>

    <?php if ($cdIsMarketing): ?><section class="pd-card" id="monthly-plan" aria-labelledby="monthly-plan-heading">
        <div class="pd-card-head">
            <h2 id="monthly-plan-heading"><?= icon('chart') ?> Your monthly plan</h2>
            <a href="client-reports.php">See this month’s progress <span aria-hidden="true">→</span></a>
        </div>
        <dl class="pd-plan">
            <?php foreach ($cdPlan as $label=>[$planIcon, $count]): ?>
                <div class="pd-plan-box<?= $count ? '' : ' is-off' ?>">
                    <dt><span><?= icon($planIcon) ?></span><?= h($label) ?></dt>
                    <dd><?= $count ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <?php if ($cdNote !== ''): ?>
            <div class="pd-note"><strong>Notes from Bhavi</strong><p><?= nl2br(h($cdNote)) ?></p></div>
        <?php endif; ?>
    </section><?php endif; ?>

    <?php if ($cdIsMarketing): ?><section class="pd-card pd-meetings" id="meeting-details" aria-labelledby="meeting-details-heading">
        <div class="pd-card-head">
            <h2 id="meeting-details-heading"><?= icon('calendar') ?> Meeting details</h2>
            <a href="client-monthly-meeting.php">Monthly meeting <span aria-hidden="true">→</span></a>
        </div>
        <p class="pd-muted"><?= h($client['meeting_day'] ? mm_rule_label($client) : 'Monthly schedule is pending.') ?></p>
        <?= mm_countdown_card($client,true) ?>
        <div class="pd-extra-meetings">
            <h3>Extra meetings</h3>
            <?php extra_meeting_history((int) $client['id'], false); ?>
        </div>
    </section><?php endif; ?>

    <?php if ($developmentServices): ?>
        <section class="pd-card" id="development-services" aria-labelledby="development-services-heading">
            <div class="pd-card-head"><h2 id="development-services-heading"><?= icon('code') ?> Development services</h2></div>
            <?php require __DIR__.'/client-development-list.php'; ?>
        </section>
    <?php endif; ?>

    <?php if ($cdHasAccounts): ?><section class="pd-card" id="project-accounts" aria-labelledby="project-accounts-heading">
        <div class="pd-card-head">
            <h2 id="project-accounts-heading"><?= icon('lock') ?><?= $cdHasWebsite && $cdIsMarketing ? ' Website &amp; marketing accounts' : ($cdHasWebsite ? ' Website details' : ' Marketing accounts') ?></h2>
            <?php if ($cdHasSecrets): ?><span class="pd-lock"><?= icon('key') ?> Confirm your login to view passwords</span><?php endif; ?>
        </div>
        <div class="pd-accounts">
            <?php if ($cdHasWebsite && $client['website_url']): $url=cdv_safe_url($client['website_url']); $host=preg_replace('/^www\./','',(string)parse_url($client['website_url'],PHP_URL_HOST)) ?: $client['website_url']; ?>
                <article class="pd-acc">
                    <div class="pd-acc-head"><span class="pd-badge is-web">WEB</span><span class="pd-acc-name"><strong>Website</strong><?php if ($url): ?><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h($host) ?> ↗</a><?php else: ?><small><?= h($client['website_url']) ?></small><?php endif; ?></span></div>
                </article>
            <?php endif; ?>
            <?php if ($cdIsMarketing && $client['gmb_url']): $url=cdv_safe_url($client['gmb_url']); ?>
                <article class="pd-acc">
                    <div class="pd-acc-head"><span class="pd-badge is-gbp">GBP</span><span class="pd-acc-name"><strong>Google Business Profile</strong><?php if ($url): ?><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer">Open on Google Maps ↗</a><?php else: ?><small><?= h($client['gmb_url']) ?></small><?php endif; ?></span></div>
                </article>
            <?php endif; ?>
            <?php foreach (($cdIsMarketing ? $socialLinks : []) as $link): [$key,$short,$label,$handle,$isPost]=cdv_platform((string)$link['platform_name'],(string)$link['url']); $url=cdv_safe_url((string)$link['url']); ?>
                <article class="pd-acc">
                    <div class="pd-acc-head"><span class="pd-badge is-<?= h($key) ?>"><?= h($short) ?></span><span class="pd-acc-name"><strong><?= h($label) ?></strong><?php if ($url): ?><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h($handle) ?> ↗</a><?php elseif ($link['url']): ?><small><?= h($link['url']) ?></small><?php endif; ?></span></div>
                    <?php if (($link['username']??'')!=='' || !empty($link['password_cipher'])): ?>
                        <dl class="pd-cred">
                            <div><dt>Username</dt><dd title="<?= h($link['username']) ?>"><?= h($link['username']?:'—') ?></dd></div>
                            <?php if (!empty($link['password_cipher'])): ?><div><dt>Password</dt><dd class="pd-secret"><span data-pd-secret>••••••••</span><button type="button" data-pd-show="<?= (int)$link['id'] ?>">Show</button></dd></div><?php endif; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if ($isPost): ?><p class="pd-warn">Link points to a post, not your page</p><?php endif; ?>
                </article>
            <?php endforeach; ?>
            <?php if ((!$cdHasWebsite || !$client['website_url']) && (!$cdIsMarketing || (!$client['gmb_url'] && !$socialLinks))): ?><p class="pd-empty">No accounts saved yet. Use “Request a change to details” to send them to us.</p><?php endif; ?>
        </div>
    </section><?php endif; ?>
</div>

<dialog class="pd-dialog" data-pd-dialog aria-labelledby="pd-dialog-title">
    <form method="dialog" data-pd-form>
        <h3 id="pd-dialog-title">Confirm it’s you</h3>
        <p>Enter your login password to view saved account passwords.</p>
        <input type="password" autocomplete="current-password" required data-pd-password placeholder="Your login password" aria-label="Your login password">
        <p class="pd-dialog-error" data-pd-error hidden></p>
        <div class="pd-dialog-actions"><button type="button" value="cancel" data-pd-cancel>Cancel</button><button type="submit" class="is-primary">View password</button></div>
    </form>
</dialog>
<script>
(() => {
    const dialog = document.querySelector('[data-pd-dialog]'); if (!dialog) return;
    const form = dialog.querySelector('[data-pd-form]'), pass = dialog.querySelector('[data-pd-password]'), err = dialog.querySelector('[data-pd-error]');
    const csrf = <?= json_encode(csrf_token()) ?>;
    let pending = null;
    const reveal = async (button, password) => {
        const body = new URLSearchParams({ csrf, link: button.dataset.pdShow });
        if (password) body.set('password', password);
        const res = await fetch('client-reveal-password.php', { method: 'POST', body, credentials: 'same-origin' });
        let data = {}; try { data = await res.json(); } catch (e) { data = { error: 'Something went wrong. Please refresh and try again.' }; }
        return { ok: res.ok, data };
    };
    const show = (button, text) => {
        const secret = button.parentElement.querySelector('[data-pd-secret]');
        secret.textContent = text; secret.classList.add('is-shown'); button.textContent = 'Hide'; button.dataset.shown = '1';
    };
    document.querySelectorAll('[data-pd-show]').forEach(button => button.addEventListener('click', async () => {
        if (button.dataset.shown) { const s = button.parentElement.querySelector('[data-pd-secret]'); s.textContent = '••••••••'; s.classList.remove('is-shown'); button.textContent = 'Show'; delete button.dataset.shown; return; }
        const { ok, data } = await reveal(button, '');
        if (ok) { show(button, data.password); return; }
        if (data.needPassword) { pending = button; err.hidden = true; pass.value = ''; dialog.showModal(); pass.focus(); return; }
        alert(data.error || 'Could not show the password.');
    }));
    form.addEventListener('submit', async e => {
        e.preventDefault(); if (!pending) return;
        const { ok, data } = await reveal(pending, pass.value);
        if (ok) { show(pending, data.password); dialog.close(); pending = null; return; }
        err.textContent = data.error || 'Could not show the password.'; err.hidden = false; pass.select();
    });
    dialog.querySelector('[data-pd-cancel]').addEventListener('click', () => { dialog.close(); pending = null; });
})();
</script>
