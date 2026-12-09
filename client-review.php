<?php
require_once __DIR__.'/includes/client-portal.php';
require_once __DIR__.'/includes/client-reviews.php';

$client = own_client(true);
$user = current_user();
// One review a month: only for the current month, and only once. Earlier reviews stay in the history.
$month = date('Y-m');
$nextMonthLabel = date('F Y', strtotime('first day of next month'));
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $_POST['review_month'] = $month;
        db()->beginTransaction();
        if (one('SELECT client_id FROM client_monthly_reviews WHERE client_id=? AND review_month=? FOR UPDATE', [$client['id'], $month . '-01'])) {
            throw new InvalidArgumentException('You already gave your review for ' . date('F Y') . '. You can give your next review in ' . $nextMonthLabel . '.');
        }
        [$month, $changed] = save_client_review((int) $client['id'], (int) $user['id']);
        if ($changed) {
            $title = mb_substr('Client review · '.$client['client_name'], 0, 200);
            $message = 'Review for '.date('F Y', strtotime($month.'-01')).'. Open Client Payments & Reviews to read it.';
            query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message)
                SELECT id,?,'general',?,? FROM users WHERE role='admin' AND account_status='active' AND deleted_at IS NULL",
                [$user['id'], $title, $message]);
        }
        db()->commit();
        flash('Your review was shared with the Managing Director.');
        redirect('client-review.php');
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = mutation_error($exception);
    }
}
$reviews = rows(CLIENT_SUBMITTED_REVIEWS.' ORDER BY r.review_month DESC', [$client['id']]);
$review = array_column($reviews, null, 'review_month')[$month.'-01'] ?? null;
$value = static fn(string $key, string $fallback = ''): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : $fallback;
page_start('Review', 'client-review.php');
error_message($error);
?>
<section class="panel">
    <h2>Review for <?= h(date('F Y')) ?></h2>
    <?php if ($review): ?>
        <div class="alert success" role="status">Thank you! You already gave your review for <?= h(date('F Y')) ?>. You can give your next review in <?= h($nextMonthLabel) ?>.</div>
        <dl class="details-list">
            <dt>Rating</dt><dd><?= h(rtrim(rtrim($review['score'], '0'), '.')) ?>%</dd>
            <dt>Feedback</dt><dd><?= nl2br(h($review['feedback'] ?: '—')) ?></dd>
        </dl>
    <?php else: ?>
        <p>Share your rating and feedback for this month's work with the Managing Director. You can give one review each month.</p>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="review_month" value="<?= h($month) ?>">
            <div class="fields">
                <div class="field"><label for="review-score">Rating out of 100%</label><input id="review-score" name="score" type="number" min="0" max="100" step="0.01" required value="<?= h($value('score')) ?>"></div>
                <div class="field full"><label for="review-feedback">Feedback</label><textarea id="review-feedback" name="feedback" rows="4" maxlength="1000"><?= h($value('feedback')) ?></textarea></div>
            </div>
            <button class="primary" type="submit">Submit review</button>
        </form>
    <?php endif; ?>
</section>
<?php if ($reviews): ?>
    <section class="panel">
        <h2>Review history</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Month</th><th>Rating</th><th>Feedback</th></tr></thead>
            <tbody><?php foreach ($reviews as $item): ?>
                <tr>
                    <td><?= h(date('F Y', strtotime($item['review_month']))) ?></td>
                    <td><?= h(rtrim(rtrim($item['score'], '0'), '.')) ?>%</td>
                    <td><?= nl2br(h($item['feedback'])) ?></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </section>
<?php endif; ?>
<?php page_end(); ?>
