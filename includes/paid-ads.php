<?php
// Paid ads for a client: one row per ad (date, platform, reel / poster, amount, who paid, payment status,
// reach / clicks / leads and the creative), plus the monthly report the Managing Director sends to the
// client and the client's answer (Satisfied / Okay / Not satisfied). Used by paid-ads.php (staff),
// client-paid-ads.php (client), client-reports.php and admin-client-work-report.php.
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/client-services.php';
require_once __DIR__ . '/chunk-upload.php';

const PAID_AD_CREATIVES = ['reel' => 'Reel', 'poster' => 'Poster', 'carousel' => 'Carousel', 'video' => 'Video', 'story' => 'Story', 'other' => 'Other'];
const PAID_AD_PAYERS = ['client' => 'Client paid', 'company' => 'Bhavi Creations paid'];
const PAID_AD_MAX_BYTES = 1024 * 1024 * 1024; // 1 GB creative (reels are sent in pieces)
const REPORT_FEEDBACK = [
    'satisfied' => ['😊', 'Satisfied', 'is-good'],
    'okay' => ['🙂', 'Okay', 'is-okay'],
    'not_satisfied' => ['😞', 'Not satisfied', 'is-bad'],
];
const REPORT_KINDS = ['work' => 'Work report', 'paid_ads' => 'Paid ads report'];

/** "YYYY-MM" from the query string (default this month) as the first day of that month. */
function paid_ads_month(?string $value = null): DateTimeImmutable
{
    $value = $value ?? (is_string($_GET['month'] ?? null) ? $_GET['month'] : date('Y-m'));
    $month = DateTimeImmutable::createFromFormat('!Y-m', $value);
    return $month && $month->format('Y-m') === $value ? $month : new DateTimeImmutable(date('Y-m-01'));
}

/** The client's ads that started in the month, oldest first. */
function paid_ads_rows(int $clientId, DateTimeImmutable $month): array
{
    return rows('SELECT * FROM client_paid_ads WHERE client_id=? AND deleted_at IS NULL AND ad_date>=? AND ad_date<? ORDER BY ad_date,id',
        [$clientId, $month->format('Y-m-d'), $month->modify('+1 month')->format('Y-m-d')]);
}

/** Totals for a list of ads (amounts in paise). */
function paid_ads_totals(array $ads): array
{
    $t = ['count' => count($ads), 'spent' => 0, 'client_paid' => 0, 'company_paid' => 0, 'pending' => 0, 'pending_count' => 0, 'received' => 0, 'planned' => 0, 'reach' => 0, 'clicks' => 0, 'leads' => 0];
    foreach ($ads as $ad) {
        $cents = (int) round((float) $ad['amount'] * 100);
        $paid = min($cents, (int) round((float) ($ad['client_paid_amount'] ?? 0) * 100));
        $t['spent'] += $cents;
        $t['client_paid'] += $paid;                       // what the client has paid (directly or back to us)
        if ($ad['paid_by'] === 'company') { $t['company_paid'] += $cents; $t['received'] += $paid; }
        if ($cents > $paid) { $t['pending'] += $cents - $paid; $t['pending_count']++; }
        if ($ad['ad_date'] > today()) $t['planned']++;
        foreach (['reach', 'clicks', 'leads'] as $k) $t[$k] += (int) $ad[$k];
    }
    $t['cost_per_lead'] = $t['leads'] ? intdiv($t['spent'], $t['leads']) : null;
    $t['cost_per_click'] = $t['clicks'] ? intdiv($t['spent'], $t['clicks']) : null;
    return $t;
}

function paid_ads_number(string $key, string $label): int
{
    $raw = trim(is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : '');
    if ($raw === '') return 0;
    $value = filter_var(str_replace(',', '', $raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4000000000]]);
    if ($value === false) throw new InvalidArgumentException($label . ' must be a whole number (0 or more).');
    return $value;
}

/** Folder for creatives (inside includes/, which the web server never serves directly). */
function paid_ads_storage(): string
{
    return __DIR__ . '/uploads/paid-ads';
}

