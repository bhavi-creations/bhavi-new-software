<?php
const CLIENT_DESIGN_FIELDS = [
    'design_fonts'=>['Fonts', 500],
    'design_colors'=>['Color combinations', 1000],
    'intro_notes'=>['Intro', 1000],
    'outro_notes'=>['Outro', 1000],
    'design_rules'=>['Client rules', 5000],
];

function client_upload_design_video(int $clientId, int $author, string $type, array &$savedFiles): void
{
    $file = $_FILES['design_'.$type] ?? [];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return;
    $label = ucfirst($type);
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size'] <= 0 || $file['size'] > 100*1024*1024) {
        throw new InvalidArgumentException($label.' video must be 100 MB or smaller.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extension = ['video/mp4'=>'mp4', 'video/quicktime'=>'mov', 'video/webm'=>'webm'][$mime] ?? null;
    if (!$extension) throw new InvalidArgumentException('Choose an MP4, MOV or WebM '.$type.' video.');
    $directory = dirname(__DIR__).'/uploads/video';
    if (!is_writable($directory)) throw new InvalidArgumentException('The video upload folder is unavailable.');
    $relative = 'uploads/video/brand-'.bin2hex(random_bytes(16)).'.'.$extension;
    $absolute = dirname(__DIR__).'/'.$relative;
    if (!move_uploaded_file($file['tmp_name'], $absolute)) throw new InvalidArgumentException('The '.$type.' could not be saved.');
    $savedFiles[] = $absolute;
    $name = mb_substr(basename(str_replace('\\', '/', $file['name'])), 0, 255);
    query('INSERT INTO brand_assets (client_id,asset_type,title,original_file_name,file_path,mime_type,file_size_bytes,uploaded_by)
        VALUES (?,?,?,?,?,?,?,?)', [$clientId, $type, $label, $name, $relative, $mime, $file['size'], $author]);
}

function client_design_assets(int $clientId): array
{
    return array_column(rows("SELECT a.id,a.asset_type,a.original_file_name FROM brand_assets a
        JOIN (SELECT MAX(id) AS id FROM brand_assets WHERE client_id=? AND asset_type IN ('intro','outro','logo') GROUP BY asset_type) latest ON latest.id=a.id",
        [$clientId]), null, 'asset_type');
}

function client_design_details(array $client): void
{
    if (!array_intersect(['branding', 'digital_marketing'], client_categories($client))) return;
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
