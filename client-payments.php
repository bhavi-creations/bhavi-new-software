<?php
require_once __DIR__.'/includes/client-portal.php';
$client=own_client();
$paidAdsTab = ($_GET['tab'] ?? null) === 'paid_ads';
$paymentTabs = static function (bool $paidAdsTab): void { ?>
    <nav class="pp-payment-tabs" aria-label="Payment sections">
        <a href="client-payments.php"<?= $paidAdsTab ? '' : ' aria-current="page"' ?>>Payments</a>
        <a href="client-payments.php?tab=paid_ads"<?= $paidAdsTab ? ' aria-current="page"' : '' ?>>Paid Ads Payments</a>
    </nav>
<?php };

if ($paidAdsTab) {
    require_once __DIR__.'/includes/client-paid-ads-payments.php';
    db()->beginTransaction();
    try {
        $ledger = client_paid_ads_payment_history((int) $client['id']);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    $budgets = $ledger['budgets'];
    $singleBudget = count($budgets) === 1 ? reset($budgets) : null;
    $selected = $_GET['budget'] ?? null;
    if ($selected !== null && (!is_string($selected) || ($selected !== 'all' && !isset($budgets[$selected])))) {
        fail(404, 'Paid ads budget unavailable.');
    }
    $details = $selected === 'all' ? $budgets : ($selected !== null ? [$selected => $budgets[$selected]] : []);
    $results = $details ? client_paid_ads_budget_results((int) $client['id'], $budgets) : null;
    $budgetUrl = static fn(string $key): string => 'client-payments.php?tab=paid_ads&budget=' . rawurlencode($key) . '#paid-ads-details';
    $currency = static fn(?int $amount): string => $amount === null ? '—' : rupees_label($amount / 100);
    $figures = static function (array $budget) use ($currency): void { ?>
        <dl class="pp-ad-budget-figures">
            <div><dt>Budget</dt><dd><?= h($currency($budget['budget'])) ?></dd></div>
            <div><dt>Paid</dt><dd><?= h($currency($budget['paid'])) ?></dd></div>
            <div><dt>Pending</dt><dd><?= h($currency($budget['pending'])) ?></dd></div>
        </dl>
    <?php };
    $performanceFigures = static function (array $totals) use ($currency): void { ?>
        <dl class="pp-ad-budget-figures pp-ad-performance-figures">
            <div><dt>Ad spend</dt><dd><?= h($currency($totals['spent'])) ?></dd></div>
            <div><dt>Reach</dt><dd><?= number_format((int) $totals['reach']) ?></dd></div>
            <div><dt>Views</dt><dd><?= isset($totals['views']) ? number_format((int) $totals['views']) : '—' ?></dd></div>
            <div><dt>Clicks</dt><dd><?= number_format((int) $totals['clicks']) ?></dd></div>
            <div><dt>Leads</dt><dd><?= number_format((int) $totals['leads']) ?></dd></div>
        </dl>
    <?php };
    $adRuns = static function (array $ads) use ($performanceFigures): void { ?>
        <ul class="pp-ad-run-list" aria-label="Ads by date">
            <?php foreach ($ads as $ad):
                $end = $ad['end_date'];
                $scheduledEnd = $end && $end > $ad['reported_on'];
                ?>
                <li class="pp-ad-run">
                    <strong><?= h($ad['title'] ?: (PAID_AD_CREATIVES[$ad['creative_type']] ?? 'Paid ad')) ?></strong>
                    <dl class="pp-ad-run-dates">
                        <div><dt>Start date</dt><dd><time datetime="<?= h($ad['ad_date']) ?>"><?= h(date('d M Y', strtotime($ad['ad_date']))) ?></time></dd></div>
                        <div><dt><?= $scheduledEnd ? 'Scheduled end date' : 'Ad end date' ?></dt><dd><?php if ($end): ?><time datetime="<?= h($end) ?>"><?= h(date('d M Y', strtotime($end))) ?></time><?php else: ?>Date pending<?php endif; ?></dd></div>
                    </dl>
                    <?php $performanceFigures($ad + ['spent' => money_cents((string) $ad['amount'])]); ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php };
    $paymentRows = static function (array $entries, bool $due = false) use ($currency): void {
        if (!$entries): ?>
            <div class="pp-empty"><strong><?= $due ? 'No scheduled payments due' : 'No paid ads payments recorded yet' ?></strong></div>
        <?php endif;
        foreach ($entries as $entry): ?>
            <div class="pp-item pp-ad-payment">
                <div class="pp-item-text">
                    <strong><time datetime="<?= h($entry['date']) ?>"><?= h(date('d M Y', strtotime($entry['date']))) ?></time></strong>
                    <small><?= h($entry['budget']) ?><?= $due && $entry['date'] < today() ? ' · Overdue' : '' ?><?= isset(AD_FUND_MODES[$entry['method'] ?? '']) ? ' · ' . h(AD_FUND_MODES[$entry['method']]) : '' ?></small>
                </div>
                <strong class="pp-amount"><?= h($currency($entry['amount'])) ?></strong>
            </div>
        <?php endforeach;
    };
    page_start('Paid Ads Payments', 'client-payments.php', false);
    ?>
    <div class="pp-page">
        <header class="pp-head">
            <div><p class="pp-crumb">Dashboard / Payments</p><h1 class="pp-title">Paid Ads Payments</h1></div>
            <a class="pp-outline" href="client-paid-ads.php"><?= icon('document') ?> Paid Ads Reports</a>
        </header>
        <?php $paymentTabs(true); ?>

        <section class="pp-hero pp-ads-summary<?= $singleBudget ? ' has-budget' : '' ?>" aria-label="Paid ads payment summary">
            <?php if ($singleBudget): ?><div class="pp-figure pp-ads-agreed"><span><?= h($singleBudget['label']) ?></span><strong><?= h($currency($singleBudget['budget'])) ?></strong></div><?php endif; ?>
            <div class="pp-figure"><span>Total paid</span><strong><?= h($currency($ledger['paid'])) ?></strong></div>
            <div class="pp-figure pp-balance<?= $ledger['pending'] === 0 && !$ledger['pending_partial'] ? ' is-clear' : '' ?>">
                <span>Pending</span><strong><?= h($currency($ledger['pending'])) ?></strong>
                <?php if ($ledger['pending_partial']): ?><small><?= $ledger['pending'] === null ? 'Awaiting budget amount' : 'Known balances only' ?></small><?php endif; ?>
            </div>
        </section>

        <div<?= $budgets ? ' class="pp-grid pp-ads-budget-layout"' : '' ?>>
            <?php if ($budgets): ?>
            <aside class="pp-card pp-budget-list" aria-labelledby="paid-ads-balances">
                <div class="pp-card-head">
                    <h2 id="paid-ads-balances"><a href="<?= h($budgetUrl('all')) ?>"<?= $selected === 'all' ? ' aria-current="true"' : '' ?>>Balances by budget <?= icon('chevron') ?></a></h2>
                </div>
                <?php foreach ($budgets as $key => $budget): ?>
                    <a class="pp-ad-budget" href="<?= h($budgetUrl($key)) ?>"<?= $selected === $key ? ' aria-current="true"' : '' ?>>
                        <span class="pp-ad-budget-title"><strong><?= h($budget['label']) ?></strong><?= icon('chevron') ?></span>
                        <?php $figures($budget); ?>
                    </a>
                <?php endforeach; ?>
            </aside>
            <?php endif; ?>

            <div class="pp-side pp-budget-details" id="paid-ads-details">
                <?php if ($details): ?>
                    <a class="pp-report-back" href="client-payments.php?tab=paid_ads#paid-ads-details">‹ All payment history</a>
                    <?php if ($selected === 'all' && count($details) > 1 && $results['total']): ?>
                        <section class="pp-card" aria-labelledby="paid-ads-results">
                            <div class="pp-card-head"><h2 id="paid-ads-results">Total reported ad performance</h2></div>
                            <div class="pp-ad-budget-totals"><?php $performanceFigures($results['total']); ?></div>
                        </section>
                    <?php endif; ?>
                    <?php foreach ($details as $key => $budget): ?>
                        <section class="pp-card" aria-labelledby="budget-<?= h($key) ?>">
                            <div class="pp-card-head"><h2 id="budget-<?= h($key) ?>"><?= h($budget['label']) ?></h2></div>
                            <div class="pp-ad-budget-totals"><?php $figures($budget); ?></div>
                            <h3>Ad performance</h3>
                            <?php $budgetAds = $results['ads'][$key] ?? []; ?>
                            <?php if ($budgetAds): ?>
                                <div class="pp-ad-budget-totals"><?php $performanceFigures(paid_ads_totals($budgetAds)); ?></div>
                                <?php $adRuns($budgetAds); ?>
                            <?php elseif ($key === 'package'): ?>
                                <div class="pp-empty">Ad results appear under their monthly or individual ad budgets.</div>
                            <?php else: ?>
                                <div class="pp-empty">Ad results appear here once the Managing Director sends them in a report.</div>
                            <?php endif; ?>
                            <h3>Payment history</h3>
                            <?php $paymentRows($budget['history']); ?>
                            <h3>Scheduled payments due</h3>
                            <?php $paymentRows($budget['upcoming'], true); ?>
                        </section>
                    <?php endforeach; ?>
                <?php else: ?>
                    <section class="pp-card" aria-labelledby="paid-ads-history">
                        <div class="pp-card-head"><h2 id="paid-ads-history">Payment history</h2><span><?= count($ledger['history']) ?> <?= count($ledger['history']) === 1 ? 'payment' : 'payments' ?></span></div>
                        <?php $paymentRows($ledger['history']); ?>
                    </section>
                    <?php if ($ledger['upcoming']): ?>
                    <section class="pp-card" aria-labelledby="paid-ads-due">
                        <div class="pp-card-head"><h2 id="paid-ads-due">Scheduled payments due</h2></div>
                        <?php $paymentRows($ledger['upcoming'], true); ?>
                    </section>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
    page_end();
    return;
}

require_once __DIR__.'/includes/invoice.php';
$payments=rows("SELECT p.id,p.payment_date,p.amount,i.payment_id AS image_id,r.payment_proof_url,
    (SELECT MIN(f.id) FROM requirement_files f WHERE f.requirement_id=r.id AND f.file_type='image') AS client_image_id
    FROM client_payments p LEFT JOIN client_payment_images i ON i.payment_id=p.id
    LEFT JOIN client_requirements r ON r.id=CASE WHEN p.request_key LIKE 'proof-%' THEN SUBSTRING(p.request_key,7) END AND r.client_id=p.client_id
    WHERE p.client_id=? AND p.deleted_at IS NULL ORDER BY p.payment_date DESC,p.id DESC",[$client['id']]);
// Payment proofs the client sent that the team has not closed yet.
$proofs=rows("SELECT r.created_at,r.payment_proof_url,
    (SELECT MIN(f.id) FROM requirement_files f WHERE f.requirement_id=r.id AND f.file_type='image') AS client_image_id
    FROM client_requirements r WHERE r.client_id=? AND r.status IN ('assigned','in_progress')
    AND (r.title LIKE 'Payment proof · %' OR r.title LIKE 'URGENT · Payment proof · %') ORDER BY r.created_at DESC",[$client['id']]);
// Proofs the team marked as not received in the last 30 days (with their note).
$rejectedProofs=rows("SELECT id,created_at,approved_text FROM client_requirements WHERE client_id=? AND status='cancelled' AND (title LIKE 'Payment proof · %' OR title LIKE 'URGENT · Payment proof · %') AND created_at>=NOW()-INTERVAL 30 DAY ORDER BY created_at DESC",[$client['id']]);
// Invoices raised to this client (cancelled ones are hidden).
$invoices=rows("SELECT id,invoice_no,invoice_date,total,status FROM invoices WHERE client_id=? AND deleted_at IS NULL AND doc_type='invoice' AND status<>'cancelled' ORDER BY invoice_date DESC,id DESC",[$client['id']]);
// Quotations sent to this client: they can accept or decline them here.
$quotations=rows("SELECT id,invoice_no,invoice_date,due_date,total,status FROM invoices WHERE client_id=? AND deleted_at IS NULL AND doc_type='quotation' ORDER BY invoice_date DESC,id DESC LIMIT 20",[$client['id']]);
// How to pay: the default bank account (Invoices → Bank accounts).
$payInfo=array_map(static fn($v)=>trim((string)$v),invoice_bank_for(null));

$total=client_package_amount($client); $paid=(float)$client['paid_amount']; $balance=max(0,$total-$paid);
$percent=$total>0?(int)floor(min(100,max(0,$paid/$total*100))):($paid>0?100:0);
$ring=2*M_PI*52;
$howRows=array_filter([
    'UPI ID'=>$payInfo['upi_id']??'',
    'Bank'=>$payInfo['bank_name']??'',
    'A/c · IFSC'=>implode(' · ',array_filter([$payInfo['account_no']??'',$payInfo['ifsc']??''])),
]);
$clientProofLinks = static function (array $proof): void { ?>
    <?php if ($proof['client_image_id']): ?><a class="pp-receipt" href="download-requirement-file.php?id=<?= (int) $proof['client_image_id'] ?>">Your uploaded image</a><?php endif; ?>
    <?php if ($proof['payment_proof_url']): ?><a class="pp-receipt" href="<?= h($proof['payment_proof_url']) ?>" target="_blank" rel="noopener noreferrer">View proof link</a><?php endif; ?>
<?php };
page_start('Payments','client-payments.php');
?>
<div class="pp-page">
    <header class="pp-head">
        <div>
            <p class="pp-crumb">Dashboard / Payments</p>
            <h1 class="pp-title">Payments</h1>
            <p class="pp-sub">A clear record of every payment to Bhavi Creations.</p>
        </div>
        <a class="pp-outline" href="client-payment-statement.php" target="_blank" rel="noopener"><?= icon('download') ?> Download statement</a>
    </header>
    <?php $paymentTabs(false); ?>

    <section class="pp-hero" aria-label="Payment summary">
        <div class="pp-ring" role="img" aria-label="<?= $percent ?>% paid">
            <svg viewBox="0 0 120 120" aria-hidden="true"><circle class="pp-ring-track" cx="60" cy="60" r="52"/><circle class="pp-ring-fill" cx="60" cy="60" r="52" stroke-dasharray="<?= round($ring,2) ?>" stroke-dashoffset="<?= round($ring*(1-$percent/100),2) ?>"/></svg>
            <span><strong><?= $percent ?>%</strong><small>paid</small></span>
        </div>
        <div class="pp-figure"><span>Total agreed</span><strong><?= h(rupees_label($total)) ?></strong></div>
        <div class="pp-figure"><span>Paid</span><strong><?= h(rupees_label($paid)) ?></strong></div>
        <div class="pp-figure pp-balance<?= $balance<=0?' is-clear':'' ?>"><span><?= $balance>0?'Balance':'All paid' ?></span><strong><?= h(rupees_label(max(0,$balance))) ?></strong></div>
    </section>

    <div class="pp-grid">
        <section class="pp-card">
            <div class="pp-card-head">
                <h2>Payment history</h2>
                <span><?= count($payments) ?> <?= count($payments)===1?'payment':'payments' ?> · newest first</span>
            </div>
            <?php foreach ($rejectedProofs as $proof): $d=new DateTimeImmutable($proof['created_at']); ?>
                <div class="pp-item is-proof is-rejected">
                    <span class="pp-date"><small><?= h(strtoupper($d->format('M'))) ?></small><b><?= h($d->format('d')) ?></b><small><?= h($d->format('Y')) ?></small></span>
                    <span class="pp-item-text"><strong>Payment proof not confirmed</strong><small><?= h($proof['approved_text'] ?: 'Please check and send the proof again.') ?></small></span>
                </div>
            <?php endforeach; ?>
            <?php foreach ($proofs as $proof): ?>
                <div class="pp-item is-proof">
                    <span class="pp-date"><?php $d=new DateTimeImmutable($proof['created_at']); ?><small><?= h(strtoupper($d->format('M'))) ?></small><b><?= h($d->format('d')) ?></b><small><?= h($d->format('Y')) ?></small></span>
                    <div class="pp-item-text"><strong>Payment proof sent</strong><small><?= icon('clock') ?> Waiting for Bhavi to confirm</small>
                        <?php $clientProofLinks($proof); ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if (!$payments && !$proofs && !$rejectedProofs): ?>
                <div class="pp-empty"><strong>No payments recorded yet</strong><small>Your payment dates and amounts will appear here once our team records them.</small></div>
            <?php endif; ?>
            <?php foreach ($payments as $payment): $d=new DateTimeImmutable($payment['payment_date']); ?>
                <div class="pp-item">
                    <time class="pp-date" datetime="<?= h($d->format('Y-m-d')) ?>" title="<?= h($d->format('d M Y')) ?>"><small><?= h(strtoupper($d->format('M'))) ?></small><b><?= h($d->format('d')) ?></b><small><?= h($d->format('Y')) ?></small></time>
                    <div class="pp-item-text"><strong>Payment received</strong><small><?= icon('check') ?> Confirmed by Bhavi</small>
                        <?php if ($payment['image_id']): payment_image_link((int) $payment['id']); endif; ?>
                        <?php $clientProofLinks($payment); ?>
                    </div>
                    <strong class="pp-amount"><?= h(rupees_label($payment['amount'])) ?></strong>
                    <a class="pp-receipt" href="client-payment-statement.php?payment=<?= (int)$payment['id'] ?>" target="_blank" rel="noopener"><?= icon('download') ?> Receipt</a>
                </div>
            <?php endforeach; ?>
            <?php if ($balance>0): ?>
                <div class="pp-due"><span class="pp-due-icon"><?= icon('clock') ?></span><span><strong><?= h(rupees_label($balance)) ?> balance</strong><small>Next payment will appear here once recorded by our team</small></span></div>
            <?php elseif ($total>0): ?>
                <div class="pp-due is-clear"><span class="pp-due-icon"><?= icon('check') ?></span><span><strong>Fully paid — thank you!</strong><small>There is no balance on your package.</small></span></div>
            <?php endif; ?>
        </section>

        <aside class="pp-side">
            <?php if ($quotations): ?>
            <section class="pp-card" id="quotations">
                <h3>Quotations</h3>
                <?php foreach ($quotations as $q): $open=in_array($q['status'],['pending'],true); ?>
                    <div class="pp-item pp-quote">
                        <span class="pp-item-text"><strong><?= h($q['invoice_no']) ?></strong><small><?= h(date('d M Y',strtotime($q['invoice_date']))) ?> · <?= h(rupees_label($q['total'])) ?> · <?= h(QUOTATION_STATUSES[$q['status']]??'') ?></small></span>
                        <a class="pp-receipt" href="invoice-print.php?id=<?= (int)$q['id'] ?>" target="_blank" rel="noopener"><?= icon('eye') ?> View</a>
                        <?php if ($open): ?><form method="post" action="quotation-respond.php" class="pp-quote-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$q['id'] ?>"><button type="submit" name="response" value="accepted" class="pp-gold">Accept</button><button type="submit" name="response" value="rejected" class="pp-quote-no">Decline</button></form><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </section>
            <?php endif; ?>
            <?php if ($invoices): ?>
            <section class="pp-card">
                <h3>My invoices</h3>
                <?php foreach ($invoices as $inv): ?>
                    <div class="pp-item">
                        <span class="pp-item-text"><strong><?= h($inv['invoice_no']) ?></strong><small><?= h(date('d M Y',strtotime($inv['invoice_date']))) ?> · <?= h(rupees_label($inv['total'])) ?> · <?= $inv['status']==='paid'?'Paid':'Unpaid' ?></small></span>
                        <a class="pp-receipt" href="invoice-print.php?id=<?= (int)$inv['id'] ?>" target="_blank" rel="noopener"><?= icon('download') ?> Invoice</a>
                    </div>
                <?php endforeach; ?>
            </section>
            <?php endif; ?>
            <section class="pp-card pp-how">
                <h3>How to pay</h3>
                <?php if ($howRows): ?>
                    <?php foreach ($howRows as $label=>$value): ?><div class="pp-how-row"><span><?= h($label) ?></span><strong><?= h($value) ?></strong><button type="button" data-pp-copy="<?= h($value) ?>" aria-label="Copy <?= h($label) ?>">Copy</button></div><?php endforeach; ?>
                    <?php if (($payInfo['account_name']??'')!==''): ?><p class="pp-small">Account name: <?= h($payInfo['account_name']) ?></p><?php endif; ?>
                <?php else: ?>
                    <p class="pp-small">Please contact your Bhavi account manager for UPI or bank details.</p>
                <?php endif; ?>
            </section>

            <section class="pp-proof" id="pay-proof">
                <h3>Just made a payment?</h3>
                <p>Upload a screenshot or photo, share a proof link, or enter your payment details.</p>
                <button type="button" class="pp-gold" data-pp-open>Share payment proof</button>
            </section>
        </aside>
    </div>
</div>

<dialog class="pp-dialog pp-image-preview" aria-labelledby="payment-image-title" data-pp-image-preview>
    <div class="pp-image-preview-head">
        <h3 id="payment-image-title">Payment image</h3>
        <button type="button" class="icon-button pp-image-close" aria-label="Close image preview" data-close-dialog autofocus>×</button>
    </div>
    <img alt="Payment proof">
</dialog>

<dialog class="pp-dialog" data-pp-dialog>
    <form method="post" action="client-reuirement.php" enctype="multipart/form-data" data-pp-form>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="submit_requirement">
        <input type="hidden" name="return" value="payments">
        <input type="hidden" name="tasks[0][type]" value="payment">
        <input type="hidden" name="tasks[0][proof_entry]" value="1">
        <h3>Share payment proof</h3>
        <div class="pp-two">
            <label><span>Amount paid (₹)</span><input name="tasks[0][amount]" type="number" min="0.01" max="9999999999.99" step="0.01" inputmode="decimal"></label>
            <label><span>Paid on</span><input name="tasks[0][paid_on]" type="date" max="<?= h(today()) ?>" value="<?= h(today()) ?>"></label>
        </div>
        <label><span>Payment method</span><select name="tasks[0][payment_method]"><option value="">Choose a method</option><option>UPI</option><option>Bank transfer</option><option>Cash</option><option>Cheque</option><option>Card</option><option>Other</option></select></label>
        <label><span>Transaction ID / UTR (optional)</span><input name="tasks[0][transaction_id]" maxlength="120" placeholder="e.g. 4321 8765 0987"></label>
        <label><span>Note (optional)</span><textarea name="tasks[0][note]" rows="2" maxlength="1000"></textarea></label>
        <label class="pp-file"><span>Screenshot, photo or PDF (optional)</span><input type="file" name="task_files_0[]" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf"></label>
        <label><span>Proof link (optional)</span><input type="url" name="tasks[0][proof_url]" maxlength="2048" placeholder="https://"></label>
        <div class="pp-dialog-actions"><button type="button" data-pp-close>Cancel</button><button type="submit" class="is-primary">Send proof</button></div>
    </form>
</dialog>
<script>
(() => {
    const preview = document.querySelector('[data-pp-image-preview]');
    const image = preview.querySelector('img');
    if (typeof preview.showModal === 'function') {
        document.querySelectorAll('.pp-page .payment-image-link').forEach(link => {
            link.setAttribute('aria-haspopup', 'dialog');
            link.addEventListener('click', event => {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                image.src = link.href;
                preview.showModal();
            });
        });
        preview.addEventListener('close', () => {
            if (!preview.open) image.removeAttribute('src');
        });
    }

    const dialog = document.querySelector('[data-pp-dialog]');
    document.querySelector('[data-pp-open]').addEventListener('click', () => dialog.showModal());
    dialog.querySelector('[data-pp-close]').addEventListener('click', () => dialog.close());
    const form = dialog.querySelector('[data-pp-form]');
    form.addEventListener('submit', () => {
        const b = form.querySelector('.is-primary'); b.disabled = true; b.textContent = 'Sending…';
    });
    document.querySelectorAll('[data-pp-copy]').forEach(b => b.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(b.dataset.ppCopy); b.textContent = 'Copied'; setTimeout(() => { b.textContent = 'Copy'; }, 1500); } catch (e) {}
    }));
})();
</script>
<?php page_end(); ?>