/** Save the optional creative upload (field "creative"); returns [path, name, mime, size] or null when none. */
function paid_ad_store_creative(): ?array
{
    $file = $_FILES['creative'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !upload_is_valid((string) $file['tmp_name'])) throw new InvalidArgumentException('The reel / poster file did not upload. Please choose it again.');
    $size = (int) $file['size'];
    if ($size <= 0 || $size > PAID_AD_MAX_BYTES) throw new InvalidArgumentException('The reel / poster file must be smaller than 1 GB.');
    $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']) ?: '');
    $name = mb_substr(trim(basename((string) $file['name'])), 0, 200) ?: 'creative';
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi', '3gp', 'pdf'];
    $okMime = str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || $mime === 'application/pdf' || ($mime === 'application/octet-stream' && in_array($ext, ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi', '3gp'], true));
    if ($mime === 'image/svg+xml' || !$okMime || !in_array($ext, $allowed, true)) throw new InvalidArgumentException('Upload the reel or poster as a photo (JPG, PNG, WEBP), video (MP4, MOV, WEBM, MKV) or PDF.');
    $folder = paid_ads_storage() . '/' . date('Y/m');
    if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) throw new RuntimeException('Could not create the paid ads upload folder.');
    $relative = 'uploads/paid-ads/' . date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
    if (!upload_move((string) $file['tmp_name'], __DIR__ . '/' . $relative)) throw new RuntimeException('Could not save the reel / poster file.');
    return [$relative, $name, $mime ?: 'application/octet-stream', $size];
}

function paid_ad_delete_file(?string $relative): void
{
    if (!$relative) return;
    $base = realpath(paid_ads_storage());
    $path = realpath(__DIR__ . '/' . ltrim(str_replace('\\', '/', $relative), '/'));
    if ($base && $path && str_starts_with(strtolower($path), strtolower($base . DIRECTORY_SEPARATOR)) && is_file($path) && !@unlink($path)) error_log('Paid ads: could not delete ' . $path . ': ' . (error_get_last()['message'] ?? ''));
}

/** Absolute path of a saved creative, or null when it is missing / outside the paid ads folder. */
function paid_ad_file_path(array $ad): ?string
{
    $relative = ltrim(str_replace('\\', '/', (string) ($ad['creative_path'] ?? '')), '/');
    if ($relative === '') return null;
    $base = realpath(paid_ads_storage());
    $path = realpath(__DIR__ . '/' . $relative);
    return $base && $path && str_starts_with(strtolower($path), strtolower($base . DIRECTORY_SEPARATOR)) && is_file($path) ? $path : null;
}

/** Validate the add / edit form. Returns the column values (without the creative). */
function paid_ad_input(): array
{
    $date = date_input('ad_date');
    $end = trim(is_string($_POST['end_date'] ?? null) ? $_POST['end_date'] : '');
    if ($end !== '') { $end = date_input('end_date'); if ($end < $date) throw new InvalidArgumentException('The "ran till" date cannot be before the start date.'); } else $end = null;
    $platform = is_string($_POST['platform'] ?? null) && isset(CLIENT_AD_PLATFORMS[$_POST['platform']]) ? $_POST['platform'] : 'meta';
    $creative = is_string($_POST['creative_type'] ?? null) && isset(PAID_AD_CREATIVES[$_POST['creative_type']]) ? $_POST['creative_type'] : 'other';
    $amount = client_amount_input($_POST['amount'] ?? '', 'the ad amount');
    if ($amount === null || money_cents($amount) <= 0) throw new InvalidArgumentException('Enter the amount spent on this ad.');
    $paidBy = ($_POST['paid_by'] ?? '') === 'company' ? 'company' : 'client';
    // How much the client has paid for this ad. Blank: client paid → all of it; Bhavi Creations paid → nothing yet.
    $raw = trim(is_scalar($_POST['client_paid_amount'] ?? null) ? (string) $_POST['client_paid_amount'] : '');
    $clientPaid = $raw === '' ? ($paidBy === 'client' ? $amount : '0.00') : (client_amount_input($raw, 'the amount the client paid') ?? '0.00');
    if (money_cents($clientPaid) > money_cents($amount)) throw new InvalidArgumentException('The client paid amount cannot be more than the ad amount (' . rupees_label($amount) . ').');
    $balance = money_cents($amount) - money_cents($clientPaid);
    $payBy = trim(is_string($_POST['pay_by_date'] ?? null) ? $_POST['pay_by_date'] : '');
    $payBy = $balance > 0 && $payBy !== '' ? date_input('pay_by_date') : null; // any date, future too
    return [
        'ad_date' => $date, 'end_date' => $end, 'platform' => $platform, 'creative_type' => $creative,
        'title' => client_text_value($_POST['title'] ?? '', 255, 'Ad name'),
        'amount' => $amount, 'paid_by' => $paidBy, 'payment_status' => $balance > 0 ? 'pending' : 'paid',
        'client_paid_amount' => $clientPaid, 'pay_by_date' => $payBy,
        'reach' => paid_ads_number('reach', 'Reach'), 'clicks' => paid_ads_number('clicks', 'Clicks'), 'leads' => paid_ads_number('leads', 'Leads'),
        'notes' => client_text_value($_POST['notes'] ?? '', 2000, 'Notes'),
        'creative_link' => paid_ad_link_input(),
    ];
}

/** Optional link of the reel / poster (Instagram, Facebook, YouTube, Drive…). "www…" gets https:// added. */
function paid_ad_link_input(): ?string
{
    $link = client_text_value($_POST['creative_link'] ?? '', 2048, 'Reel / poster link');
    if ($link === '') return null;
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $link)) $link = 'https://' . $link;
    if (!filter_var($link, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($link, PHP_URL_SCHEME)), ['http', 'https'], true)) throw new InvalidArgumentException('Enter a valid reel / poster link, e.g. https://www.instagram.com/reel/…');
    return $link;
}

/** "Open reel / poster" link button, or ''. */
function paid_ad_link(array $ad): string
{
    if (empty($ad['creative_link'])) return '';
    $host = preg_replace('/^www\./', '', (string) parse_url($ad['creative_link'], PHP_URL_HOST));
    return '<a class="pa-link" href="' . h($ad['creative_link']) . '" target="_blank" rel="noopener noreferrer" title="' . h($ad['creative_link']) . '">🔗 ' . h($host ?: 'Open link') . '</a>';
}

/** Send a notification to the client's login (if the client has one). */
function paid_ads_notify_client(array $client, string $title, string $message): void
{
    if (empty($client['user_id'])) return;
    query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message) VALUES (?,?,'general',?,?)",
        [(int) $client['user_id'], current_user()['id'], mb_substr($title, 0, 200), $message]);
}

/** Report sent for a client / month / kind (work or paid_ads), or null. */
function report_feedback_row(int $clientId, DateTimeImmutable $month, string $kind): ?array
{
    return one('SELECT f.*,u.full_name AS sent_by_name FROM client_report_feedback f LEFT JOIN users u ON u.id=f.sent_by WHERE f.client_id=? AND f.report_month=? AND f.report_kind=?',
        [$clientId, $month->format('Y-m-01'), $kind]);
}

/** Managing Director: send (or send again) a month's report to the client. Keeps an earlier answer. */
function report_feedback_send(array $client, DateTimeImmutable $month, string $kind, string $note): void
{
    if (!isset(REPORT_KINDS[$kind])) throw new InvalidArgumentException('Choose a valid report.');
    query('INSERT INTO client_report_feedback (client_id,report_month,report_kind,sent_at,sent_by,md_note) VALUES (?,?,?,NOW(),?,?)
        ON DUPLICATE KEY UPDATE sent_at=NOW(),sent_by=VALUES(sent_by),md_note=VALUES(md_note)',
        [$client['id'], $month->format('Y-m-01'), $kind, current_user()['id'], $note]);
    $label = REPORT_KINDS[$kind];
    paid_ads_notify_client($client, $label . ' ready · ' . $month->format('F Y'),
        'Your ' . strtolower($label) . ' for ' . $month->format('F Y') . ' (' . $month->format('Y-m') . ') is ready. Open it and tell us how you feel about our work: Satisfied, Okay or Not satisfied.' . ($note !== '' ? "\n\n" . $note : ''));
}

/** Client: answer a report that was sent. */
function report_feedback_answer(array $client, DateTimeImmutable $month, string $kind): void
{
    $answer = is_string($_POST['feedback'] ?? null) ? $_POST['feedback'] : '';
    if (!isset(REPORT_FEEDBACK[$answer]) || !isset(REPORT_KINDS[$kind])) throw new InvalidArgumentException('Choose Satisfied, Okay or Not satisfied.');
    $note = client_text_value($_POST['feedback_note'] ?? '', 1000, 'Your comment');
    $changed = query('UPDATE client_report_feedback SET feedback=?,feedback_note=?,feedback_at=NOW() WHERE client_id=? AND report_month=? AND report_kind=?',
        [$answer, $note, $client['id'], $month->format('Y-m-01'), $kind])->rowCount();
    if (!$changed && !report_feedback_row((int) $client['id'], $month, $kind)) throw new InvalidArgumentException('This report has not been sent to you yet.');
    [$emoji, $label] = REPORT_FEEDBACK[$answer];
    $title = 'Client feedback · ' . $client['client_name'];
    $message = $emoji . ' ' . $label . ' — ' . REPORT_KINDS[$kind] . ' for ' . $month->format('F Y') . ' (' . $month->format('Y-m') . ').' . ($note !== '' ? "\n\"" . $note . '"' : '');
    query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message)
        SELECT id,?,'general',?,? FROM users WHERE role IN ('admin','manager') AND account_status='active' AND deleted_at IS NULL",
        [current_user()['id'], mb_substr($title, 0, 200), $message]);
}

