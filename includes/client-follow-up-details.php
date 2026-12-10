<?php
$followUp = one('SELECT * FROM client_follow_ups WHERE client_id=?', [$clientId]);
$lead = one('SELECT * FROM client_references WHERE new_client_id=?', [$clientId]);
$visit = client_follow_up_visit($clientId);
$serviceLabels = array_intersect_key(CLIENT_SERVICES, array_flip(explode(',', (string) $client['services'])));
$serviceLabels += array_intersect_key(CLIENT_DEVELOPMENT_SERVICES, client_development_services($client));
$formAction = $action === 'save_requirement' ? 'save_requirement' : 'save_follow_up';
$value = static fn(string $key, $saved = ''): string => $old($formAction, $key, $saved);

$referringClients = array_column($clientList, null, 'id');
unset($referringClients[$clientId]);
if (!empty($lead['referrer_client_id']) && !isset($referringClients[$lead['referrer_client_id']])) {
    $referringClients[$lead['referrer_client_id']] = ['id'=>$lead['referrer_client_id'], 'client_name'=>$lead['referrer_name']];
}
$marketing = array_column(client_marketing_team(), null, 'id');
$referringMarketing = $marketing;
if (!empty($lead['referrer_employee_id']) && !isset($referringMarketing[$lead['referrer_employee_id']])) {
    $referringMarketing[$lead['referrer_employee_id']] = ['id'=>$lead['referrer_employee_id'], 'full_name'=>$lead['referrer_name'], 'display_name'=>$lead['referrer_name']];
}
$employees = array_column(rows("SELECT id,full_name FROM users WHERE role='employee' AND account_status='active' AND deleted_at IS NULL ORDER BY full_name,id"), null, 'id');
if (!empty($visit['employee_id']) && !isset($employees[$visit['employee_id']])) {
    $employees[$visit['employee_id']] = ['id'=>$visit['employee_id'], 'full_name'=>$visit['employee_name']];
}

