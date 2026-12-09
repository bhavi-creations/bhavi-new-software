<?php
$showPayments = $section === 'payments';
$search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 150) : '';
$records = $showPayments
    ? rows('SELECT id,client_name,phone,payment_total,paid_amount,remaining_amount FROM clients WHERE deleted_at IS NULL ORDER BY client_name,id')
    : rows(ALL_CLIENT_SUBMITTED_REVIEWS);
if ($search !== '') {
    $number = preg_match('/^[0-9+().\s-]+$/D', $search) ? preg_replace('/\D+/', '', $search) : '';
    $records = array_filter($records, static fn(array $record): bool =>
        mb_stripos($record['client_name'], $search) !== false ||
        ($number !== '' && str_contains(preg_replace('/\D+/', '', (string) $record['phone']), $number))
    );
}
$searchId = $showPayments ? 'client-payment-search' : 'client-review-search';
?>
<section class="panel" id="<?= h($section) ?>">
    <h2><?= $showPayments ? 'Payments' : 'Reviews' ?></h2>
    <form class="filters" method="get" action="client-follow-ups.php">
        <input type="hidden" name="view" value="clients">
        <input type="hidden" name="section" value="<?= h($section) ?>">
        <div class="field">
            <label for="<?= h($searchId) ?>"><?= $showPayments ? 'Search clients' : 'Search client reviews' ?></label>
            <input id="<?= h($searchId) ?>" name="q" type="search" maxlength="150" value="<?= h($search) ?>" placeholder="Client name or phone number">
        </div>
        <button class="primary" type="submit">Search</button>
        <?php if ($search !== ''): ?><a class="button secondary" href="client-follow-ups.php?view=clients&amp;section=<?= h($section) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($search !== '' && !$records): ?>
        <p class="muted"><?= $showPayments ? 'No clients match that name or phone number.' : 'No reviews match that client name or phone number.' ?></p>
    <?php elseif ($showPayments): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Client</th><th>Agreed total</th><th>Paid</th><th>Balance due</th><th>Actions</th></tr></thead>
            <tbody>
                <?php if (!$records) empty_row(5, 'No clients added yet.'); ?>
                <?php foreach ($records as $record):
                    $paymentsUrl = 'client-follow-ups.php?client='.(int) $record['id'].'&section=payments';
                ?>
                    <tr>
                        <td><strong><?= h($record['client_name']) ?></strong><?php if ($record['phone']): ?><br><small class="muted"><?= h($record['phone']) ?></small><?php endif; ?></td>
                        <td><?= h(rupees_label($record['payment_total'])) ?></td>
                        <td><?= h(rupees_label($record['paid_amount'])) ?></td>
                        <td><strong><?= h(rupees_label($record['remaining_amount'])) ?></strong></td>
                        <td><div class="payment-actions">
                            <a class="button secondary" href="<?= h($paymentsUrl.'#payments') ?>">View payments</a>
                            <a class="button" href="<?= h($paymentsUrl.'&add=1#payment-form') ?>">Add payment</a>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: render_client_review_list($records); endif; ?>
</section>
