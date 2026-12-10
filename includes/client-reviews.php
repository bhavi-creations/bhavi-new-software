<?php
require_once __DIR__.'/finance.php';

const CLIENT_REVIEW_AUTHORS = "FROM client_monthly_reviews r JOIN users u ON u.id=r.updated_by AND u.role='client'";
const CLIENT_SUBMITTED_REVIEWS = 'SELECT r.review_month,r.score,r.feedback,r.updated_at,u.full_name AS reviewer_name '.CLIENT_REVIEW_AUTHORS.' WHERE r.client_id=?';
const ALL_CLIENT_SUBMITTED_REVIEWS = 'SELECT r.client_id,c.client_name,c.phone,r.review_month,r.score,r.feedback '.CLIENT_REVIEW_AUTHORS.'
    JOIN clients c ON c.id=r.client_id WHERE c.deleted_at IS NULL ORDER BY r.updated_at DESC,r.review_month DESC,c.id';

function render_client_review_list(array $reviews, bool $preview = false): void
{
    if (!$reviews): ?>
        <p class="muted">No client reviews submitted yet.</p>
    <?php return; endif; ?>
    <div class="table-scroll"><table>
        <thead><tr><th>Client</th><th>Month</th><th>Score</th><th>Feedback</th><?php if (!$preview): ?><th>Actions</th><?php endif; ?></tr></thead>
        <tbody>
            <?php foreach ($reviews as $review): $month = substr($review['review_month'], 0, 7); ?>
                <tr>
                    <td>
                        <a href="client-follow-ups.php?client=<?= (int) $review['client_id'] ?>&amp;section=reviews#review-<?= h($month) ?>"><?= h($review['client_name']) ?></a>
                        <?php if (!$preview && $review['phone']): ?><br><small class="muted"><?= h($review['phone']) ?></small><?php endif; ?>
                    </td>
                    <td><?= h(date('F Y', strtotime($review['review_month']))) ?></td>
                    <td><?= h(rtrim(rtrim($review['score'], '0'), '.')) ?>%</td>
                    <td class="wrap"><?= nl2br(h($preview ? mb_strimwidth($review['feedback'], 0, 180, '…') : $review['feedback'])) ?></td>
                    <?php if (!$preview): ?><td><?php render_client_review_actions((int) $review['client_id'], $month); ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
}

function render_client_review_actions(int $clientId, string $month): void
{
    $url = 'client-follow-ups.php?client='.$clientId.'&section=reviews';
    ?>
    <div class="review-actions">
        <a class="icon-button" href="<?= h($url.'&review='.$month.'#review-details') ?>" title="View review" aria-label="View review"><?= icon('eye') ?></a>
        <a class="icon-button" href="<?= h($url.'&edit_review='.$month.'#review-details') ?>" title="Edit review" aria-label="Edit review"><?= icon('edit') ?></a>
        <form method="post" action="<?= h($url.'#reviews') ?>" class="inline-form" data-confirm="Delete this client review?">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_client_review">
            <input type="hidden" name="review_month" value="<?= h($month) ?>">
            <button type="submit" class="icon-button danger" title="Delete review" aria-label="Delete review"><?= icon('delete') ?></button>
        </form>
    </div>
    <?php
}

function client_review_month_input(): string
{
    $month = $_POST['review_month'] ?? '';
    if (!is_string($month) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) {
        throw new InvalidArgumentException('Choose a valid review month.');
    }
    return $month;
}

function client_review_input(): array
{
    $score = $_POST['score'] ?? '';
    if (!is_string($score) || !preg_match('/^[0-9]{1,3}(\.[0-9]{1,2})?$/D', $score) || (float) $score > 100) {
        throw new InvalidArgumentException('Enter a review score from 0 to 100%.');
    }
    return [$score, optional_text('feedback', 1000)];
}

function save_client_review(int $clientId, int $authorId): array
{
    $month = client_review_month_input();
    [$score, $feedback] = client_review_input();
    $changed = query('INSERT INTO client_monthly_reviews (client_id,review_month,score,feedback,updated_by) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE score=VALUES(score),feedback=VALUES(feedback),updated_by=VALUES(updated_by)',
        [$clientId, $month.'-01', $score, $feedback, $authorId])->rowCount();
    return [$month, $changed > 0];
}

function edit_client_submitted_review(int $clientId, string $month): void
{
    [$score, $feedback] = client_review_input();
    $key = [$clientId, $month.'-01'];
    $changed = query("UPDATE client_monthly_reviews SET score=?,feedback=? WHERE client_id=? AND review_month=?
        AND updated_by IN (SELECT id FROM users WHERE role='client')", [$score, $feedback, ...$key])->rowCount();
    if (!$changed && !one(CLIENT_SUBMITTED_REVIEWS.' AND r.review_month=?', $key)) {
        throw new InvalidArgumentException('Client review is no longer available.');
    }
}
