<?php
require_once __DIR__.'/client-intake.php';

$intakeFields = client_intake_summary($client);
?>
<section class="<?= $intakeForDirector ? 'panel' : 'pd-card' ?>" id="lead-source-and-quote" aria-labelledby="lead-source-and-quote-heading">
    <div class="<?= $intakeForDirector ? 'panel-heading' : 'pd-card-head' ?>">
        <h2 id="lead-source-and-quote-heading"><?= $intakeForDirector ? '' : icon('document') ?> Lead source, first meeting &amp; quote</h2>
        <?php if ($intakeForDirector): ?>
            <a class="button secondary" href="admin-add-client.php?id=<?= (int) $client['id'] ?>#client-intake">Edit details</a>
        <?php endif; ?>
    </div>
    <?php if ($intakeFields): ?>
        <dl class="client-intake-summary">
            <?php foreach ($intakeFields as $label => $value): ?>
                <div<?= $label === 'Lead notes' ? ' class="intake-notes"' : '' ?>>
                    <dt><?= h($label) ?></dt>
                    <dd><?= h($value) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
    <?php else: ?>
        <p class="muted">No lead, first meeting or quote details have been recorded yet.</p>
    <?php endif; ?>
</section>
