<?php
require_once __DIR__.'/includes/client-portal.php';
require_once __DIR__.'/includes/client-reviews.php';

$client = own_client(true);
$user = current_user();
$month = client_month()->format('Y-m');
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $requestedMonth = $_POST['review_month'] ?? '';
        if (is_string($requestedMonth) && $requestedMonth > date('Y-m')) {
            throw new InvalidArgumentException('Choose this month or a previous month.');
        }
        db()->beginTransaction();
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
        redirect('client-review.php?month='.$month);
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = mutation_error($exception);
    }
}
$reviews = rows(CLIENT_SUBMITTED_REVIEWS.' ORDER BY r.review_month DESC', [$client['id']]);
$review = array_column($reviews, null, 'review_month')[$month.'-01'] ?? [];
$value = static fn(string $key, string $fallback = ''): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : ($review[$key] ?? $fallback);
page_start('Review', 'client-review.php');
error_message($error);
?>
<section class="panel">
    <h2>Review your monthly work</h2>
    <p>Share your rating and feedback with the Managing Director.</p>
    <form method="post">
        <?= csrf_field() ?>
        <div class="fields">
            <div class="field"><label for="review-month">Month</label><input id="review-month" name="review_month" type="month" max="<?= h(date('Y-m')) ?>" required value="<?= h(is_string($_POST['review_month'] ?? null) ? $_POST['review_month'] : $month) ?>"></div>
            <div class="field"><label for="review-score">Rating out of 100%</label><input id="review-score" name="score" type="number" min="0" max="100" step="0.01" required value="<?= h($value('score')) ?>"></div>
            <div class="field full"><label for="review-feedback">Feedback</label><textarea id="review-feedback" name="feedback" rows="4" maxlength="1000"><?= h($value('feedback')) ?></textarea></div>
        </div>
        <button class="primary" type="submit">Save review</button>
    </form>
</section>
<?php if ($reviews): ?>
    <section class="panel">
        <h2>Review history</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Month</th><th>Rating</th><th>Feedback</th><th>Action</th></tr></thead>
            <tbody><?php foreach ($reviews as $item): ?>
                <tr>
                    <td><?= h(date('F Y', strtotime($item['review_month']))) ?></td>
                    <td><?= h(rtrim(rtrim($item['score'], '0'), '.')) ?>%</td>
                    <td><?= nl2br(h($item['feedback'])) ?></td>
                    <td><a href="?month=<?= h(substr($item['review_month'], 0, 7)) ?>">Open review</a></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </section>
<?php endif; ?>
<?php page_end(); ?>