/** Badge showing the client's answer (or "Waiting for client" / "Not sent"). */
function report_feedback_badge(?array $row): string
{
    if (!$row) return '<span class="pa-fb-badge is-none">Not sent yet</span>';
    if (!$row['feedback']) return '<span class="pa-fb-badge is-wait">Sent · waiting for client</span>';
    [$emoji, $label, $class] = REPORT_FEEDBACK[$row['feedback']];
    return '<span class="pa-fb-badge ' . $class . '">' . $emoji . ' ' . h($label) . '</span>';
}

/** Staff box: send the month's report to the client and see the answer. */
function report_feedback_staff_box(array $client, DateTimeImmutable $month, string $kind, string $action): void
{
    $row = report_feedback_row((int) $client['id'], $month, $kind);
    $label = REPORT_KINDS[$kind];
    ?>
    <section class="panel pa-send" id="send-report">
        <div class="pa-send-head">
            <div><h2>Send <?= h(strtolower($label)) ?> to client</h2><p class="help">The client gets a notification for <?= h($month->format('F Y')) ?> and answers <strong>😊 Satisfied</strong>, <strong>🙂 Okay</strong> or <strong>😞 Not satisfied</strong>.</p></div>
            <?= report_feedback_badge($row) ?>
        </div>
        <?php if ($row): ?>
            <p class="pa-send-meta">Sent <?= h(date('d M Y, h:i A', strtotime($row['sent_at']))) ?><?= $row['sent_by_name'] ? ' by ' . h($row['sent_by_name']) : '' ?><?= $row['feedback_at'] ? ' · client answered ' . h(date('d M Y, h:i A', strtotime($row['feedback_at']))) : '' ?></p>
            <?php if ($row['feedback_note'] !== ''): ?><blockquote class="pa-send-quote">“<?= nl2br(h($row['feedback_note'])) ?>”</blockquote><?php endif; ?>
        <?php endif; ?>
        <?php if (empty($client['user_id'])): ?>
            <p class="alert error">This client has no login yet, so the report cannot be sent. Add a client login in Projects &amp; Clients.</p>
        <?php else: ?>
        <form method="post" class="pa-send-form"><?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= h($action) ?>"><input type="hidden" name="client_id" value="<?= (int) $client['id'] ?>"><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>">
            <label><span>Message to client <small>(optional)</small></span><input name="md_note" maxlength="1000" placeholder="e.g. Here is your <?= h($month->format('F')) ?> report. Thank you!"></label>
            <button class="primary" type="submit"><?= icon('send') ?> <?= $row ? 'Send again' : 'Send to client' ?></button>
        </form>
        <?php endif; ?>
    </section>
    <?php
}

/** Client box: the three answers (shown once the report was sent). */
function report_feedback_client_box(array $client, DateTimeImmutable $month, string $kind): void
{
    $row = report_feedback_row((int) $client['id'], $month, $kind);
    if (!$row) return;
    $label = REPORT_KINDS[$kind];
    ?>
    <section class="pa-ask" id="feedback">
        <div class="pa-ask-text">
            <p class="pa-ask-eyebrow"><?= h($label) ?> · <?= h($month->format('F Y')) ?></p>
            <h2><?= $row['feedback'] ? 'Thank you for your feedback!' : 'How do you feel about our work this month?' ?></h2>
            <?php if ($row['md_note'] !== ''): ?><p class="pa-ask-note"><?= nl2br(h($row['md_note'])) ?></p><?php endif; ?>
            <?php if ($row['feedback']): ?><p class="pa-ask-sub">You chose <?= report_feedback_badge($row) ?>. You can change it any time.</p><?php else: ?><p class="pa-ask-sub">Tap one option. Your answer goes straight to the Managing Director.</p><?php endif; ?>
        </div>
        <form method="post" class="pa-ask-form"><?= csrf_field() ?>
            <input type="hidden" name="action" value="report_feedback"><input type="hidden" name="kind" value="<?= h($kind) ?>"><input type="hidden" name="month" value="<?= h($month->format('Y-m')) ?>">
            <div class="pa-ask-options">
                <?php foreach (REPORT_FEEDBACK as $key => [$emoji, $text, $class]): ?>
                    <button type="submit" name="feedback" value="<?= h($key) ?>" class="pa-ask-option <?= $class ?><?= $row['feedback'] === $key ? ' is-chosen' : '' ?>" aria-pressed="<?= $row['feedback'] === $key ? 'true' : 'false' ?>"><span aria-hidden="true"><?= $emoji ?></span><?= h($text) ?></button>
                <?php endforeach; ?>
            </div>
            <label class="pa-ask-comment"><span>Comment <small>(optional)</small></span><input name="feedback_note" maxlength="1000" value="<?= h($row['feedback_note']) ?>" placeholder="Tell us what you liked or what we should improve"></label>
        </form>
    </section>
    <?php
}

/** Summary cards (spent, who paid, pending, reach, clicks, leads). */
function paid_ads_summary(array $t, ?array $plan = null): void
{
    $cards = [
        [$plan && $plan['budget'] > 0 ? 'Used on ads' : 'Total ads budget', rupees_label($t['spent'] / 100), $t['count'] . ' ' . ($t['count'] === 1 ? 'ad' : 'ads') . ($plan && $plan['ad_count'] ? ' of ' . $plan['ad_count'] . ' in plan' : '') . ($t['planned'] ? ' · ' . $t['planned'] . ' upcoming' : ''), 'is-main'],
        ['Client paid', rupees_label($t['client_paid'] / 100), 'Paid by the client', 'is-clear'],
        ['Bhavi Creations paid', rupees_label($t['company_paid'] / 100), $t['received'] ? rupees_label($t['received'] / 100) . ' paid back by client' : 'Paid from our side', ''],
        ['Balance pending', rupees_label($t['pending'] / 100), $t['pending_count'] ? $t['pending_count'] . ' ' . ($t['pending_count'] === 1 ? 'ad' : 'ads') . ' · client has to pay' : 'Nothing pending', $t['pending'] ? 'is-pending' : 'is-clear'],
        ['Reach', number_format($t['reach']), 'People who saw the ads', ''],
        ['Clicks', number_format($t['clicks']), $t['cost_per_click'] !== null ? rupees_label($t['cost_per_click'] / 100) . ' per click' : '—', ''],
        ['Leads', number_format($t['leads']), $t['cost_per_lead'] !== null ? rupees_label($t['cost_per_lead'] / 100) . ' per lead' : '—', 'is-leads'],
    ];
    if ($plan && $plan['budget'] > 0) {
        $left = $plan['budget'] - $t['spent'];
        array_splice($cards, 1, 0, [['Planned budget', rupees_label($plan['budget'] / 100), $left < 0 ? 'Used ' . rupees_label(-$left / 100) . ' more than planned' : rupees_label($left / 100) . ' left to use', $left < 0 ? 'is-pending' : 'is-plan']]);
    }
    // Money on one row, results on the next, so every amount lines up.
    $results = array_splice($cards, -3);
    foreach ([[$cards, 'is-money'], [$results, 'is-results']] as [$group, $kind]):
    ?><div class="pa-cards <?= $kind ?>"><?php foreach ($group as [$label, $value, $sub, $class]): ?><article class="pa-card <?= $class ?>"><span><?= h($label) ?></span><strong><?= h($value) ?></strong><small><?= h($sub) ?></small></article><?php endforeach; ?></div><?php
    endforeach;
}

