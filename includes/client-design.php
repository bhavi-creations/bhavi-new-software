<?php
const CLIENT_DESIGN_FIELDS = [
    'design_fonts'=>['Fonts', 500],
    'design_colors'=>['Color combinations', 1000],
    'design_rules'=>['Client rules', 5000],
];

function client_design_assets(int $clientId): array
{
    return array_column(rows("SELECT a.id,a.asset_type,a.original_file_name FROM brand_assets a
        JOIN (SELECT MAX(id) AS id FROM brand_assets WHERE client_id=? AND asset_type='logo' GROUP BY asset_type) latest ON latest.id=a.id",
        [$clientId]), null, 'asset_type');
}

function client_design_details(array $client): void
{
    $assets = client_design_assets((int) $client['id']);
    ?>
    <section class="panel">
        <h2>Design guidelines</h2>
        <dl class="details-list">
            <?php foreach (CLIENT_DESIGN_FIELDS as $key=>[$label]): ?>
                <dt><?= h($label) ?></dt><dd><?= nl2br(h($client[$key] ?: '—')) ?></dd>
            <?php endforeach; ?>
        </dl>
        <div class="actions">
            <?php if ($client['logo_path']): ?><a class="button secondary" href="client-logo.php?id=<?= (int) $client['id'] ?>&amp;download=1">Download logo</a><?php endif; ?>
            <?php foreach ($assets as $type=>$asset): if ($type === 'logo' && $client['logo_path']) continue; ?>
                <a class="button secondary" href="download-asset.php?id=<?= (int) $asset['id'] ?>">Download <?= h($type) ?></a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
}
