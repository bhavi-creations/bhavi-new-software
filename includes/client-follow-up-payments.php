<?php
$payments = rows('SELECT p.*,u.full_name AS recorded_by,i.payment_id AS image_id FROM client_payments p
    JOIN users u ON u.id=p.created_by LEFT JOIN client_payment_images i ON i.payment_id=p.id
    WHERE p.client_id=? AND p.deleted_at IS NULL ORDER BY p.payment_date,p.id', [$clientId]);
$paymentsById = array_column($payments, null, 'id');
$editPayment = $paymentsById[filter_var($_GET['payment'] ?? null, FILTER_VALIDATE_INT)] ?? [];
$viewPayment = $paymentsById[filter_var($_GET['receipt'] ?? null, FILTER_VALIDATE_INT)] ?? null;
if ((isset($_GET['payment']) && !$editPayment) || (isset($_GET['receipt']) && !$viewPayment)) {
    $error ??= 'Client payment is no longer available.';
}
$paymentLabels = [];
foreach (client_follow_up_payment_slots($payments) as $slot=>$entry) {
    $paymentLabels[$entry['id']] = $slot === 1 ? 'First payment' : 'Second payment';
}
$paymentNumber = 3;
?>
<section class="panel" id="payments">
    <div class="panel-heading">
        <h2>Payments</h2>
        <div class="actions">
            <a href="client-reuirement.php?client=<?= $clientId ?>&amp;show=payment-proofs#payment-proofs">Proofs sent by client</a>
            <a href="admin-add-client.php?id=<?= $clientId ?>">Edit package amount</a>
        </div>
    </div>
    <?php error_message($error); ?>
    <div class="money-summary">
        <div class="money-card"><span>Agreed package</span><strong><?= h(rupees_label($client['payment_total'])) ?></strong></div>
        <div class="money-card"><span>Received</span><strong><?= h(rupees_label($client['paid_amount'])) ?></strong></div>
        <div class="money-card highlight"><span>Balance</span><strong><?= h(rupees_label($client['remaining_amount'])) ?></strong></div>
    </div>
    <details class="simple-details" id="payment-form"<?= $editPayment || $action === 'save_receipt' || ($_GET['add'] ?? '') === '1' ? ' open' : '' ?>>
        <summary><?= $editPayment ? 'Edit payment' : 'Record a payment' ?></summary>
    <form method="post" enctype="multipart/form-data" action="<?= h($sectionUrl('payments', $editPayment ? ['payment'=>$editPayment['id']] : [])) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_receipt">
        <input type="hidden" name="payment_id" value="<?= h($editPayment['id'] ?? '') ?>">
        <input type="hidden" name="payment_request_key" value="<?= h($old('save_receipt', 'payment_request_key', bin2hex(random_bytes(16)))) ?>">
        <div class="fields">
            <div class="field"><label for="payment-date">Date received *</label><input id="payment-date" type="date" name="payment_date" required value="<?= h($old('save_receipt', 'payment_date', $editPayment['payment_date'] ?? '')) ?>"></div>
            <div class="field"><label for="payment-amount">Amount received (₹) *</label><input id="payment-amount" type="number" name="amount" min="0.01" max="9999999999.99" step="0.01" required value="<?= h($old('save_receipt', 'amount', $editPayment['amount'] ?? '')) ?>"></div>
            <div class="field"><label for="payment-method">Payment method</label><input id="payment-method" name="payment_method" maxlength="80" list="payment-methods" value="<?= h($old('save_receipt', 'payment_method', $editPayment['payment_method'] ?? '')) ?>">
                <datalist id="payment-methods"><option value="UPI"><option value="Bank transfer"><option value="Cash"><option value="Cheque"><option value="Card"></datalist>
            </div>
            <div class="field full"><label for="payment-image">Payment screenshot or photo</label>
                <input id="payment-image" type="file" name="payment_image" accept="<?= h(implode(',', array_keys(PAYMENT_IMAGE_TYPES))) ?>">
                <p class="help">Optional. JPG, PNG, WebP or GIF up to 5 MB. The client can view it in their payment history.</p>
                <?php if (!empty($editPayment['image_id'])) payment_image_link((int) $editPayment['id']); ?>
            </div>
        </div>
        <button class="primary" type="submit"><?= $editPayment ? 'Save payment changes' : 'Record payment' ?></button>
        <?php if ($editPayment): ?><a class="button secondary" href="<?= h($sectionUrl('payments')) ?>">Cancel</a><?php endif; ?>
    </form>
    </details>
    <?php if ($viewPayment): ?>
        <section id="payment-details" class="client-record-details" aria-labelledby="payment-details-heading">
            <h3 id="payment-details-heading">Payment details</h3>
            <dl class="details-list">
                <dt>Client</dt><dd><?= h($client['client_name']) ?></dd>
                <dt>Date received</dt><dd><?= h($displayDate($viewPayment['payment_date'])) ?></dd>
                <dt>Amount received</dt><dd><?= h(rupees_label($viewPayment['amount'])) ?></dd>
                <dt>Payment method</dt><dd><?= h($viewPayment['payment_method'] ?: '—') ?></dd>
                <dt>Date payment started</dt><dd><?= h($displayDate($viewPayment['initiated_on'])) ?></dd>
                <dt>Payment notes</dt><dd><?= nl2br(h($viewPayment['payment_note'] ?: '—')) ?></dd>
                <dt>Recorded by</dt><dd><?= h($viewPayment['recorded_by']) ?></dd>
                <?php if ($viewPayment['image_id']): ?>
                    <dt>Payment screenshot or photo</dt><dd><?php payment_image_link((int) $viewPayment['id']); ?></dd>
                <?php endif; ?>
            </dl>
        </section>
    <?php endif; ?>
    <?php if ($payments): ?>
        <div class="table-scroll"><table>
            <thead><tr><th>Payment</th><th>Started</th><th>Received</th><th>Amount</th><th>Method</th><th>Notes</th><th>Image</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($payments as $payment): $paymentId = (int) $payment['id']; ?>
                    <tr>
                        <td><?= h($paymentLabels[$payment['id']] ?? 'Payment '.($paymentNumber++)) ?></td>
                        <td><?= h($displayDate($payment['initiated_on'])) ?></td><td><?= h($displayDate($payment['payment_date'])) ?></td>
                        <td><?= h(rupees_label($payment['amount'])) ?></td><td><?= h($payment['payment_method'] ?: '—') ?></td><td><?= nl2br(h($payment['payment_note'])) ?></td>
                        <td><?php if ($payment['image_id']): payment_image_link((int) $payment['id']); else: ?>—<?php endif; ?></td>
                        <td><div class="payment-actions">
                            <a class="icon-button" href="<?= h($sectionUrl('payments', ['receipt'=>$paymentId], false).'#payment-details') ?>" title="View payment" aria-label="View payment"><?= icon('eye') ?></a>
                            <a class="icon-button" href="<?= h($sectionUrl('payments', ['payment'=>$paymentId], false).'#payment-form') ?>" title="Edit payment" aria-label="Edit payment"><?= icon('edit') ?></a>
                            <form method="post" action="<?= h($sectionUrl('payments')) ?>" class="inline-form" data-confirm="Delete this payment and recalculate the client balance?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_receipt">
                                <input type="hidden" name="payment_id" value="<?= $paymentId ?>">
                                <button type="submit" class="icon-button danger" title="Delete payment" aria-label="Delete payment"><?= icon('delete') ?></button>
                            </form>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php else: ?><p class="muted">No payments recorded yet.</p><?php endif; ?>
</section>