/** Small preview of the creative (photo / video) with a link to open it. */
function paid_ad_preview(array $ad): string
{
    if (empty($ad['creative_path'])) return '<span class="pa-thumb is-empty" title="No reel / poster added">' . icon(in_array($ad['creative_type'], ['reel', 'video', 'story'], true) ? 'video' : 'image') . '</span>';
    $url = 'paid-ad-creative.php?id=' . (int) $ad['id'];
    $mime = strtolower((string) $ad['creative_mime']);
    $inner = str_starts_with($mime, 'image/') ? '<img src="' . h($url) . '" alt="" loading="lazy">'
        : (str_starts_with($mime, 'video/') || $mime === 'application/octet-stream' ? '<video src="' . h($url) . '#t=0.5" preload="metadata" muted playsinline></video><i class="pa-play" aria-hidden="true">▶</i>' : icon('document'));
    return '<a class="pa-thumb" href="' . h($url) . '" target="_blank" rel="noopener" title="Open ' . h($ad['creative_name'] ?: 'creative') . '">' . $inner . '</a>';
}

/** Balance the client still has to pay for one ad (paise). */
function paid_ad_balance(array $ad): int
{
    return max(0, (int) round((float) $ad['amount'] * 100) - (int) round((float) ($ad['client_paid_amount'] ?? 0) * 100));
}

/** "✓ Payment done", or "Paid ₹X · Balance ₹Y" / "⏳ Pending with client" plus the date the client will pay. */
function paid_ad_payment_badge(array $ad, string $who = 'client'): string
{
    $balance = paid_ad_balance($ad);
    if ($balance <= 0) return '<span class="pa-pay is-done">✓ Payment done</span>';
    $paid = (int) round((float) ($ad['client_paid_amount'] ?? 0) * 100);
    $html = '<span class="pa-pay is-pending" title="Pending with ' . h($who) . '">⏳ Pending · ' . h(rupees_label($balance / 100)) . '</span>';
    if ($paid > 0) $html .= '<small class="pa-paid-part">Paid ' . h(rupees_label($paid / 100)) . ' · balance ' . h(rupees_label($balance / 100)) . '</small>';
    if (!empty($ad['pay_by_date'])) $html .= '<small class="pa-pay-by' . ($ad['pay_by_date'] < today() ? ' is-late' : '') . '">📅 Will pay on ' . h(date('d M Y', strtotime($ad['pay_by_date']))) . ($ad['pay_by_date'] < today() ? ' · overdue' : '') . '</small>';
    return $html;
}

/** "📅 Planned" for an ad whose date is still ahead. */
function paid_ad_planned_badge(array $ad): string
{
    return $ad['ad_date'] > today() ? ' <span class="pa-planned">📅 Planned</span>' : '';
}

/** Ads dated after today, across months (the budget planned ahead). */
function paid_ads_upcoming(int $clientId): array
{
    return rows('SELECT * FROM client_paid_ads WHERE client_id=? AND deleted_at IS NULL AND ad_date>? ORDER BY ad_date,id LIMIT 50', [$clientId, today()]);
}

/** Small list of planned ads with links to their month. */
function paid_ads_upcoming_list(array $ads, string $monthUrl): void
{
    if (!$ads) return;
    $total = array_sum(array_map(static fn($a) => (int) round((float) $a['amount'] * 100), $ads));
    ?>
    <section class="panel pa-upcoming" id="planned">
        <h2>📅 Planned ads · <?= h(rupees_label($total / 100)) ?></h2>
        <ul class="pa-pending-list"><?php foreach ($ads as $a): ?>
            <li><span><a href="<?= h(sprintf($monthUrl, substr($a['ad_date'], 0, 7))) ?>"><?= h(date('d M Y', strtotime($a['ad_date']))) ?></a> · <?= h(PAID_AD_CREATIVES[$a['creative_type']] ?? 'Ad') ?><?= $a['title'] !== '' ? ' · ' . h($a['title']) : '' ?></span>
                <strong><?= h(rupees_label($a['amount'])) ?></strong></li>
        <?php endforeach; ?></ul>
    </section>
    <?php
}

function paid_ad_dates(array $ad): string
{
    $from = date('d M', strtotime($ad['ad_date']));
    return $ad['end_date'] && $ad['end_date'] !== $ad['ad_date'] ? $from . ' – ' . date('d M', strtotime($ad['end_date'])) : date('d M Y', strtotime($ad['ad_date']));
}

/* ===== Paid ads amount → client pays it in parts → remaining; next payment dates ===== */
const AD_FUND_GIVERS = ['client' => 'Client paid', 'company' => 'Bhavi Creations put'];
const AD_FUND_MODES = ['upi' => 'UPI / GPay / PhonePe', 'bank' => 'Bank transfer', 'cash' => 'Cash', 'cheque' => 'Cheque', 'card' => 'Card', 'other' => 'Other'];

/** Every amount paid for the client's ads (newest first). */
function ad_funds_rows(int $clientId): array
{
    return rows('SELECT * FROM client_ad_funds WHERE client_id=? AND deleted_at IS NULL ORDER BY fund_date DESC,id DESC', [$clientId]);
}

/** Next payments: upcoming first (soonest first), then received ones. */
function ad_dues_rows(int $clientId): array
{
    return rows("SELECT * FROM client_ad_dues WHERE client_id=? AND deleted_at IS NULL ORDER BY status='received',IF(status='received',NULL,due_date),received_at DESC,id", [$clientId]);
}

/** Paid ads money for a client (paise): amount, client paid, remaining, we put, spent on ads, money left to spend, next payment. */
function ad_account_summary(int $clientId): array
{
    $c = static fn($v) => (int) round((float) $v * 100);
    $account = one('SELECT total_amount,note FROM client_ad_accounts WHERE client_id=?', [$clientId]);
    $funds = one("SELECT COALESCE(SUM(CASE WHEN given_by='client' THEN amount END),0) AS client_paid,COALESCE(SUM(CASE WHEN given_by='company' THEN amount END),0) AS company_put FROM client_ad_funds WHERE client_id=? AND deleted_at IS NULL", [$clientId]);
    $spent = one('SELECT COALESCE(SUM(amount),0) AS s FROM client_paid_ads WHERE client_id=? AND deleted_at IS NULL', [$clientId])['s'];
    $s = ['total' => $c($account['total_amount'] ?? 0), 'note' => (string) ($account['note'] ?? ''), 'client_paid' => $c($funds['client_paid']), 'company_put' => $c($funds['company_put']), 'spent' => $c($spent)];
    $s['remaining'] = $s['total'] - $s['client_paid'];
    $s['left'] = $s['client_paid'] + $s['company_put'] - $s['spent'];
    $s['next'] = one("SELECT * FROM client_ad_dues WHERE client_id=? AND deleted_at IS NULL AND status='upcoming' ORDER BY due_date,id LIMIT 1", [$clientId]);
    return $s;
}