$leadSources = CLIENT_FOLLOW_UP_LEAD_SOURCES;
if (($lead['source'] ?? '') === 'other') $leadSources['other'] = CLIENT_LEAD_SOURCES['other'];
$leadSource = $value('lead_source', $lead['source'] ?? '');
$attendeeLabels = ['employee'=>'Employee', 'marketing'=>'Marketing person', 'manual'=>'Type a name'];
$savedEmployee = $visit['employee_id'] ?? '';
$savedAttendeeType = $savedEmployee ? (isset($marketing[$savedEmployee]) ? 'marketing' : 'employee') : (!empty($visit['visitor_name']) ? 'manual' : '');
$attendeeType = $value('attendee_type', $savedAttendeeType);
$referenceName = ($lead['source'] ?? '') === 'reference' ? $lead['referrer_name'] : '';
$savedSource = $lead['source'] ?? '';
$referrerLabel = match ($savedSource) {
    'client' => 'Referring client',
    'reference' => 'Reference name',
    'marketing' => 'Marketing person who brought the lead',
    default => null,
};
$savedDetails = [
    'Lead source' => CLIENT_LEAD_SOURCES[$savedSource] ?? ($lead['referrer_name'] ?? ''),
];
if ($referrerLabel) $savedDetails[$referrerLabel] = $lead['referrer_name'];
$savedDetails += [
    'Client requirements' => $followUp['requirement'] ?? '',
    'Date the client asked us to come' => isset($visit['requested_on']) ? $displayDate($visit['requested_on']) : '',
    'Date we visited' => isset($visit['visited_on']) ? $displayDate($visit['visited_on']) : '',
    'Who attended' => $visit['employee_name'] ?? '',
    'Attendee name (manual entry)' => $visit['visitor_name'] ?? '',
    'Services the client took' => $followUp['services_taken'] ?? '',
    'Our quoted price' => isset($followUp['quoted_price']) ? rupees_label($followUp['quoted_price']) : '',
    'Client’s offered price' => isset($followUp['client_offer']) ? rupees_label($followUp['client_offer']) : '',
    'Lead notes' => $lead['note'] ?? '',
];
$savedDetails = array_filter($savedDetails, static fn(string $entry): bool => $entry !== '');
$editingFollowUp = $action === $formAction;
$payments = rows('SELECT p.*,i.payment_id AS image_id FROM client_payments p LEFT JOIN client_payment_images i ON i.payment_id=p.id
    WHERE p.client_id=? AND p.deleted_at IS NULL ORDER BY p.payment_date,p.id', [$clientId]);
$paymentSlots = client_follow_up_payment_slots($payments);
?>
<section class="panel" id="requirement">
    <h2>Client follow-up details</h2>
    <?php if (!$receiptSlot) error_message($error); ?>
    <?php if ($savedDetails): ?>
        <dl class="details-list" aria-label="Saved follow-up details">
            <?php foreach ($savedDetails as $label=>$entry): ?>
                <dt><?= h($label) ?></dt><dd><?= h($entry) ?></dd>
            <?php endforeach; ?>
            <dt>Agreed package price</dt><dd><?= h(rupees_label(client_package_amount($client))) ?></dd>
        </dl>
    <?php endif; ?>
    <details class="simple-details"<?= !$savedDetails || $editingFollowUp ? ' open' : '' ?>>
        <summary><?= $savedDetails ? 'Edit follow-up details' : 'Add follow-up details' ?></summary>
    <form method="post" action="<?= h($sectionUrl('requirement')) ?>" data-follow-up-details>
        <?= csrf_field() ?><input type="hidden" name="action" value="save_follow_up">
        <div class="fields">
            <div class="field">
                <label for="follow-up-lead">Lead source</label>
                <select id="follow-up-lead" name="lead_source" data-follow-up-choice>
                    <option value="">Choose a source</option>
                    <?php foreach ($leadSources as $key=>$label): ?>
                        <option value="<?= h($key) ?>"<?= $leadSource === $key ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field" data-follow-up-for="lead_source" data-follow-up-value="client"<?= $leadSource === 'client' ? '' : ' hidden' ?>>
                <label for="follow-up-referring-client">Referring client</label>
                <select id="follow-up-referring-client" name="referrer_client_id"<?= $leadSource === 'client' ? ' required' : ' disabled' ?>>
                    <option value="">Choose a client</option><?= options($referringClients, 'client_name', $value('referrer_client_id', $lead['referrer_client_id'] ?? '')) ?>
                </select>
            </div>
            <div class="field" data-follow-up-for="lead_source" data-follow-up-value="reference"<?= $leadSource === 'reference' ? '' : ' hidden' ?>>
                <label for="follow-up-reference">Reference name</label>
                <input id="follow-up-reference" name="referrer_name" maxlength="150" value="<?= h($value('referrer_name', $referenceName)) ?>"<?= $leadSource === 'reference' ? ' required' : ' disabled' ?>>
            </div>
            <div class="field" data-follow-up-for="lead_source" data-follow-up-value="marketing"<?= $leadSource === 'marketing' ? '' : ' hidden' ?>>
                <label for="follow-up-marketing-lead">Marketing person who brought the lead</label>
                <select id="follow-up-marketing-lead" name="referrer_employee_id"<?= $leadSource === 'marketing' ? ' required' : ' disabled' ?>>
                    <option value=""><?= $referringMarketing ? 'Choose a marketing person' : 'No marketing people available' ?></option>
                    <?= options($referringMarketing, 'display_name', $value('referrer_employee_id', $lead['referrer_employee_id'] ?? '')) ?>
                </select>
            </div>
            <div class="field full"><label for="requirement-text">Client requirements</label><textarea id="requirement-text" name="requirement" rows="3" maxlength="5000"><?= h($value('requirement', $followUp['requirement'] ?? '')) ?></textarea></div>
            <div class="field"><label for="requested-on">Date the client asked us to come</label><input id="requested-on" type="date" name="requested_on" value="<?= h($value('requested_on', $visit['requested_on'] ?? '')) ?>"></div>
            <div class="field"><label for="visited-on">Date we visited</label><input id="visited-on" type="date" name="visited_on" value="<?= h($value('visited_on', $visit['visited_on'] ?? '')) ?>"></div>
            <div class="field"><label for="follow-up-attendee">Who went to the client meeting?</label>
                <select id="follow-up-attendee" name="attendee_type" data-follow-up-choice>
                    <option value="">Choose how to enter the attendee</option>
                    <?php foreach ($attendeeLabels as $key=>$label): ?>
                        <option value="<?= h($key) ?>"<?= $attendeeType === $key ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field" data-follow-up-for="attendee_type" data-follow-up-value="employee"<?= $attendeeType === 'employee' ? '' : ' hidden' ?>>
                <label for="follow-up-employee">Employee who attended</label>
                <select id="follow-up-employee" name="employee_id"<?= $attendeeType === 'employee' ? ' required' : ' disabled' ?>>
                    <option value="">Choose an employee</option><?= options($employees, 'full_name', $value('employee_id', $savedEmployee)) ?>
                </select>
            </div>
            <div class="field" data-follow-up-for="attendee_type" data-follow-up-value="marketing"<?= $attendeeType === 'marketing' ? '' : ' hidden' ?>>
                <label for="follow-up-meeting-marketing">Marketing person who attended</label>
                <select id="follow-up-meeting-marketing" name="meeting_marketing_id"<?= $attendeeType === 'marketing' ? ' required' : ' disabled' ?>>
                    <option value=""><?= $marketing ? 'Choose a marketing person' : 'No marketing people available' ?></option>
                    <?= options($marketing, 'display_name', $value('meeting_marketing_id', $savedEmployee)) ?>
                </select>
            </div>
            <div class="field">
                <label for="follow-up-visitor">Attendee name (manual entry)</label>
                <input id="follow-up-visitor" name="visitor_name" maxlength="150" value="<?= h($value('visitor_name', $visit['visitor_name'] ?? '')) ?>"<?= $attendeeType === 'manual' ? ' required' : '' ?>>
            </div>
            <div class="field full"><label for="services-taken">Services the client took</label><textarea id="services-taken" name="services_taken" rows="2" maxlength="1000"><?= h($value('services_taken', $followUp['services_taken'] ?? implode(', ', $serviceLabels))) ?></textarea></div>
        </div>
        <details class="simple-details"<?= $editingFollowUp ? ' open' : '' ?>>
            <summary>Package pricing and lead notes</summary>
            <div class="fields">
                <div class="field"><label for="quoted-price">Our quoted price (₹)</label><input id="quoted-price" name="quoted_price" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($value('quoted_price', $followUp['quoted_price'] ?? '')) ?>"></div>
                <div class="field"><label for="client-offer">Client’s offered price (₹)</label><input id="client-offer" name="client_offer" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($value('client_offer', $followUp['client_offer'] ?? '')) ?>"></div>
                <div class="field full"><label for="follow-up-lead-note">Lead notes</label><textarea id="follow-up-lead-note" name="lead_note" rows="2" maxlength="500"><?= h($value('lead_note', $lead['note'] ?? '')) ?></textarea></div>
            </div>
            <p>Agreed package price <strong><?= h(rupees_label(client_package_amount($client))) ?></strong> · <a href="admin-add-client.php?id=<?= $clientId ?>#client-intake">Edit agreed price</a></p>
        </details>
        <button class="primary" type="submit">Save follow-up details</button>
    </form>
    </details>
</section>

<section class="panel" id="follow-up-payments">
    <div class="panel-heading">
        <h2>Payments</h2>
        <a href="<?= h($sectionUrl('payments', [], false)) ?>">Payment history</a>
    </div>
    <datalist id="follow-up-payment-methods"><option value="UPI"><option value="Bank transfer"><option value="Cash"><option value="Cheque"><option value="Card"></datalist>
    <div class="fields follow-up-payment-grid">
        <?php foreach ([1=>'First payment', 2=>'Second payment'] as $slot=>$label):
            $payment = $paymentSlots[$slot] ?? [];
            $paymentValue = static fn(string $key, $saved = ''): string => $receiptSlot === $slot ? $old('save_receipt', $key, $saved) : (string) $saved;
        ?>
        <form method="post" enctype="multipart/form-data" action="<?= h($sectionUrl('requirement', [], false)) ?>#follow-up-payments">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_receipt">
            <input type="hidden" name="payment_slot" value="<?= $slot ?>">
            <input type="hidden" name="payment_id" value="<?= h($payment['id'] ?? '') ?>">
            <input type="hidden" name="payment_request_key" value="<?= h($paymentValue('payment_request_key', bin2hex(random_bytes(16)))) ?>">
            <fieldset>
                <legend><?= h($label) ?></legend>
                <?php if ($receiptSlot === $slot) error_message($error); ?>
                <?php if ($payment): ?>
                    <dl class="details-list" aria-label="Saved <?= h(strtolower($label)) ?>">
                        <dt>Date received</dt><dd><?= h($displayDate($payment['payment_date'])) ?></dd>
                        <dt>Amount</dt><dd><?= h(rupees_label($payment['amount'])) ?></dd>
                        <?php if ($payment['payment_method'] !== ''): ?><dt>Payment method</dt><dd><?= h($payment['payment_method']) ?></dd><?php endif; ?>
                        <?php if ($payment['payment_note'] !== ''): ?><dt>Payment notes</dt><dd><?= h($payment['payment_note']) ?></dd><?php endif; ?>
                        <?php if ($payment['image_id']): ?><dt>Payment image</dt><dd><?php payment_image_link((int) $payment['id']); ?></dd><?php endif; ?>
                    </dl>
                    <details class="simple-details"<?= $receiptSlot === $slot ? ' open' : '' ?>>
                        <summary>Edit <?= h(strtolower($label)) ?></summary>
                <?php endif; ?>
                <div class="fields">
                    <div class="field"><label for="follow-up-paid-on-<?= $slot ?>">Date received</label><input id="follow-up-paid-on-<?= $slot ?>" type="date" name="payment_date" value="<?= h($paymentValue('payment_date', $payment['payment_date'] ?? '')) ?>" required></div>
                    <div class="field"><label for="follow-up-paid-amount-<?= $slot ?>">Amount (₹)</label><input id="follow-up-paid-amount-<?= $slot ?>" type="number" name="amount" min="0.01" max="9999999999.99" step="0.01" value="<?= h($paymentValue('amount', $payment['amount'] ?? '')) ?>" required></div>
                    <div class="field full"><label for="follow-up-paid-method-<?= $slot ?>">How did the client pay?</label><input id="follow-up-paid-method-<?= $slot ?>" name="payment_method" list="follow-up-payment-methods" maxlength="80" value="<?= h($paymentValue('payment_method', $payment['payment_method'] ?? '')) ?>"></div>
                    <div class="field full"><label for="follow-up-paid-note-<?= $slot ?>">Payment notes</label><textarea id="follow-up-paid-note-<?= $slot ?>" name="payment_note" rows="2" maxlength="500"><?= h($paymentValue('payment_note', $payment['payment_note'] ?? '')) ?></textarea></div>
                    <div class="field full"><label for="follow-up-paid-image-<?= $slot ?>">Payment screenshot or photo</label>
                        <input id="follow-up-paid-image-<?= $slot ?>" type="file" name="payment_image" accept="<?= h(implode(',', array_keys(PAYMENT_IMAGE_TYPES))) ?>">
                    </div>
                </div>
                <button class="primary" type="submit">Save <?= h(strtolower($label)) ?></button>
                <?php if ($payment): ?></details><?php endif; ?>
            </fieldset>
        </form>
        <?php endforeach; ?>
    </div>
</section>
<script>
(() => {
    const form = document.querySelector('[data-follow-up-details]');
    form.querySelectorAll('[data-follow-up-choice]').forEach(select => {
        const fields = form.querySelectorAll('[data-follow-up-for="' + select.name + '"]');
        const sync = () => {
            fields.forEach(field => {
                const active = field.dataset.followUpValue === select.value;
                const input = field.querySelector('input, select');
                field.hidden = !active;
                input.disabled = !active;
                input.required = active;
            });
            if (select.name === 'attendee_type') form.elements.visitor_name.required = select.value === 'manual';
        };
        select.addEventListener('change', sync);
        sync();
    });
})();
</script>
