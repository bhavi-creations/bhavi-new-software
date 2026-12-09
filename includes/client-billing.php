<?php

const CLIENT_BILLING = ['monthly'=>'Monthly retainer', 'one_time'=>'One-time project', 'quarterly'=>'Quarterly'];
const CLIENT_BILLING_STATUSES = ['received'=>'Received', 'pending'=>'Pending', 'other'=>'Other'];

function client_billing_status($status): ?string
{
    if ($status === '' || $status === null) return null;
    if (!is_string($status) || !isset(CLIENT_BILLING_STATUSES[$status])) {
        throw new InvalidArgumentException('Choose a valid billing status.');
    }
    return $status;
}

function client_billing_entries_input($input): array
{
    if (!is_array($input)) throw new InvalidArgumentException('Enter valid billing entries.');
    $entries = [];
    foreach ($input as $entry) {
        if (!is_array($entry)) throw new InvalidArgumentException('Enter a valid billing entry.');
        $fields = [];
        foreach (['starting_date'=>10, 'billing_status'=>20, 'package'=>255, 'billing_cycle'=>20, 'team_notes'=>5000] as $field=>$limit) {
            $value = $entry[$field] ?? '';
            if (!is_string($value) || mb_strlen(trim($value)) > $limit) {
                throw new InvalidArgumentException('Check the date, project name, billing cycle, status and notes for each billing entry.');
            }
            $fields[$field] = trim($value);
        }
        $fields['amount'] = client_amount_input($entry['amount'] ?? '', 'billing entry amount');
        $fields['billing_status'] = client_billing_status($fields['billing_status']);
        $fields['billing_cycle'] = $fields['billing_cycle'] ?: 'monthly';
        if (!isset(CLIENT_BILLING[$fields['billing_cycle']])) throw new InvalidArgumentException('Choose a valid billing cycle.');
        if ($fields['starting_date'] === '' && $fields['billing_status'] === null && $fields['package'] === '' &&
            $fields['billing_cycle'] === 'monthly' && $fields['team_notes'] === '' && $fields['amount'] === null) continue;
        $fields['starting_date'] = date_input('starting_date', $fields);
        $entries[] = $fields;
    }
    return $entries;
}

function render_client_billing_fields(array $values, string $prefix = '', bool $requireDate = false, bool $requireAmount = false): void
{
    $primary = $prefix === '';
    $name = static fn(string $field): string => $primary ? $field : $prefix.'['.$field.']';
    $value = static fn(string $field): string => is_string($values[$field] ?? null) ? $values[$field] : '';
    $status = $value('billing_status');
    $amountName = $primary ? 'payment_total' : $name('amount');
    $amount = is_scalar($values['amount'] ?? null) ? (string) $values['amount'] : '';
    ?>
    <?php if (!$primary): ?><fieldset class="cl-billing-entry" data-billing-entry><legend>Billing entry</legend><?php endif; ?>
    <div class="cl-billing-date-status">
        <label>Date<input <?= $primary ? 'id="starting_date" ' : '' ?>name="<?= h($name('starting_date')) ?>" type="date" value="<?= h($value('starting_date')) ?>"<?= $requireDate ? ' required' : '' ?>></label>
        <label>Billing status<select name="<?= h($name('billing_status')) ?>">
            <option value="">Choose a status</option>
            <?php foreach (CLIENT_BILLING_STATUSES as $key=>$label): ?>
                <option value="<?= h($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Amount (₹)<input <?= $primary ? 'id="payment_total"' : '' ?>name="<?= h($amountName) ?>" type="number" min="0" max="9999999999.99" step="0.01" placeholder="₹ 0" value="<?= h($amount) ?>"<?= $primary && $requireAmount ? ' required' : '' ?>></label>
    </div>
    <label class="cl-notes">Notes for the team<textarea name="<?= h($name('team_notes')) ?>" maxlength="5000" rows="3" placeholder="Brand guidelines, preferred colours, posting schedule, special instructions…"><?= h($value('team_notes')) ?></textarea></label>
    <?php if (!$primary): ?>
        <?php if ($value('package') !== ''): ?>
            <input type="hidden" name="<?= h($name('package')) ?>" value="<?= h($value('package')) ?>">
        <?php endif; ?>
        <?php if (isset(CLIENT_BILLING[$value('billing_cycle')])): ?>
            <input type="hidden" name="<?= h($name('billing_cycle')) ?>" value="<?= h($value('billing_cycle')) ?>">
        <?php endif; ?>
        <button type="button" class="emp-link-btn" data-remove-billing-entry>Remove billing entry</button>
    </fieldset>
    <?php endif; ?>
    <?php
}