function ad_money_input(string $key, string $label): string
{
    $amount = client_amount_input($_POST[$key] ?? '', $label);
    if ($amount === null || money_cents($amount) <= 0) throw new InvalidArgumentException('Enter ' . $label . '.');
    return $amount;
}

function ad_fund_input(): array
{
    $mode = is_string($_POST['payment_mode'] ?? null) && isset(AD_FUND_MODES[$_POST['payment_mode']]) ? $_POST['payment_mode'] : '';
    return [
        'fund_date' => date_input('fund_date'),
        'given_by' => ($_POST['given_by'] ?? '') === 'company' ? 'company' : 'client',
        'amount' => ad_money_input('fund_amount', 'the amount paid'), 'payment_mode' => $mode,
        'note' => client_text_value($_POST['fund_note'] ?? '', 500, 'Note'),
    ];
}

/** Big cards: Paid ads amount · Client paid · Remaining, then spent / left to spend / next payment. */
function ad_account_cards(array $s, bool $forClient = false): void
{
    $next = $s['next'];
    ?>
    <div class="af-main">
        <article class="af-big is-total"><span>Paid ads amount</span><strong><?= h(rupees_label($s['total'] / 100)) ?></strong><?php if ($s['note'] !== ''): ?><small><?= h($s['note']) ?></small><?php endif; ?></article>
        <article class="af-big is-client"><span><?= $forClient ? 'You paid' : 'Client paid' ?></span><strong><?= h(rupees_label($s['client_paid'] / 100)) ?></strong></article>
        <article class="af-big <?= $s['remaining'] > 0 ? 'is-remaining' : 'is-done' ?>"><span><?= $s['remaining'] >= 0 ? 'Remaining' : 'Paid extra' ?></span><strong><?= h(rupees_label(abs($s['remaining']) / 100)) ?></strong><?php if ($s['total'] && $s['remaining'] <= 0): ?><small>✓ Fully paid</small><?php endif; ?></article>
    </div>
    <div class="af-cards">
        <article class="af-card"><span>Spent on ads so far</span><strong><?= h(rupees_label($s['spent'] / 100)) ?></strong></article>
        <?php if ($s['company_put']): ?><article class="af-card is-us"><span>Bhavi Creations put</span><strong><?= h(rupees_label($s['company_put'] / 100)) ?></strong></article><?php endif; ?>
        <article class="af-card <?= $s['left'] < 0 ? 'is-short' : 'is-left' ?>"><span><?= $s['left'] < 0 ? 'Spent more than paid by' : 'Paid money not yet spent' ?></span><strong><?= h(rupees_label(abs($s['left']) / 100)) ?></strong></article>
        <article class="af-card is-next"><span>Next payment</span><strong><?= $next ? h(rupees_label($next['amount'])) : '—' ?></strong><?php if ($next): ?><small>on <?= h(date('d M Y', strtotime($next['due_date']))) ?><?= $next['due_date'] < today() ? ' · overdue' : '' ?></small><?php endif; ?></article>
    </div>
    <?php
}

/** Payments list (who paid, how much, when, how). */
function ad_funds_list(array $funds, bool $staff, int $clientId = 0, string $monthValue = ''): void
{
    if (!$funds) { echo '<p class="muted">No payments recorded yet.</p>'; return; }
    ?><div class="table-scroll"><table class="af-table pa-stack"><thead><tr><th>Date</th><th>Who paid</th><th>Amount</th><th>How</th><th>Note</th><?php if ($staff): ?><th></th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($funds as $f): ?><tr>
        <td class="nowrap" data-label="Date"><?= h(date('d M Y', strtotime($f['fund_date']))) ?></td>
        <td data-label="Who paid"><span class="af-giver <?= $f['given_by'] === 'company' ? 'is-us' : 'is-client' ?>"><?= $f['given_by'] === 'company' ? '🏢 Bhavi Creations' : '👤 Client' ?></span></td>
        <td class="pa-amount" data-label="Amount"><?= h(rupees_label($f['amount'])) ?></td>
        <td data-label="How"><?= h(AD_FUND_MODES[$f['payment_mode']] ?? '—') ?></td>
        <td class="wrap" data-label="Note"><?= h($f['note'] ?: '—') ?></td>
        <?php if ($staff): ?><td class="pa-actions"><form method="post" class="inline-form" data-confirm="Delete this payment?"><?= csrf_field() ?><input type="hidden" name="action" value="delete_fund"><input type="hidden" name="fund_id" value="<?= (int) $f['id'] ?>"><input type="hidden" name="client_id" value="<?= $clientId ?>"><input type="hidden" name="month" value="<?= h($monthValue) ?>"><button type="submit" class="icon-button danger" title="Delete" aria-label="Delete"><?= icon('delete') ?></button></form></td><?php endif; ?>
    </tr><?php endforeach; ?>
    </tbody></table></div><?php
}

/** Next payments list; staff can mark one received (adds it to the payments) or delete it. */
function ad_dues_list(array $dues, bool $staff, int $clientId = 0, string $monthValue = ''): void
{
    if (!$dues) { echo '<p class="muted">No next payment added.</p>'; return; }
    $hidden = static fn(string $action, int $id) => csrf_field() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="due_id" value="' . $id . '"><input type="hidden" name="client_id" value="' . $clientId . '"><input type="hidden" name="month" value="' . h($monthValue) . '">';
    ?><ul class="af-dues"><?php foreach ($dues as $d): $received = $d['status'] === 'received'; $late = !$received && $d['due_date'] < today(); ?>
        <li class="<?= $received ? 'is-received' : ($late ? 'is-late' : '') ?>">
            <span class="af-due-date"><?= h(date('d M Y', strtotime($d['due_date']))) ?></span>
            <strong><?= h(rupees_label($d['amount'])) ?></strong>
            <span class="af-due-note"><?= h($d['note']) ?></span>
            <em class="af-due-state"><?= $received ? '✓ Received' . ($d['received_at'] ? ' ' . h(date('d M', strtotime($d['received_at']))) : '') : ($late ? '⚠ Overdue' : '⏳ Upcoming') ?></em>
            <?php if ($staff && !$received): ?>
                <form method="post" data-confirm="Mark <?= h(rupees_label($d['amount'])) ?> as received from the client? It will be added to Client paid."><?= $hidden('receive_due', (int) $d['id']) ?><button type="submit" class="pa-done-btn"><?= icon('check') ?> Received</button></form>
            <?php endif; ?>
            <?php if ($staff): ?><form method="post" data-confirm="Delete this next payment?"><?= $hidden('delete_due', (int) $d['id']) ?><button type="submit" class="icon-button danger" title="Delete" aria-label="Delete"><?= icon('delete') ?></button></form><?php endif; ?>
        </li>
    <?php endforeach; ?></ul><?php
}


