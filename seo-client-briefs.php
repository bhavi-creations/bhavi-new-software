<?php
require_once __DIR__ . '/includes/seo.php';
$user = seo_user();
$isMd = $user['role'] === 'admin';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) {
    if (!$isMd) fail(403, 'Only the Managing Director can save a client brief.');
    check_csrf();
}
$selected = $isPost ? ($_POST['client_id'] ?? null) : ($_GET['client_id'] ?? '');
$clientId = $selected === '' ? 0 : filter_var($selected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$clients = rows('SELECT id,client_name,reply_to_comments,seo_enabled,monthly_blogs,monthly_newsletters,seo_brief,seo_brief_updated_at
    FROM clients WHERE deleted_at IS NULL AND is_active=1 ORDER BY client_name,id');
$client = array_column($clients, null, 'id')[$clientId] ?? null;
if (!$client && ($selected !== '' || $isPost)) fail(404, 'Choose an active client.');
$error = null;
if ($isPost) {
    try {
        seo_save_brief($clientId);
        flash('Client brief saved and visible to the SEO team.');
        redirect('seo-client-briefs.php?client_id=' . $clientId);
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}
$briefs = array_filter($clients, static fn($c) => $c['seo_brief_updated_at'] && (!$clientId || $clientId === (int) $c['id']));
page_start('SEO client briefs', 'seo-client-briefs.php', false);
?>
<div class="seo-page">
    <header class="seo-head">
        <div><h1>SEO client briefs</h1><p>Monthly targets and instructions shared by the Managing Director with the SEO team.</p></div>
        <a class="button secondary" href="seo-reports.php<?= $clientId ? '?client_id=' . $clientId : '' ?>">SEO reports &rarr;</a>
    </header>
    <?php error_message($error); ?>
    <section class="panel">
        <form class="filters" method="get">
            <div class="field">
                <label for="brief-client"><?= $isMd ? 'Choose a client to add or edit a brief' : 'Client' ?></label>
                <select name="client_id" id="brief-client" onchange="this.form.submit()">
                    <option value="">All clients</option><?= options($clients, 'client_name', $clientId) ?>
                </select>
            </div>
            <button class="primary" type="submit">View</button>
            <?php if ($client): ?><a class="button secondary" href="seo-client-briefs.php">All briefs</a><?php endif; ?>
            <?php if ($isMd && admin_scope_allows(admin_scope($user), 'admin-add-client.php')): ?>
                <a class="button secondary" href="admin-add-client.php">+ Add client</a>
            <?php endif; ?>
        </form>
        <?php if ($isMd && $client):
            $values = $error ? array_filter($_POST, 'is_string') : $client;
        ?>
            <form method="post" class="seo-brief-form">
                <?= csrf_field() ?><input type="hidden" name="client_id" value="<?= $clientId ?>">
                <h2><?= h($client['client_name']) ?></h2>
                <div class="fields">
                    <label class="seo-check"><input type="checkbox" name="reply_to_comments" value="1" <?= !empty($values['reply_to_comments']) ? 'checked' : '' ?>> Reply to comments</label>
                    <label class="seo-check"><input type="checkbox" name="seo_enabled" value="1" <?= !empty($values['seo_enabled']) ? 'checked' : '' ?>> SEO</label>
                    <?php foreach (['monthly_blogs' => 'Blogs', 'monthly_newsletters' => 'Newsletters'] as $key => $label): ?>
                        <div class="field">
                            <label for="<?= $key ?>"><?= $label ?> per month</label>
                            <input type="number" min="0" max="1000000" step="1" name="<?= $key ?>" id="<?= $key ?>" value="<?= h($values[$key] ?? 0) ?>" required>
                            <?php if ($key === 'monthly_blogs'): ?><small class="muted">Also updates the blog target on the client profile.</small><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="field full">
                        <label for="seo_brief">Message for the SEO team</label>
                        <textarea id="seo_brief" name="seo_brief" maxlength="5000" placeholder="Briefly describe the client's goals, audience and priorities."><?= h($values['seo_brief'] ?? '') ?></textarea>
                        <small class="muted">Example &mdash; Focus on local searches in Kakinada. Reply to comments daily and send the newsletter in the last week of each month.</small>
                    </div>
                </div>
                <button type="submit" class="primary"><?= $client['seo_brief_updated_at'] ? 'Update brief' : 'Save brief' ?></button>
            </form>
        <?php endif; ?>
    </section>
    <h2>Saved briefs</h2>
    <?php if (!$briefs): ?><p class="panel muted">No brief saved <?= $client ? 'for this client ' : '' ?>yet.</p><?php endif; ?>
    <div class="seo-briefs">
        <?php foreach ($briefs as $row): ?>
            <article class="panel">
                <div class="panel-heading">
                    <h2><?= h($row['client_name']) ?></h2>
                    <?php if ($isMd && !$client): ?><a href="?client_id=<?= (int) $row['id'] ?>">Edit brief</a><?php endif; ?>
                </div>
                <dl class="seo-stats">
                    <div><dt>Reply to comments</dt><dd><?= $row['reply_to_comments'] ? 'Yes' : 'No' ?></dd></div>
                    <div><dt>SEO</dt><dd><?= $row['seo_enabled'] ? 'Yes' : 'No' ?></dd></div>
                    <div><dt>Blogs / month</dt><dd><?= (int) $row['monthly_blogs'] ?></dd></div>
                    <div><dt>Newsletters / month</dt><dd><?= (int) $row['monthly_newsletters'] ?></dd></div>
                </dl>
                <p class="seo-text"><?= h($row['seo_brief']) ?></p>
                <div class="seo-foot">
                    <small>Updated <?= h(date('j M Y, g:i a', strtotime($row['seo_brief_updated_at']))) ?></small>
                    <a href="seo-reports.php?client_id=<?= (int) $row['id'] ?>">Monthly reports &rarr;</a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</div>
<?php page_end(); ?>
