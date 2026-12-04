<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/client-development.php';

require_roles(['admin', 'manager']);
$sections = ['website' => 'Website', 'software' => 'Software', 'mobile_app' => 'App'];
$section = $_GET['service'] ?? 'website';
if (!is_string($section) || !isset($sections[$section])) fail(404, 'Service not found.');
$isWebsite = $section === 'website';
$pageTypes = $isWebsite ? CLIENT_WEBSITE_PAGE_TYPES : [$section => CLIENT_DEVELOPMENT_SERVICES[$section]];
$url = 'website-details.php?service=' . $section;
$error = null;
$failedKey = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $key = $_POST['preset_key'] ?? null;
        if (!is_string($key) || !isset($pageTypes[$key])) throw new InvalidArgumentException('Choose a valid service.');
        $failedKey = $key;
        $details = client_development_attributes($section, $_POST, $key);
        if ($isWebsite && !isset($details['page_count'])) throw new InvalidArgumentException('Enter the number of pages.');
        $rate = decimal_money(money_cents($_POST['rate'] ?? ''));
        query('INSERT INTO client_development_presets (preset_key,page_count,name,platform,description,rate) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE page_count=VALUES(page_count),name=VALUES(name),platform=VALUES(platform),description=VALUES(description),rate=VALUES(rate)',
            [$key, $details['page_count'] ?? null, $details['name'] ?? '', $details['platform'] ?? '', $details['description'] ?? '', $rate]);
        flash($pageTypes[$key] . ' details saved.');
        redirect($url . '#' . $key);
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}

$presets = client_development_presets();
page_start('Website Details', 'website-details.php');
error_message($error);
?>
<div class="emp-page emp-main">
    <div class="toolbar">
        <nav class="actions" aria-label="Development service">
            <?php foreach ($sections as $key => $label): ?>
                <a class="button<?= $section === $key ? '' : ' secondary' ?>" href="website-details.php?service=<?= $key ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <a class="button secondary" href="admin-add-client.php">Add client</a>
    </div>
    <?php foreach ($pageTypes as $key => $label):
        $draft = $failedKey === $key ? $_POST : ($presets[$key] ?? []);
        $field = static function (string $name, string $fallback = '') use ($draft): string {
            $value = $draft[$name] ?? $fallback;
            return is_scalar($value) ? (string) $value : '';
        };
        ?>
        <section class="emp-card" id="<?= $key ?>">
            <h3><?= h($label) ?></h3>
            <form method="post" action="<?= h($url) ?>#<?= $key ?>" class="emp-grid cl-development-fields">
                <?= csrf_field() ?>
                <input type="hidden" name="preset_key" value="<?= $key ?>">
                <?php if ($isWebsite): ?>
                    <label>Number of pages<input name="page_count" type="number" min="<?= $key === 'single_page' ? '1' : '2' ?>" max="<?= $key === 'single_page' ? '1' : '4294967295' ?>" step="1" value="<?= h($key === 'single_page' ? '1' : $field('page_count')) ?>" required<?= $key === 'single_page' ? ' readonly' : '' ?>></label>
                <?php else: ?>
                    <label><?= $section === 'software' ? 'Software name' : 'App name' ?><input name="name" maxlength="150" value="<?= h($field('name')) ?>"></label>
                <?php endif; ?>
                <?php if ($section === 'mobile_app'): ?>
                    <label>Platform<select name="platform">
                        <option value="">Select platform</option>
                        <?php foreach (CLIENT_APP_PLATFORMS as $platform => $platformLabel): ?>
                            <option value="<?= $platform ?>"<?= $field('platform') === $platform ? ' selected' : '' ?>><?= h($platformLabel) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <label>Amount (₹) *<input name="rate" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($field('rate')) ?>" required></label>
                <label class="emp-full"><?= $section === 'software' ? 'Features / modules' : ($isWebsite ? 'Website details' : 'Features') ?><textarea name="description" maxlength="500" rows="3"><?= h($field('description')) ?></textarea></label>
                <div class="actions emp-full"><button type="submit" class="emp-btn emp-btn-gold">Save <?= h($label) ?></button></div>
            </form>
        </section>
    <?php endforeach; ?>
</div>
<?php page_end(); ?>
