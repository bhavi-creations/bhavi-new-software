<?php
require_once __DIR__.'/layout.php';
require_once __DIR__.'/finance.php';
function own_client(bool $allowPost = false): array {
    $user=require_roles(['client']);
    $methods = $allowPost ? ['GET','HEAD','POST'] : ['GET','HEAD'];
    if (!in_array($_SERVER['REQUEST_METHOD'], $methods, true)) fail(405,'Method not allowed.');
    $client=one('SELECT * FROM clients WHERE user_id=? AND deleted_at IS NULL AND is_active=1',[$user['id']]);
    if (!$client) fail(403,'Your client account is unavailable.');
    return $client;
}
function client_month(): DateTimeImmutable {
    $value=$_GET['month']??date('Y-m');
    $month=is_string($value)?DateTimeImmutable::createFromFormat('!Y-m',$value):false;
    if (!$month || $month->format('Y-m')!==$value) fail(400,'Choose a valid month.');
    return $month;
}
function client_month_reports(int $id, DateTimeImmutable $month): array {
    return rows('SELECT * FROM client_work_reports WHERE client_id=? AND report_date>=? AND report_date<? ORDER BY report_date,id',[$id,$month->format('Y-m-d'),$month->modify('+1 month')->format('Y-m-d')]);
}
function client_review_card(?array $review, DateTimeImmutable $month, bool $dashboard = false): void
{
    $score = $review === null ? null : rtrim(rtrim($review['score'], '0'), '.');
    $reviewMonth = $review ? new DateTimeImmutable($review['review_month']) : $month;
    ?>
    <section class="client-review-card" id="monthly-review" aria-labelledby="monthly-review-heading">
        <div class="client-review-heading">
            <div><h2 id="monthly-review-heading">Monthly client review</h2><p><?= h($reviewMonth->format('F Y')) ?></p></div>
            <a href="client-review.php?month=<?= h(($dashboard ? $month : $reviewMonth)->format('Y-m')) ?>"><?= $review ? 'Open reviews' : 'Write a review' ?></a>
        </div>
        <?php if ($score === null): ?>
            <p>No review recorded for this month yet.</p>
        <?php else: ?>
            <div class="client-review-score">
                <strong><?= h($score) ?>%</strong>
                <progress value="<?= h($score) ?>" max="100" aria-label="Score given by you"><?= h($score) ?>%</progress>
                <span>out of 100%</span>
            </div>
            <?php if ($review['feedback'] !== ''): ?><p><?= nl2br(h($review['feedback'])) ?></p><?php endif; ?>
        <?php endif; ?>
    </section>
    <?php
}
function client_progress(array $client,array $reports): void {
    $done=[]; foreach ($reports as $report) if ($report['uploaded_at']) $done[$report['work_type']]=($done[$report['work_type']]??0)+1;
    ?><div class="cp-progress-grid"><?php foreach (['reel'=>['monthly_reels','Reels'],'poster'=>['monthly_posters','Posters'],'carousel'=>['monthly_carousels','Carousels']] as $type=>$spec): $target=(int)$client[$spec[0]]; $count=$done[$type]??0; ?><article class="panel cp-progress"><span class="cp-eyebrow"><?= $spec[1] ?></span><p class="cp-count"><?= $count ?><small> / <?= $target ?></small></p><progress value="<?= min($count,max(1,$target)) ?>" max="<?= max(1,$target) ?>" aria-label="<?= $spec[1] ?> completed"></progress><div class="cp-progress-caption"><span><?= $count ?> completed</span><strong><?= max(0,$target-$count) ?> remaining</strong></div></article><?php endforeach; ?></div><?php
}
function client_payment_summary(array $client): void {
    ?><div class="cp-progress-grid" aria-label="Client payments"><?php foreach (['payment_total'=>'Total agreed amount','paid_amount'=>'Amount paid','remaining_amount'=>'Balance remaining'] as $key=>$label): ?><article class="panel cp-payment <?= $key==='remaining_amount'?'cp-balance':'' ?>"><span class="cp-eyebrow"><?= $label ?></span><strong><?= h(money_label($client[$key])) ?></strong></article><?php endforeach; ?></div><?php
}
function client_report_fields(array $report): array {
    $fields=['Work'=>$report['title']?:'Untitled work','Type'=>ucfirst($report['work_type']),'Content source'=>$report['content_source']==='client'?'Client sent footage':($report['content_source']==='own'?'Own content':'Not updated')];
    $fields['Reviews received']=(string)($report['reviews_received']??0);
    $fields['Replies sent']=(string)($report['replies_sent']??0);
    foreach (['received_at'=>'Content received / collected','started_at'=>'Work started','sent_at'=>'Sent on WhatsApp','approved_at'=>'Client approval','uploaded_at'=>'Social media upload'] as $key=>$label) $fields[$label]=$report[$key]?(new DateTimeImmutable($report[$key]))->format('d M Y, h:i A'):'Not updated';
    $fields['Social media / uploaded by']=$report['platform']?:'Not updated'; $fields['Remarks / changes']=$report['remarks']?:'No remarks';
    return $fields;
}