/* ===== Monthly paid ads planned in advance ===== */
const PAID_AD_PLAN_REPEAT = [1 => 'Only this month', 2 => 'This + next month', 3 => '3 months', 6 => '6 months', 12 => '12 months'];

/** The client's plan for a month: budget in paise (for paid_ads_summary), number of ads, who pays, pay date. */
function paid_ads_plan(int $clientId, DateTimeImmutable $month): ?array
{
    $plan = one('SELECT * FROM client_ad_month_plans WHERE client_id=? AND plan_month=?', [$clientId, $month->format('Y-m-01')]);
    if (!$plan) return null;
    $plan['budget_rupees'] = $plan['budget'];
    $plan['budget'] = (int) round((float) $plan['budget'] * 100);
    $plan['ad_count'] = (int) $plan['ad_count'];
    return $plan;
}

/** Plans from this month on (soonest first), with what was used in each month. */
function paid_ads_plans_ahead(int $clientId): array
{
    return rows("SELECT p.*,(SELECT COALESCE(SUM(a.amount),0) FROM client_paid_ads a WHERE a.client_id=p.client_id AND a.deleted_at IS NULL AND a.ad_date>=p.plan_month AND a.ad_date<p.plan_month+INTERVAL 1 MONTH) AS used,
            (SELECT COUNT(*) FROM client_paid_ads a WHERE a.client_id=p.client_id AND a.deleted_at IS NULL AND a.ad_date>=p.plan_month AND a.ad_date<p.plan_month+INTERVAL 1 MONTH) AS used_ads
        FROM client_ad_month_plans p WHERE p.client_id=? AND p.plan_month>=? ORDER BY p.plan_month LIMIT 24", [$clientId, date('Y-m-01')]);
}

/** Validate the "Plan a month in advance" form. Returns the months (first days) and the values. */
function paid_ad_plan_input(): array
{
    $raw = is_string($_POST['plan_month'] ?? null) ? trim($_POST['plan_month']) : '';
    $first = DateTimeImmutable::createFromFormat('!Y-m', $raw);
    if (!$first || $first->format('Y-m') !== $raw) throw new InvalidArgumentException('Choose the month to plan.');
    if ($first < new DateTimeImmutable('first day of -12 months')) throw new InvalidArgumentException('Choose a month in the last year or ahead.');
    $repeat = (int) ($_POST['plan_repeat'] ?? 1);
    if (!isset(PAID_AD_PLAN_REPEAT[$repeat])) $repeat = 1;
    $budget = ad_money_input('plan_budget', 'the monthly budget');
    $count = paid_ads_number('plan_ads', 'Number of ads');
    if ($count > 999) throw new InvalidArgumentException('Number of ads must be 999 or less.');
    $payBy = trim(is_string($_POST['plan_pay_by'] ?? null) ? $_POST['plan_pay_by'] : '');
    $months = [];
    for ($i = 0; $i < $repeat; $i++) $months[] = $first->modify("+$i month")->format('Y-m-01');
    return [
        'months' => $months, 'budget' => $budget, 'ad_count' => $count,
        'paid_by' => ($_POST['plan_paid_by'] ?? '') === 'company' ? 'company' : 'client',
        'pay_by_date' => $payBy !== '' ? date_input('plan_pay_by') : null, // any date (future too)
        'note' => client_text_value($_POST['plan_note'] ?? '', 500, 'Note'),
    ];
}

/** List of planned months: budget, used, left, who pays, pay date (staff get edit / delete). */
function paid_ads_plans_list(array $plans, bool $staff, string $who, string $monthUrl, ?callable $hidden = null): void
{
    if (!$plans) { echo '<p class="muted">No months planned yet.</p>'; return; }
    ?>
    <div class="table-scroll"><table class="pa-stack pa-plan-table"><thead><tr><th>Month</th><th>Planned budget</th><th>Used</th><th>Left</th><th>Paid by</th><th><?= $staff ? 'Client will pay on' : 'You will pay on' ?></th><?= $staff ? '<th></th>' : '' ?></tr></thead><tbody>
    <?php foreach ($plans as $p): $budget = (int) round((float) $p['budget'] * 100); $used = (int) round((float) $p['used'] * 100); $left = $budget - $used; $m = substr($p['plan_month'], 0, 7); ?>
        <tr>
            <td data-label="Month"><span class="pa-cell"><a href="<?= h(sprintf($monthUrl, $m)) ?>"><strong><?= h(date('F Y', strtotime($p['plan_month']))) ?></strong></a><?php if ((string) $p['note'] !== ''): ?><small class="pa-notes"><?= h($p['note']) ?></small><?php endif; ?></span></td>
            <td class="pa-amount" data-label="Planned budget"><span class="pa-cell"><?= h(rupees_label($p['budget'])) ?><?php if ((int) $p['ad_count']): ?><small class="pa-paid-part"><?= (int) $p['used_ads'] ?> of <?= (int) $p['ad_count'] ?> ads</small><?php endif; ?></span></td>
            <td data-label="Used"><?= h(rupees_label($used / 100)) ?></td>
            <td data-label="Left"><span class="<?= $left < 0 ? 'pa-late' : 'af-left-text' ?>"><?= $left < 0 ? 'Over ' . h(rupees_label(-$left / 100)) : h(rupees_label($left / 100)) ?></span></td>
            <td data-label="Paid by"><?= $p['paid_by'] === 'company' ? '<span class="pa-who is-us">Bhavi Creations</span>' : '<span class="pa-who">' . h($who) . '</span>' ?></td>
            <td data-label="Pay on"><?= $p['pay_by_date'] ? '<span class="' . ($p['pay_by_date'] < today() ? 'pa-late' : '') . '">' . h(date('d M Y', strtotime($p['pay_by_date']))) . '</span>' : '<span class="muted">—</span>' ?></td>
            <?php if ($staff && $hidden): ?><td class="nowrap pa-actions"><a class="icon-button" href="<?= h(str_replace('#ads', '', sprintf($monthUrl, $m)) . '&plan_edit=1#plan-form') ?>" title="Edit" aria-label="Edit plan"><?= icon('edit') ?></a>
                <form method="post" class="inline-form" data-confirm="Delete the plan for <?= h(date('F Y', strtotime($p['plan_month']))) ?>?"><?= $hidden() ?><input type="hidden" name="action" value="delete_plan"><input type="hidden" name="plan_id" value="<?= (int) $p['id'] ?>"><button type="submit" class="icon-button danger" title="Delete" aria-label="Delete plan"><?= icon('delete') ?></button></form></td><?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php
}


/* ===== Payments for each ad, with dates (many per ad); the client sees them after Send ===== */

/** Payments of the given ads, grouped by ad id (oldest first). $sharedOnly: only those sent to the client. */
function paid_ads_payments(array $ads, bool $sharedOnly = false): array
{
    $ids = array_values(array_unique(array_map(static fn($a) => (int) $a['id'], $ads)));
    if (!$ids) return [];
    $map = [];
    foreach (rows('SELECT * FROM client_ad_payments WHERE ad_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' . ($sharedOnly ? ' AND shared_at IS NOT NULL' : '') . ' ORDER BY pay_date,id', $ids) as $p) $map[(int) $p['ad_id']][] = $p;
    return $map;
}

/** Client view: paid / balance from the payments that were sent to the client only. */
function paid_ads_apply_shared(array $ads, array $shared): array
{
    foreach ($ads as &$ad) {
        $paid = array_sum(array_map(static fn($p) => (int) round((float) $p['amount'] * 100), $shared[(int) $ad['id']] ?? []));
        $ad['client_paid_amount'] = decimal_money(min($paid, (int) round((float) $ad['amount'] * 100)));
        $ad['payment_status'] = paid_ad_balance($ad) > 0 ? 'pending' : 'paid';
        if ($ad['payment_status'] === 'paid') $ad['pay_by_date'] = null;
    }
    return $ads;
}

/** Keep the ad's paid total, status and "payment done" time in step with its payments. */
function paid_ad_refresh(int $adId): void
{
    query("UPDATE client_paid_ads a SET a.client_paid_amount=(SELECT COALESCE(SUM(p.amount),0) FROM client_ad_payments p WHERE p.ad_id=a.id) WHERE a.id=?", [$adId]);
    query("UPDATE client_paid_ads SET payment_status=IF(client_paid_amount>=amount,'paid','pending'),
            payment_done_at=IF(client_paid_amount>=amount,COALESCE(payment_done_at,NOW()),NULL),
            pay_by_date=IF(client_paid_amount>=amount,NULL,pay_by_date) WHERE id=?", [$adId]);
}

/** Record one payment for an ad (not yet sent to the client). */
function paid_ad_add_payment(array $ad, string $date, string $amount, string $note): void
{
    query('INSERT INTO client_ad_payments (ad_id,client_id,pay_date,amount,note,created_by) VALUES (?,?,?,?,?,?)', [$ad['id'], $ad['client_id'], $date, $amount, $note, current_user()['id']]);
    paid_ad_refresh((int) $ad['id']);
}

/** Payments not yet sent to the client: [count, total paise]. */
function paid_ads_unsent(int $clientId): array
{
    $r = one('SELECT COUNT(*) AS n,COALESCE(SUM(p.amount),0) AS s FROM client_ad_payments p JOIN client_paid_ads a ON a.id=p.ad_id AND a.deleted_at IS NULL WHERE p.client_id=? AND p.shared_at IS NULL', [$clientId]);
    return [(int) $r['n'], (int) round((float) $r['s'] * 100)];
}

/** Send every unsent payment to the client (they see it on their report) and tell them. Returns how many. */
function paid_ads_share_payments(array $client): int
{
    $list = rows('SELECT p.*,a.ad_date,a.amount AS ad_amount,a.client_paid_amount FROM client_ad_payments p JOIN client_paid_ads a ON a.id=p.ad_id AND a.deleted_at IS NULL WHERE p.client_id=? AND p.shared_at IS NULL ORDER BY p.pay_date,p.id', [$client['id']]);
    if (!$list) return 0;
    query('UPDATE client_ad_payments SET shared_at=NOW() WHERE client_id=? AND shared_at IS NULL', [$client['id']]);
    $lines = array_map(static fn($p) => '• ' . date('d M Y', strtotime($p['pay_date'])) . ' · ' . rupees_label($p['amount']) . ' for the ad of ' . date('d M Y', strtotime($p['ad_date']))
        . (paid_ad_balance(['amount' => $p['ad_amount'], 'client_paid_amount' => $p['client_paid_amount']]) > 0 ? ' · balance ' . rupees_label(paid_ad_balance(['amount' => $p['ad_amount'], 'client_paid_amount' => $p['client_paid_amount']]) / 100) : ' · payment done'), array_slice($list, 0, 15));
    $total = array_sum(array_map(static fn($p) => (int) round((float) $p['amount'] * 100), $list));
    paid_ads_notify_client($client, 'Payment received · Paid ads', 'We received ' . rupees_label($total / 100) . ' from you (' . substr($list[0]['ad_date'], 0, 7) . "). Thank you!\n" . implode("\n", $lines));
    return count($list);
}

/** "+ Add payment" form for one ad: date (any), amount (up to the balance), note. */
function paid_ad_payment_form(array $ad, callable $hidden, bool $open = false): string
{
    $bal = paid_ad_balance($ad);
    if ($bal <= 0) return '';
    return '<details class="pa-addpay"' . ($open ? ' open' : '') . '><summary>' . icon('plus') . ' Add payment</summary><form method="post" class="pa-addpay-form">' . $hidden((int) $ad['id'])
        . '<input type="hidden" name="action" value="receive_part">'
        . '<label><span>Paid on</span><input type="date" name="received_date" required value="' . h(today()) . '"></label>'
        . '<label><span>Amount (₹)</span><input type="number" name="received_amount" min="0.01" max="' . h(decimal_money($bal)) . '" step="0.01" required value="' . h(decimal_money($bal)) . '"></label>'
        . '<label class="pa-addpay-note"><span>Note</span><input name="received_note" maxlength="500" placeholder="e.g. GPay"></label>'
        . '<button type="submit" class="pa-done-btn">' . icon('check') . ' Save payment</button></form></details>';
}

/** Dated payments of one ad. Staff see "Sent / Not sent yet" and can delete one. */
function paid_ad_payments_list(array $payments, ?callable $hidden = null): string
{
    if (!$payments) return '';
    $html = '<ul class="pa-paylist">';
    foreach ($payments as $p) {
        $html .= '<li><span>' . h(date('d M Y', strtotime($p['pay_date']))) . '</span><b>' . h(rupees_label($p['amount'])) . '</b>';
        if ($hidden) {
            $html .= $p['shared_at'] ? '<em class="is-sent" title="Client can see it">✓ Sent</em>' : '<em class="is-draft" title="Click Send to client so the client sees it">Not sent</em>';
            $html .= '<form method="post" class="pa-paydel" data-confirm="Delete this payment of ' . h(rupees_label($p['amount'])) . '?">' . $hidden((int) $p['ad_id']) . '<input type="hidden" name="action" value="delete_payment"><input type="hidden" name="payment_id" value="' . (int) $p['id'] . '"><button type="submit" title="Delete payment" aria-label="Delete payment">×</button></form>';
        }
        if ((string) $p['note'] !== '') $html .= '<small>' . h($p['note']) . '</small>';
        $html .= '</li>';
    }
    return $html . '</ul>';
}

/** Staff table of ads (This month / Advance tabs). */
function paid_ads_staff_table(array $ads, array $payments, array $client, callable $hidden, string $editUrl, bool $showMonth = false): void
{
    $totals = paid_ads_totals($ads);
    $name = (string) $client['client_name'];
    ?>
    <div class="table-scroll"><table class="pa-table pa-stack"><thead><tr><th>Date</th><th>Reel / poster</th><th>Amount</th><th>Paid by · payments</th><th>Results</th><th></th></tr></thead><tbody>
    <?php foreach ($ads as $ad): $bal = paid_ad_balance($ad); $pays = $payments[(int) $ad['id']] ?? []; ?><tr>
        <td class="nowrap" data-label="Date"><span class="pa-cell"><?= h($showMonth ? date('d M Y', strtotime($ad['ad_date'])) : paid_ad_dates($ad)) ?><?= paid_ad_planned_badge($ad) ?></span></td>
        <td data-label="Reel / poster"><div class="pa-creative"><?= paid_ad_preview($ad) ?><span><strong><?= h(PAID_AD_CREATIVES[$ad['creative_type']] ?? 'Ad') ?> <small class="pa-platform">· <?= h(CLIENT_AD_PLATFORMS[$ad['platform']] ?? 'Other') ?></small></strong><?php if ($ad['title'] !== ''): ?><small><?= h($ad['title']) ?></small><?php endif; ?><?= paid_ad_link($ad) ?><?php if ((string) $ad['notes'] !== ''): ?><small class="pa-notes"><?= nl2br(h($ad['notes'])) ?></small><?php endif; ?></span></div></td>
        <td class="pa-amount" data-label="Amount"><?= h(rupees_label($ad['amount'])) ?></td>
        <td data-label="Paid by"><div class="pa-paycell"><?= $ad['paid_by'] === 'company' ? '<span class="pa-who is-us">Bhavi Creations</span>' : '<span class="pa-who">' . h($name) . '</span>' ?><?= paid_ad_payment_badge($ad, $name) ?>
            <?= paid_ad_payments_list($pays, $hidden) ?>
            <?= paid_ad_payment_form($ad, $hidden) ?>
            <?php if ($bal > 0): ?><form method="post" class="pa-inline" data-confirm="Mark the balance <?= h(rupees_label($bal / 100)) ?> as received today?"><?= $hidden((int) $ad['id']) ?><input type="hidden" name="action" value="mark_paid"><button type="submit" class="pa-link-btn">Full balance received today</button></form>
            <?php elseif ($pays): ?><form method="post" class="pa-inline" data-confirm="Remove all payments of this ad and mark it Payment pending?"><?= $hidden((int) $ad['id']) ?><input type="hidden" name="action" value="mark_pending"><button type="submit" class="pa-link-btn">Mark pending</button></form><?php endif; ?>
        </div></td>
        <td data-label="Results"><div class="pa-results"><span><b><?= number_format((int) $ad['reach']) ?></b> reach</span><span><b><?= number_format((int) $ad['clicks']) ?></b> clicks</span><span class="is-leads"><b><?= number_format((int) $ad['leads']) ?></b> leads</span></div></td>
        <td class="nowrap pa-actions"><a class="icon-button" href="<?= h(sprintf($editUrl, substr($ad['ad_date'], 0, 7), (int) $ad['id'])) ?>" title="Edit" aria-label="Edit"><?= icon('edit') ?></a>
            <form method="post" class="inline-form" data-confirm="Delete this paid ad?"><?= $hidden((int) $ad['id']) ?><input type="hidden" name="action" value="delete_ad"><button type="submit" class="icon-button danger" title="Delete" aria-label="Delete"><?= icon('delete') ?></button></form></td>
    </tr>
    <?php endforeach; ?>
    </tbody><tfoot><tr><th colspan="2" data-label="">Total · <?= $totals['count'] ?> <?= $totals['count'] === 1 ? 'ad' : 'ads' ?></th><th class="pa-amount" data-label="Budget"><?= h(rupees_label($totals['spent'] / 100)) ?></th><th data-label="Paid · balance"><span class="pa-cell"><span>Paid <?= h(rupees_label($totals['client_paid'] / 100)) ?></span><?= $totals['pending'] ? '<span class="pa-pay is-pending">' . h(rupees_label($totals['pending'] / 100)) . ' pending</span>' : '<span class="pa-pay is-done">✓ All paid</span>' ?></span></th><th data-label="Results"><div class="pa-results"><span><b><?= number_format($totals['reach']) ?></b> reach</span><span><b><?= number_format($totals['clicks']) ?></b> clicks</span><span class="is-leads"><b><?= number_format($totals['leads']) ?></b> leads</span></div></th><th></th></tr></tfoot></table></div>
    <?php
}

/** Client: one ad card with its dated payments (only those sent). */
function paid_ads_client_card(array $ad, array $payments): void
{
    ?>
    <article class="pa-item">
        <?= paid_ad_preview($ad) ?>
        <div class="pa-item-body">
            <div class="pa-item-top"><span class="wr-type"><?= h(PAID_AD_CREATIVES[$ad['creative_type']] ?? 'Ad') ?></span><small><?= h(paid_ad_dates($ad)) ?> · <?= h(CLIENT_AD_PLATFORMS[$ad['platform']] ?? 'Other') ?></small><?= paid_ad_planned_badge($ad) ?></div>
            <?php if ($ad['title'] !== ''): ?><strong class="pa-item-title"><?= h($ad['title']) ?></strong><?php endif; ?><?= paid_ad_link($ad) ?>
            <div class="pa-item-money"><b><?= h(rupees_label($ad['amount'])) ?></b><span class="pa-who<?= $ad['paid_by'] === 'company' ? ' is-us' : '' ?>"><?= $ad['paid_by'] === 'company' ? 'Paid by Bhavi Creations' : 'Paid by you' ?></span><?= paid_ad_payment_badge($ad, 'you') ?></div>
            <?php if ($payments): ?><div class="pa-item-pays"><span>Your payments</span><?= paid_ad_payments_list($payments) ?></div><?php endif; ?>
            <dl class="pa-item-stats"><div><dt>Reach</dt><dd><?= number_format((int) $ad['reach']) ?></dd></div><div><dt>Clicks</dt><dd><?= number_format((int) $ad['clicks']) ?></dd></div><div><dt>Leads</dt><dd><?= number_format((int) $ad['leads']) ?></dd></div></dl>
            <?php if ((string) $ad['notes'] !== ''): ?><p class="pa-item-note"><?= nl2br(h($ad['notes'])) ?></p><?php endif; ?>
        </div>
    </article>
    <?php
}

/** Ads dated from next month on (added in advance). */
function paid_ads_advance_rows(int $clientId): array
{
    return rows('SELECT * FROM client_paid_ads WHERE client_id=? AND deleted_at IS NULL AND ad_date>=? ORDER BY ad_date,id', [$clientId, date('Y-m-01', strtotime('first day of next month'))]);
}
