<?php
// Content schedule: the Managing Director sets when each edited reel / poster goes out (e.g. 10 reels, one a day at 6 PM),
// with its files / links and where to post it. The assigned employee sees it, gets a reminder just before the time and ticks it Sent.
// Sent content appears in the client portal and can be approved for a separate posting date.
// Who can see an item: the Managing Director, the employee it is assigned to, and (after it is sent) the client.
require_once __DIR__.'/includes/layout.php';
require_once __DIR__.'/includes/content-schedule.php';
$user = require_roles(['admin', 'employee', 'client']);
$isAdmin = $user['role'] === 'admin';
$isClient = $user['role'] === 'client';
$error = null;
if ($isClient) {
    $myClient = one('SELECT id,client_name FROM clients WHERE user_id=? AND is_active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1', [$user['id']]);
    if (!$myClient) fail(403, 'Your client account is unavailable.');
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD','POST'], true)) fail(405, 'Method not allowed.');
}

/** Image / video thumbnails (click to play or view in the page), other files as chips, plus links. */
function schedule_media_preview(array $files, array $links, bool $big = false): void
{
    if (!$files && !$links) return;
    echo '<div class="scp-media'.($big ? ' is-big' : '').'">';
    foreach ($files as $f) {
        $src = 'content-schedule-file.php?id='.(int) $f['id'];
        $mime = strtolower((string) $f['mime_type']);
        $name = (string) $f['original_name'];
        $kind = str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml' ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : '');
        if ($kind === 'image') {
            echo '<button type="button" class="scp-thumb" data-preview="image" data-src="'.h($src).'" data-name="'.h($name).'" title="View '.h($name).'"><img src="'.h($src).'" alt="'.h($name).'" loading="lazy"></button>';
        } elseif ($kind === 'video') {
            echo '<button type="button" class="scp-thumb is-video" data-preview="video" data-src="'.h($src).'" data-name="'.h($name).'" title="Play '.h($name).'"><video src="'.h($src).'#t=0.5" preload="metadata" muted playsinline></video><span class="scp-play" aria-hidden="true">&#9654;</span></button>';
        } else {
            echo '<a class="scp-chip" href="'.h($src).'" target="_blank" rel="noopener" title="'.h($name.' · '.schedule_file_size((int) $f['file_size'])).'">📎 '.h(mb_strimwidth($name, 0, 28, '…')).'</a>';
        }
        echo '<a class="scp-dl" href="'.h($src).'&amp;mode=download" title="Download '.h($name).'" aria-label="Download '.h($name).'">⬇</a>';
    }
    foreach ($links as $i => $url) echo '<a class="scp-chip" href="'.h($url).'" target="_blank" rel="noopener noreferrer" title="'.h($url).'">🔗 Link'.(count($links) > 1 ? ' '.($i + 1) : '').'</a>';
    echo '</div>';
}

/** Styles + one shared viewer dialog for the thumbnails above. */
function schedule_preview_assets(): void
{ ?>
<style>
.scp-media{display:flex;flex-wrap:wrap;align-items:flex-start;gap:6px;margin-top:8px}
.scp-thumb{position:relative;width:64px;height:64px;padding:0;border:1px solid #d7deea;border-radius:10px;overflow:hidden;background:#0f172a;cursor:pointer}
.scp-media.is-big .scp-thumb{width:150px;height:150px;border-radius:14px}
.scp-thumb img,.scp-thumb video{width:100%;height:100%;object-fit:cover;display:block;pointer-events:none}
.scp-thumb:hover,.scp-thumb:focus-visible{border-color:#1659ad;box-shadow:0 0 0 2px rgba(22,89,173,.25)}
.scp-play{position:absolute;inset:0;display:grid;place-items:center;color:#fff;font-size:20px;text-shadow:0 1px 4px rgba(0,0,0,.6);background:rgba(0,0,0,.18)}
.scp-media.is-big .scp-play{font-size:34px}
.scp-chip,.scp-dl{display:inline-flex;align-items:center;padding:2px 9px;border:1px solid #d7deea;border-radius:999px;background:#fff;font-size:12px;font-weight:600;text-decoration:none;white-space:nowrap;align-self:center}
.scp-dl{padding:2px 7px;margin-left:-3px}
.scp-chip:hover,.scp-dl:hover{border-color:#1659ad}
.scp-viewer{max-width:min(960px,94vw);width:auto;padding:0;border:0;border-radius:16px;background:#0f172a;color:#fff}
.scp-viewer::backdrop{background:rgba(2,6,23,.75)}
.scp-viewer-head{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 14px;font-size:14px;font-weight:600}
.scp-viewer-head a,.scp-viewer-head button{color:#fff;background:none;border:1px solid rgba(255,255,255,.35);border-radius:999px;padding:3px 11px;font:inherit;font-size:13px;cursor:pointer;text-decoration:none}
.scp-viewer-body{display:grid;place-items:center;padding:0 14px 14px}
.scp-viewer-body img,.scp-viewer-body video{max-width:100%;max-height:78vh;border-radius:10px;display:block}
.scp-sent{display:block;margin-top:3px;font-size:12px;color:#15803d;font-weight:600}
.scp-day{margin:0 0 18px}
.scp-day h2{display:flex;align-items:center;gap:10px;font-size:16px;margin:0 0 10px}
.scp-day h2 em{font-style:normal;font-size:12px;font-weight:600;color:#64748b}
.scp-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:12px}
.scp-card{border:1px solid #e2e8f0;border-radius:14px;padding:14px;background:#fff}
.scp-card h3{margin:0 0 4px;font-size:15px}
.scp-meta{font-size:12px;color:#64748b}
.scp-caption{margin:8px 0 0;font-size:13px;white-space:pre-wrap;color:#334155}
</style>
<dialog class="scp-viewer" data-scp-viewer><div class="scp-viewer-head"><span data-scp-name></span><span><a data-scp-dl href="#">⬇ Download</a> <button type="button" data-scp-close aria-label="Close">✕</button></span></div><div class="scp-viewer-body" data-scp-body></div></dialog>
<script>
(() => {
    const dlg = document.querySelector('[data-scp-viewer]'); if (!dlg) return;
    const body = dlg.querySelector('[data-scp-body]');
    document.addEventListener('click', e => {
        const t = e.target.closest('[data-preview]'); if (!t) return;
        e.preventDefault();
        body.innerHTML = '';
        const el = document.createElement(t.dataset.preview === 'video' ? 'video' : 'img');
        el.src = t.dataset.src;
        if (el.tagName === 'VIDEO') { el.controls = true; el.autoplay = true; el.playsInline = true; } else { el.alt = t.dataset.name; }
        body.appendChild(el);
        dlg.querySelector('[data-scp-name]').textContent = t.dataset.name;
        dlg.querySelector('[data-scp-dl]').href = t.dataset.src + '&mode=download';
        dlg.showModal();
    });
    const close = () => { body.innerHTML = ''; if (dlg.open) dlg.close(); };
    dlg.querySelector('[data-scp-close]').addEventListener('click', close);
    dlg.addEventListener('click', e => { if (e.target === dlg) close(); });
    dlg.addEventListener('close', () => { body.innerHTML = ''; }); // stops the video
})();
</script>
<?php }
$now = date('Y-m-d H:i:s');

$mode = $isAdmin && (isset($_GET['add']) || isset($_GET['id'])) ? 'form' : 'list';
$id = (int) ($_GET['id'] ?? 0);
$record = $isAdmin && $id ? one('SELECT * FROM content_schedule WHERE id=? AND deleted_at IS NULL', [$id]) : null;
if ($isAdmin && $id && !$record) fail(404, 'Schedule not found.');
$clientList = rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL AND is_active=1 ORDER BY client_name');
$employeeList = $isAdmin ? rows("SELECT u.id,u.full_name,d.name AS department_name FROM users u JOIN employee_profiles ep ON ep.user_id=u.id LEFT JOIN departments d ON d.id=ep.department_id WHERE u.role='employee' AND u.account_status='active' AND u.deleted_at IS NULL ORDER BY u.full_name") : [];

/** "2026-11-20" + "18:00" → "2026-11-20 18:00:00", or an error naming the row. */
function schedule_datetime(string $date, string $time, string $label): string
{
    $value = trim($date).' '.trim($time);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value);
    if (!$dt || $dt->format('Y-m-d H:i') !== $value) throw new InvalidArgumentException('Choose a valid date and time for '.$label.'.');
    return $dt->format('Y-m-d H:i:s');
}

function schedule_sent_item(int $id, array $user, bool $lock = false): ?array
{
    $item = one("SELECT s.*,c.client_name,c.user_id AS client_user_id FROM content_schedule s JOIN clients c ON c.id=s.client_id
        WHERE s.id=? AND s.purpose='send' AND s.status='done' AND s.deleted_at IS NULL AND c.deleted_at IS NULL".($lock ? ' FOR UPDATE' : ''), [$id]);
    if (!$item) return null;
    return match ($user['role']) {
        'admin' => $item,
        'client' => (int) $item['client_user_id'] === (int) $user['id'] ? $item : null,
        default => (int) $item['employee_id'] === (int) $user['id'] ? $item : null,
    };
}

if (isset($_GET['publish'])) {
    $source = schedule_sent_item((int) $_GET['publish'], $user);
    if (!$source) fail(404, 'Sent item not found.');
    $posting = one('SELECT id,scheduled_at,status FROM content_schedule WHERE source_schedule_id=? AND deleted_at IS NULL', [$source['id']]);
    if (($posting['status'] ?? '') === 'done') fail(409, 'This item is already posted.');
    $mode = 'publish';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'upload_chunk') {
            // Big videos come in small pieces (see the uploader script in the form), so no server upload limit is hit.
            header('Content-Type: application/json; charset=utf-8');
            try {
                if (!$isAdmin) throw new InvalidArgumentException('Invalid request.');
                @set_time_limit(300);
                echo json_encode(schedule_receive_chunk());
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Upload failed. Please try again.']);
                if (!$e instanceof InvalidArgumentException) error_log('Content schedule chunk: '.$e->getMessage());
            }
            exit;
        }
        if ($action === 'schedule_publish' && $mode === 'publish') {
            $when = schedule_datetime(optional_text('publish_date', 10), optional_text('publish_time', 5), 'posting');
            if ($when <= $now) throw new InvalidArgumentException('Choose a future posting date and time.');
            if (($_POST['approved'] ?? '') !== '1') throw new InvalidArgumentException('Confirm approval before scheduling the post.');
            db()->beginTransaction();
            $sent = schedule_sent_item((int) $source['id'], $user, true);
            if (!$sent) throw new InvalidArgumentException('Sent item is no longer available.');
            $previous = one('SELECT id,status,deleted_at,scheduled_at FROM content_schedule WHERE source_schedule_id=? FOR UPDATE', [$sent['id']]);
            if ($previous && !$previous['deleted_at'] && $previous['status'] === 'done') throw new InvalidArgumentException('This item is already posted.');
            $changed = !$previous || $previous['deleted_at'] || $previous['status'] !== 'scheduled' || $previous['scheduled_at'] !== $when;
            if ($previous && $changed) {
                query("UPDATE content_schedule SET client_id=?,employee_id=?,content_type=?,title=?,platforms=?,media_link=?,caption=?,
                    scheduled_at=?,status='scheduled',reminded_at=NULL,deleted_at=NULL,done_at=NULL,done_by=NULL,done_note='' WHERE id=?",
                    [$sent['client_id'],$sent['employee_id'],$sent['content_type'],$sent['title'],$sent['platforms'],$sent['media_link'],$sent['caption'],$when,$previous['id']]);
            } elseif (!$previous) {
                query("INSERT INTO content_schedule (client_id,employee_id,content_type,title,platforms,media_link,caption,scheduled_at,created_by,purpose,source_schedule_id)
                    VALUES (?,?,?,?,?,?,?,?,?,'publish',?)",
                    [$sent['client_id'],$sent['employee_id'],$sent['content_type'],$sent['title'],$sent['platforms'],$sent['media_link'],$sent['caption'],$when,$user['id'],$sent['id']]);
            }
            if ($isClient && $changed) {
                $title = mb_substr('Client approved posting · '.$sent['client_name'], 0, 200);
                $message = $sent['title'].' · '.date('d M Y, h:i A', strtotime($when));
                if ($sent['employee_id']) {
                    query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message) VALUES (?,?,'general',?,?)",
                        [$sent['employee_id'],$user['id'],$title,$message]);
                } else {
                    query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message)
                        SELECT id,?,'general',?,? FROM users WHERE role='admin' AND account_status='active' AND deleted_at IS NULL",
                        [$user['id'],$title,$message]);
                }
            }
            db()->commit();
            flash('Approved content scheduled for posting.');
            $tab = $when <= date('Y-m-d H:i:s', time() + SCHEDULE_REMIND_BEFORE_MIN * 60) ? 'due' : 'upcoming';
            redirect('content-schedule.php'.($isClient ? '' : '?purpose=publish&tab='.$tab));
        }
        if ($isClient) fail(403, 'You do not have permission to change this schedule.');
        if ($action === 'mark_done' || $action === 'mark_scheduled') {
            $itemId = positive_id($_POST['id'] ?? null);
            db()->beginTransaction();
            $item = one('SELECT id,employee_id,purpose,status FROM content_schedule WHERE id=? AND deleted_at IS NULL FOR UPDATE', [$itemId]);
            if (!$item || (!$isAdmin && (int) $item['employee_id'] !== (int) $user['id'])) throw new InvalidArgumentException('Schedule not found.');
            if ($action === 'mark_done') {
                if ($item['status'] === 'cancelled') throw new InvalidArgumentException('This schedule was cancelled.');
                $changed = query("UPDATE content_schedule SET status='done',done_at=NOW(),done_by=?,done_note=? WHERE id=? AND status='scheduled'", [$user['id'], optional_text('done_note', 1000), $itemId])->rowCount();
                // Let the client know it is ready to see on their Content page.
                $sentItem = $changed && $item['purpose'] === 'send' ? one('SELECT s.title,s.content_type,s.platforms,c.user_id AS client_user_id FROM content_schedule s JOIN clients c ON c.id=s.client_id WHERE s.id=?', [$itemId]) : null;
                if ($sentItem && $sentItem['client_user_id']) {
                    query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message) VALUES (?,?,'general',?,?)", [$sentItem['client_user_id'], $user['id'], mb_substr('Content sent: '.(SCHEDULE_TYPES[$sentItem['content_type']] ?? 'Post').' · '.$sentItem['title'], 0, 200), 'Sent on '.date('d M Y, h:i A').($sentItem['platforms'] !== '' ? ' — for '.$sentItem['platforms'] : '').'. Open Content to view it.']);
                }
                $message = $item['purpose'] === 'publish' ? 'Marked as posted.' : 'Marked as sent. The client can now see it.';
            } else {
                if (one('SELECT id FROM content_schedule WHERE source_schedule_id=? AND deleted_at IS NULL', [$itemId])) {
                    throw new InvalidArgumentException('Remove the linked posting schedule before undoing delivery.');
                }
                query("UPDATE content_schedule SET status='scheduled',done_at=NULL,done_by=NULL WHERE id=? AND status='done'", [$itemId]);
                $message = 'Moved back to scheduled.';
            }
            db()->commit();
            flash($message);
            if (($_POST['return'] ?? '') === 'dashboard') redirect(dashboard_path(['role'=>$user['real_role']??$user['role']] + $user));
            redirect('content-schedule.php?'.http_build_query(['tab'=>$_GET['tab']??'upcoming','purpose'=>$_GET['purpose']??'']));
        }
        if (!$isAdmin) throw new InvalidArgumentException('Invalid request.');
        if ($action === 'delete_schedule') {
            $delId = positive_id($_POST['id'] ?? null);
            db()->beginTransaction();
            one('SELECT id FROM content_schedule WHERE id=? FOR UPDATE', [$delId]);
            if (one('SELECT id FROM content_schedule WHERE source_schedule_id=? AND deleted_at IS NULL', [$delId])) {
                throw new InvalidArgumentException('Remove the linked posting schedule before deleting this delivery.');
            }
            query('UPDATE content_schedule SET deleted_at=NOW() WHERE id=? AND deleted_at IS NULL', [$delId]);
            $files = rows('SELECT file_path FROM content_schedule_files WHERE schedule_id=?', [$delId]);
            query('DELETE FROM content_schedule_files WHERE schedule_id=?', [$delId]);
            db()->commit();
            foreach ($files as $file) @unlink(schedule_file_abs_path($file['file_path']));
            flash('Schedule deleted.');
            redirect('content-schedule.php');
        }
        if ($action !== 'save_schedule') throw new InvalidArgumentException('Invalid request.');

        $clientId = positive_id($_POST['client_id'] ?? null);
        if (!one('SELECT id FROM clients WHERE id=? AND deleted_at IS NULL', [$clientId])) throw new InvalidArgumentException('Choose a client.');
        $employeeId = (int) ($_POST['employee_id'] ?? 0) ?: null;
        if ($employeeId && !in_array($employeeId, array_map('intval', array_column($employeeList, 'id')), true)) throw new InvalidArgumentException('Choose a valid employee.');
        $type = (string) ($_POST['content_type'] ?? 'reel');
        if (!isset(SCHEDULE_TYPES[$type])) $type = 'other';
        $purpose = $record['purpose'] ?? ($_POST['purpose'] ?? 'send');
        if (!is_string($purpose) || !isset(SCHEDULE_PURPOSES[$purpose])) throw new InvalidArgumentException('Choose a schedule type.');
        $platforms = array_values(array_intersect(SCHEDULE_PLATFORMS, (array) ($_POST['platforms'] ?? [])));
        $platformText = implode(', ', $platforms);
        $caption = optional_text('caption', 5000);

        $posted = $_POST['items'] ?? [];
        if (!is_array($posted) || count($posted) > 100) throw new InvalidArgumentException('Add up to 100 items at a time.');
        $items = [];
        $usedTokens = [];
        foreach ($posted as $idx => $row) {
            if (!is_array($row)) throw new InvalidArgumentException('Invalid item.');
            $title = trim((string) ($row['title'] ?? ''));
            $label = 'item '.(count($items) + 1);
            $pending = schedule_pending_files(array_diff((array) ($row['uploaded'] ?? []), $usedTokens)); // finished chunked uploads
            $usedTokens = array_merge($usedTokens, array_column($pending, 'token'));
            $files = array_merge(schedule_uploaded_files((int) $idx, $label), $pending);
            if ($title === '' && trim((string) ($row['date'] ?? '')) === '' && !$files && trim((string) ($row['links'] ?? '')) === '') continue;
            if ($title === '' || mb_strlen($title) > 255) throw new InvalidArgumentException('Enter a name for '.$label.' (e.g. Reel 1).');
            $when = schedule_datetime((string) ($row['date'] ?? ''), (string) ($row['time'] ?? ''), $label.' ('.$title.')');
            $items[] = ['title' => $title, 'scheduled_at' => $when, 'media_link' => implode("\n", schedule_links_input((string) ($row['links'] ?? ''), $label.' ('.$title.')')), 'files' => $files];
        }
        if (!$items) throw new InvalidArgumentException('Add at least one item with a date and time.');

        $savedPaths = [];
        db()->beginTransaction();
        if ($record) {
            $locked = one('SELECT * FROM content_schedule WHERE id=? AND deleted_at IS NULL FOR UPDATE', [$id]);
            if (!$locked || $locked['source_schedule_id'] || one('SELECT id FROM content_schedule WHERE source_schedule_id=? AND deleted_at IS NULL', [$id])) {
                throw new InvalidArgumentException('Manage the linked item from the posting schedule.');
            }
            $record = $locked;
            $it = $items[0];
            // A new time means a new reminder.
            $resetReminder = $it['scheduled_at'] !== $record['scheduled_at'] || (int) $record['employee_id'] !== (int) $employeeId;
            $status = (string) ($_POST['status'] ?? $record['status']);
            if (!isset(SCHEDULE_STATUSES[$status])) $status = 'scheduled';
            $doneSql = $status === 'done' ? ($record['status'] === 'done' ? '' : ',done_at=NOW(),done_by='.(int) $user['id']) : ',done_at=NULL,done_by=NULL';
            query('UPDATE content_schedule SET client_id=?,employee_id=?,content_type=?,title=?,platforms=?,media_link=?,caption=?,scheduled_at=?,status=?'.$doneSql.($resetReminder ? ',reminded_at=NULL' : '').' WHERE id=?', [$clientId, $employeeId, $type, $it['title'], $platformText, $it['media_link'], $caption, $it['scheduled_at'], $status, $id]);
            // Files ticked for removal.
            $removeIds = array_map('intval', (array) ($_POST['remove_files'] ?? []));
            if ($removeIds) {
                $gone = rows('SELECT id,file_path FROM content_schedule_files WHERE schedule_id=? AND id IN ('.implode(',', array_fill(0, count($removeIds), '?')).')', array_merge([$id], $removeIds));
                foreach ($gone as $g) query('DELETE FROM content_schedule_files WHERE id=?', [$g['id']]);
                $removePaths = array_column($gone, 'file_path');
            }
            $savedPaths = schedule_save_files($id, $it['files'], (int) $user['id']);
        } else {
            foreach ($items as $it) {
                query('INSERT INTO content_schedule (client_id,employee_id,content_type,title,platforms,media_link,caption,scheduled_at,created_by,purpose) VALUES (?,?,?,?,?,?,?,?,?,?)', [$clientId, $employeeId, $type, $it['title'], $platformText, $it['media_link'], $caption, $it['scheduled_at'], $user['id'], $purpose]);
                $savedPaths = array_merge($savedPaths, schedule_save_files((int) db()->lastInsertId(), $it['files'], (int) $user['id']));
            }
        }
        db()->commit();
        foreach ($usedTokens as $t) unset($_SESSION['schedule_uploads'][$t]); // now recorded on the schedule
        foreach ($removePaths ?? [] as $p) @unlink(schedule_file_abs_path((string) $p));
        flash($record ? 'Schedule updated.' : count($items).' item'.(count($items) === 1 ? '' : 's').' scheduled.');
        redirect('content-schedule.php');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        foreach ($savedPaths ?? [] as $p) @unlink($p); // nothing saved, so drop the copied files too
        $error = mutation_error($e);
    }
}

if ($mode === 'publish') {
    $date = $_POST['publish_date'] ?? substr($posting['scheduled_at'] ?? '', 0, 10);
    $time = $_POST['publish_time'] ?? substr($posting['scheduled_at'] ?? '', 11, 5);
    page_start('Schedule posting', 'content-schedule.php');
    error_message($error);
    ?>
    <section class="panel">
        <h2><?= h($source['title']) ?> · <?= h($source['client_name']) ?></h2>
        <p>Sent to the client on <?= h(date('d M Y, h:i A', strtotime($source['done_at'] ?: $source['scheduled_at']))) ?>.</p>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="schedule_publish">
            <div class="fields">
                <div class="field"><label for="publish-date">Posting date</label><input type="date" id="publish-date" name="publish_date" min="<?= h(today()) ?>" required value="<?= h($date) ?>"></div>
                <div class="field"><label for="publish-time">Posting time</label><input type="time" id="publish-time" name="publish_time" required value="<?= h($time) ?>"></div>
                <div class="field full"><label><input type="checkbox" name="approved" value="1" required <?= $posting || ($_POST['approved'] ?? '') === '1' ? 'checked' : '' ?>> <?= $isClient ? 'I approve this content for posting' : 'The client approved this content for posting' ?></label></div>
            </div>
            <button type="submit" class="primary">Save posting schedule</button>
            <a class="button secondary" href="content-schedule.php<?= $isClient?'':'?tab=done' ?>"><?= $isClient?'Back to Content':'Back to completed items' ?></a>
        </form>
    </section>
    <?php
    page_end();
    exit;
}

if ($mode === 'form') {
    if ($record && $record['source_schedule_id']) redirect('content-schedule.php?publish='.(int) $record['source_schedule_id']);
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $v = static fn(string $k, string $d = ''): string => (string) ($isPost ? ($_POST[$k] ?? $d) : ($record[$k] ?? $d));
    $chosenPlatforms = $isPost ? (array) ($_POST['platforms'] ?? []) : ($record ? array_map('trim', explode(',', (string) $record['platforms'])) : ['Instagram', 'Facebook']);
    if ($isPost && is_array($_POST['items'] ?? null)) $items = array_values(array_filter($_POST['items'], 'is_array'));
    elseif ($record) $items = [['title' => $record['title'], 'date' => substr($record['scheduled_at'], 0, 10), 'time' => substr($record['scheduled_at'], 11, 5), 'links' => (string) $record['media_link']]];
    else $items = [];
    $recordFiles = $record ? (schedule_files_for([$id])[$id] ?? []) : [];
    if (!$items) $items = [['title' => '', 'date' => '', 'time' => '', 'links' => '']];
    // After a failed save, files already uploaded stay attached to their row (no need to upload a big video again).
    foreach ($items as $k => $it) $items[$k]['pending'] = schedule_pending_files((array) ($it['uploaded'] ?? []));
    page_start($record ? 'Edit schedule' : 'New schedule', 'content-schedule.php');
    error_message($error);
    ?>
<div class="ot-page">
    <header class="ot-head">
        <p class="ot-crumb">Dashboard / Content schedule / <?= $record ? 'Edit' : 'New' ?></p>
        <h1 class="ot-title"><?= $record ? h($record['title']) : 'Schedule content' ?></h1>
        <p class="ot-sub">Edited reels are not sent all at once: set the date and time each one goes to the client. The employee gets a reminder <?= SCHEDULE_REMIND_BEFORE_MIN ?> minutes before.</p>
    </header>
    <form method="post" class="vd-form" autocomplete="off" enctype="multipart/form-data" data-schedule-form><?= csrf_field() ?><input type="hidden" name="action" value="save_schedule">
        <section class="ot-card"><h2>1 · Client &amp; employee</h2>
            <div class="ot-form vd-grid">
                <label><span>Client *</span><select name="client_id" required><option value="">Select client</option><?php foreach ($clientList as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $v('client_id') === (string) $c['id'] ? 'selected' : '' ?>><?= h($c['client_name']) ?></option><?php endforeach; ?></select></label>
                <label><span>Employee responsible <small>(gets the reminder)</small></span><select name="employee_id"><option value="">Me (Managing Director)</option><?php foreach ($employeeList as $e): ?><option value="<?= (int) $e['id'] ?>" <?= $v('employee_id') === (string) $e['id'] ? 'selected' : '' ?>><?= h($e['full_name'].($e['department_name'] ? ' · '.$e['department_name'] : '')) ?></option><?php endforeach; ?></select></label>
                <?php if ($record): ?>
                    <label><span>Schedule type</span><input readonly value="<?= h(SCHEDULE_PURPOSES[$record['purpose']]) ?>"></label>
                    <label><span>Status</span><select name="status"><?php foreach (SCHEDULE_STATUSES as $k => $l): ?><option value="<?= $k ?>" <?= $v('status', 'scheduled') === $k ? 'selected' : '' ?>><?= h($k === 'done' && $record['purpose'] === 'publish' ? 'Posted' : $l) ?></option><?php endforeach; ?></select></label>
                <?php else: ?>
                    <label><span>Schedule type</span><select name="purpose"><?php foreach (SCHEDULE_PURPOSES as $key=>$label): ?><option value="<?= h($key) ?>" <?= $v('purpose','send') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                <?php endif; ?>
                <label><span>Content type</span><select name="content_type" data-type><?php foreach (SCHEDULE_TYPES as $k => $l): ?><option value="<?= $k ?>" <?= $v('content_type', 'reel') === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
            </div>
            <div class="sc-platforms"><span>Post on <small>(tick where it should be posted)</small></span><?php foreach (SCHEDULE_PLATFORMS as $p): ?><label><input type="checkbox" name="platforms[]" value="<?= h($p) ?>" <?= in_array($p, $chosenPlatforms, true) ? 'checked' : '' ?>> <?= h($p) ?></label><?php endforeach; ?></div>
            <div class="ot-form"><label><span>Caption / instructions <small>(optional, same for all)</small></span><textarea name="caption" maxlength="5000" rows="2" placeholder="Caption, hashtags or posting notes"><?= h($v('caption')) ?></textarea></label></div>
        </section>

        <?php if (!$record): ?>
        <section class="ot-card sc-quick"><h2>2 · Quick schedule <small class="ot-help">(fills the list below)</small></h2>
            <div class="ot-form sc-quick-grid">
                <label><span>How many</span><input type="number" min="1" max="100" value="10" data-q-count></label>
                <label><span>Name</span><input value="Reel" maxlength="200" data-q-name></label>
                <label><span>First date</span><input type="date" value="<?= h(date('Y-m-d', strtotime('+1 day'))) ?>" data-q-date></label>
                <label><span>Time</span><input type="time" value="18:00" data-q-time></label>
                <label><span>Gap</span><select data-q-gap><option value="1">Every day</option><option value="2">Every 2 days</option><option value="3">Every 3 days</option><option value="7">Every week</option><option value="0">Same day (hour gap)</option></select></label>
                <label data-q-hours-wrap hidden><span>Hours between</span><input type="number" min="1" max="23" value="3" data-q-hours></label>
            </div>
            <button type="button" class="ot-gold sc-fill" data-q-fill>Fill list</button>
        </section>
        <?php endif; ?>

        <section class="ot-card"><h2><?= $record ? '2' : '3' ?> · <?= $record ? 'Date &amp; time' : 'Items &amp; times' ?></h2>
            <div class="sc-rows" data-rows>
                <?php foreach ($items as $i => $it): ?>
                    <div class="ot-form sc-row">
                        <label><span>Name *</span><input name="items[<?= $i ?>][title]" maxlength="255" value="<?= h($it['title'] ?? '') ?>" placeholder="Reel 1"></label>
                        <label><span>Date *</span><input type="date" name="items[<?= $i ?>][date]" value="<?= h($it['date'] ?? '') ?>"></label>
                        <label><span>Time *</span><input type="time" name="items[<?= $i ?>][time]" value="<?= h($it['time'] ?? '') ?>"></label>
                        <label class="sc-files"><span>Files <small>(reel video, thumbnail…)</small></span><input type="file" name="item_files[<?= $i ?>][]" multiple accept="video/*,image/*,.pdf,.zip,.rar,.psd,.ai,.mp3,.wav,.doc,.docx,.ppt,.pptx,.txt"><span class="sc-uploaded" data-uploaded><?php foreach ($it['pending'] ?? [] as $pf): ?><span class="sc-up-chip">✓ <?= h($pf['name']) ?> <small><?= h(schedule_file_size($pf['size'])) ?></small><input type="hidden" name="items[<?= $i ?>][uploaded][]" value="<?= h($pf['token']) ?>"></span><?php endforeach; ?></span></label>
                        <label class="sc-links"><span>Links <small>(one per line)</small></span><textarea name="items[<?= $i ?>][links]" rows="1" placeholder="https://drive.google.com/..."><?= h($it['links'] ?? '') ?></textarea></label>
                        <?php if (!$record): ?><button type="button" class="icon-button danger" data-remove title="Remove" aria-label="Remove item"><?= icon('delete') ?></button><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($record && $recordFiles): ?>
                <div class="sc-saved-files"><span>Saved files <small>(tick to remove)</small></span>
                    <?php foreach ($recordFiles as $rf): ?><label><input type="checkbox" name="remove_files[]" value="<?= (int) $rf['id'] ?>"> <a href="content-schedule-file.php?id=<?= (int) $rf['id'] ?>" target="_blank" rel="noopener"><?= h($rf['original_name']) ?></a> <small class="muted"><?= h(schedule_file_size((int) $rf['file_size'])) ?></small></label><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <p class="ot-help">Videos up to <?= SCHEDULE_MAX_FILE_BYTES / 1024 ** 3 ?> GB each upload in small parts with a progress bar — keep this page open until it finishes. Images are saved in uploads/photos, videos in uploads/video.</p>
            <?php if (!$record): ?><button type="button" class="vd-add" data-add>+ Add one more</button><?php endif; ?>
        </section>
        <div class="ot-actions"><button class="ot-gold" type="submit"><?= $record ? 'Save' : 'Save schedule' ?></button><a href="content-schedule.php">Cancel</a></div>
    </form>
</div>
<style>
.sc-uploaded{display:flex;flex-wrap:wrap;gap:4px;margin-top:4px}
.sc-uploaded:empty{display:none}
.sc-up-chip{display:inline-flex;gap:4px;align-items:center;padding:2px 8px;border-radius:999px;background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;font-size:12px;font-weight:600}
.sc-progress{position:fixed;inset:0;z-index:1000;display:grid;place-items:center;background:rgba(15,23,42,.55)}
.sc-progress[hidden]{display:none}
.sc-progress-box{width:min(460px,92vw);padding:22px;border-radius:16px;background:#fff;box-shadow:0 20px 50px rgba(0,0,0,.3)}
.sc-progress-box h3{margin:0 0 6px;font-size:16px}
.sc-progress-file{margin:0 0 12px;font-size:13px;color:#475569;word-break:break-all}
.sc-progress-bar{height:12px;border-radius:999px;background:#e2e8f0;overflow:hidden}
.sc-progress-bar i{display:block;height:100%;width:0;background:linear-gradient(90deg,#1659ad,#3b82f6);transition:width .2s}
.sc-progress-meta{display:flex;justify-content:space-between;margin-top:8px;font-size:12px;color:#64748b}
.sc-progress-error{margin:12px 0 0;color:#b91c1c;font-size:13px;font-weight:600}
.sc-progress-actions{margin-top:14px;display:flex;gap:8px;justify-content:flex-end}
</style>
<div class="sc-progress" data-progress hidden role="dialog" aria-modal="true" aria-labelledby="sc-progress-title">
    <div class="sc-progress-box">
        <h3 id="sc-progress-title">Uploading files…</h3>
        <p class="sc-progress-file" data-p-file></p>
        <div class="sc-progress-bar"><i data-p-bar></i></div>
        <div class="sc-progress-meta"><span data-p-pct>0%</span><span data-p-size></span></div>
        <p class="sc-progress-error" data-p-error hidden></p>
        <div class="sc-progress-actions" data-p-actions hidden><button type="button" class="button secondary" data-p-close>Close</button><button type="button" class="ot-gold" data-p-retry>Try again</button></div>
    </div>
</div>
<script>
// Files are sent in small parts (<?= (int) (schedule_chunk_bytes() / 1048576 * 10) / 10 ?> MB each) before the form is saved, so big videos
// (1 GB+) never hit the server's upload limit; a lost part is retried and the upload carries on.
(() => {
    const form = document.querySelector('[data-schedule-form]'); if (!form || !window.fetch || !window.FormData) return;
    const CHUNK = <?= schedule_chunk_bytes() ?>;
    const box = document.querySelector('[data-progress]'), $ = s => box.querySelector(s);
    const csrf = form.querySelector('input[name=csrf]').value;
    const mb = b => b >= 1073741824 ? (b / 1073741824).toFixed(2) + ' GB' : (b / 1048576).toFixed(1) + ' MB';
    let busy = false;
    const doneKeys = new Set(); // files already on the server (not sent again on "Try again")
    const keyOf = (input, f) => input.name + "|" + f.name + "|" + f.size + "|" + f.lastModified;
    const rand = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');
    const sendPart = async (fd) => {
        for (let attempt = 1; ; attempt++) {
            try {
                const res = await fetch(location.pathname + location.search, { method: 'POST', body: fd, credentials: 'same-origin' });
                const data = await res.json().catch(() => ({ error: res.status === 419 ? 'Your session expired. Refresh the page and try again.' : 'Server error (' + res.status + ').' }));
                if (!res.ok || data.error) { const err = new Error(data.error || 'Upload failed.'); err.final = res.status === 400 || res.status === 419; throw err; }
                return data;
            } catch (e) {
                if (e.final || attempt >= 5) throw e;
                await new Promise(r => setTimeout(r, 1500 * attempt)); // network blip: wait and send the same part again
            }
        }
    };
    const uploadFile = async (file, label, onBytes) => {
        const id = rand();
        let offset = 0, last;
        do {
            const fd = new FormData();
            fd.append('csrf', csrf); fd.append('action', 'upload_chunk'); fd.append('upload_id', id);
            fd.append('offset', offset); fd.append('size', file.size); fd.append('name', file.name);
            fd.append('chunk', file.slice(offset, offset + CHUNK), 'chunk');
            last = await sendPart(fd);
            offset = Math.min(file.size, offset + CHUNK);
            onBytes(offset);
        } while (offset < file.size);
        return last;
    };
    const run = async () => {
        const jobs = [];
        form.querySelectorAll('.sc-row').forEach(row => {
            const input = row.querySelector('input[type=file]');
            if (input && input.files.length) [...input.files].forEach(f => { if (!doneKeys.has(keyOf(input, f))) jobs.push({ row, input, file: f }); });
        });
        if (!jobs.length) { form.submit(); return; }
        const total = jobs.reduce((n, j) => n + j.file.size, 0);
        let doneBytes = 0;
        busy = true; box.hidden = false; $('[data-p-error]').hidden = true; $('[data-p-actions]').hidden = true;
        try {
            for (let i = 0; i < jobs.length; i++) {
                const j = jobs[i];
                $('[data-p-file]').textContent = (jobs.length > 1 ? (i + 1) + ' of ' + jobs.length + ' · ' : '') + j.file.name;
                const r = await uploadFile(j.file, j.file.name, sent => {
                    const now = doneBytes + sent, pct = total ? Math.floor(now / total * 100) : 100;
                    $('[data-p-bar]').style.width = pct + '%'; $('[data-p-pct]').textContent = pct + '%';
                    $('[data-p-size]').textContent = mb(now) + ' / ' + mb(total);
                });
                doneBytes += j.file.size;
                const name = j.input.name.replace(/^item_files\[(\d+)\]\[\]$/, 'items[$1][uploaded][]');
                const chip = document.createElement('span'); chip.className = 'sc-up-chip'; chip.textContent = '✓ ' + j.file.name + ' ';
                const hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = name; hidden.value = r.token;
                chip.appendChild(hidden); j.row.querySelector('[data-uploaded]').appendChild(chip);
                j.done = true; doneKeys.add(keyOf(j.input, j.file));
                if (jobs.filter(x => x.input === j.input).every(x => x.done)) j.input.value = ''; // all its files are on the server now
            }
            $('[data-p-file]').textContent = 'Saving schedule…';
            busy = false;
            form.submit();
        } catch (e) {
            busy = false;
            // Files finished so far keep their ✓ chip; only the rest is sent again on "Try again".
            jobs.filter(j => j.done).forEach(j => { if (jobs.filter(x => x.input === j.input).every(x => x.done)) j.input.value = ''; });
            $('[data-p-error]').textContent = e.message || 'Upload failed. Check your internet and try again.';
            $('[data-p-error]').hidden = false; $('[data-p-actions]').hidden = false;
        }
    };
    form.addEventListener('submit', e => {
        if (!form.reportValidity()) return;
        e.preventDefault();
        if (!busy) run();
    });
    $('[data-p-close]').addEventListener('click', () => { box.hidden = true; });
    $('[data-p-retry]').addEventListener('click', () => { if (!busy) run(); });
    window.addEventListener('beforeunload', e => { if (busy) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
<?php if (!$record): ?>
<script>
(() => {
    const form = document.querySelector('[data-schedule-form]'), list = form.querySelector('[data-rows]');
    const q = s => form.querySelector(s);
    const blank = () => { const r = list.firstElementChild.cloneNode(true); r.querySelectorAll('[data-uploaded]').forEach(u => u.innerHTML = ''); r.querySelectorAll('input,textarea').forEach(i => i.value = ''); return r; };

    const renumber = () => list.querySelectorAll('.sc-row').forEach((row, i) => row.querySelectorAll('input,textarea').forEach(inp => inp.name = inp.name.replace(/items\[\d+\]/, 'items[' + i + ']').replace(/item_files\[\d+\]/, 'item_files[' + i + ']')));
    const pad = n => String(n).padStart(2, '0');
    q('[data-q-gap]').addEventListener('change', e => { q('[data-q-hours-wrap]').hidden = e.target.value !== '0'; });
    q('[data-q-fill]').addEventListener('click', () => {
        const count = Math.min(100, Math.max(1, parseInt(q('[data-q-count]').value, 10) || 1));
        const name = q('[data-q-name]').value.trim() || 'Reel', date = q('[data-q-date]').value, time = q('[data-q-time]').value || '18:00';
        if (!date) { q('[data-q-date]').focus(); return; }
        const gap = parseInt(q('[data-q-gap]').value, 10), hours = Math.max(1, parseInt(q('[data-q-hours]').value, 10) || 1);
        const [y, m, d] = date.split('-').map(Number), [hh, mm] = time.split(':').map(Number);
        const links = [...list.querySelectorAll('[name$="[links]"]')].map(i => i.value);
        const fileInputs = [...list.querySelectorAll('input[type=file]')]; // chosen files cannot be copied, so the inputs are moved
        const template = blank(); list.innerHTML = '';
        for (let i = 0; i < count; i++) {
            const t = gap ? new Date(y, m - 1, d + i * gap, hh, mm) : new Date(y, m - 1, d, hh + i * hours, mm);
            const row = template.cloneNode(true);
            row.querySelector('[name$="[title]"]').value = name + ' ' + (i + 1);
            row.querySelector('[name$="[date]"]').value = t.getFullYear() + '-' + pad(t.getMonth() + 1) + '-' + pad(t.getDate());
            row.querySelector('[name$="[time]"]').value = pad(t.getHours()) + ':' + pad(t.getMinutes());
            row.querySelector('[name$="[links]"]').value = links[i] || '';
            if (fileInputs[i] && fileInputs[i].files.length) row.querySelector('input[type=file]').replaceWith(fileInputs[i]);
            list.appendChild(row);
        }
        renumber();
    });
    form.querySelector('[data-add]').addEventListener('click', () => { list.appendChild(blank()); renumber(); list.lastElementChild.querySelector('input').focus(); });
    list.addEventListener('click', e => {
        const b = e.target.closest('[data-remove]'); if (!b) return;
        if (list.children.length === 1) list.firstElementChild.querySelectorAll('input,textarea').forEach(i => i.value = '');
        else b.closest('.sc-row').remove();
        renumber();
    });
    // Name follows the content type (Reel / Poster / ...) until changed by hand.
    const nameInput = q('[data-q-name]'); let nameTouched = false;
    nameInput.addEventListener('input', () => { nameTouched = true; });
    q('[data-type]').addEventListener('change', e => { if (!nameTouched) nameInput.value = e.target.selectedOptions[0].textContent; });
})();
</script>
<?php endif; ?>
    <?php
    page_end();
    exit;
}

// ---- Client: everything sent to them, grouped by the day it was sent ----
if ($isClient) {
    $sent = rows("SELECT s.id,s.title,s.content_type,s.platforms,s.media_link,s.caption,s.scheduled_at,s.done_at,
        posted.status AS posting_status,posted.scheduled_at AS posting_time
        FROM content_schedule s LEFT JOIN content_schedule posted ON posted.source_schedule_id=s.id AND posted.deleted_at IS NULL
        WHERE s.client_id=? AND s.status='done' AND s.purpose='send' AND s.deleted_at IS NULL ORDER BY s.done_at DESC,s.id DESC LIMIT 500", [$myClient['id']]);
    $filesBy = schedule_files_for(array_column($sent, 'id'));
    $byDay = [];
    foreach ($sent as $s) $byDay[substr((string) ($s['done_at'] ?: $s['scheduled_at']), 0, 10)][] = $s;
    page_start('Content schedule', 'content-schedule.php');
    ?>
<div class="ot-page">
    <header class="ot-head"><p class="ot-crumb">Dashboard / Content</p><h1 class="ot-title">Content sent to you</h1><p class="ot-sub">Reels, posters and posts our team has sent, by the day they were sent. Tap an image or video to view it here, or download it.</p></header>
    <?php if (!$sent): ?><section class="ot-card"><p class="muted">Nothing has been sent yet. Content shows here as soon as our team sends it.</p></section><?php endif; ?>
    <?php foreach ($byDay as $day => $list): $dts = strtotime($day); ?>
        <section class="ot-card scp-day">
            <h2><?= h($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l', $dts))) ?> · <?= h(date('d M Y', $dts)) ?> <em><?= count($list) ?> item<?= count($list) === 1 ? '' : 's' ?></em></h2>
            <div class="scp-cards">
                <?php foreach ($list as $s): ?>
                    <article class="scp-card">
                        <h3><span class="sc-type"><?= h(SCHEDULE_TYPES[$s['content_type']] ?? 'Post') ?></span> <?= h($s['title']) ?></h3>
                        <div class="scp-meta">Sent <?= h(date('d M Y, h:i A', strtotime($s['done_at'] ?: $s['scheduled_at']))) ?><?= $s['platforms'] !== '' ? ' · For '.h($s['platforms']) : '' ?></div>
                        <?php schedule_media_preview($filesBy[(int) $s['id']] ?? [], schedule_links($s['media_link']), true); ?>
                        <?php if (trim((string) $s['caption']) !== ''): ?><p class="scp-caption"><?= h((string) $s['caption']) ?></p><?php endif; ?>
                        <?php if ($s['posting_status'] === 'done'): ?>
                            <p class="scp-meta">Posted</p>
                        <?php else: ?>
                            <?php if ($s['posting_status'] === 'scheduled'): ?><p class="scp-meta">Posting scheduled for <?= h(date('d M Y, h:i A', strtotime($s['posting_time']))) ?></p><?php endif; ?>
                            <a class="button secondary" href="content-schedule.php?publish=<?= (int) $s['id'] ?>"><?= $s['posting_status'] === 'scheduled' ? 'Change posting date' : 'Approve &amp; schedule posting' ?></a>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<?php
    schedule_preview_assets();
    page_end();
    exit;
}

// ---- List ----
$tab = (string) ($_GET['tab'] ?? 'upcoming');
$tabs = ['due' => 'Due now', 'upcoming' => 'Upcoming', 'done' => 'Completed', 'cancelled' => 'Cancelled', 'all' => 'All'];
if (!isset($tabs[$tab])) $tab = 'upcoming';
$filterClient = (int) ($_GET['client'] ?? 0);
$filterEmployee = $isAdmin ? (int) ($_GET['employee'] ?? 0) : (int) $user['id'];
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$purposeFilter = $_GET['purpose'] ?? '';
if (!is_string($purposeFilter) || !isset(SCHEDULE_PURPOSES[$purposeFilter])) $purposeFilter = '';
$where = ['s.deleted_at IS NULL','c.deleted_at IS NULL']; $params = [];
if ($purposeFilter !== '') { $where[] = 's.purpose=?'; $params[] = $purposeFilter; }
if ($filterClient) { $where[] = 's.client_id=?'; $params[] = $filterClient; }
if ($filterEmployee) { $where[] = 's.employee_id=?'; $params[] = $filterEmployee; }
if ($search !== '') {
    $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $search).'%';
    $where[] = '(s.title LIKE ? OR c.client_name LIKE ? OR s.platforms LIKE ? OR s.caption LIKE ? OR u.full_name LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
}
$all = rows('SELECT s.*,c.client_name,u.full_name AS employee_name,db.full_name AS done_by_name,posted.status AS posting_status,posted.scheduled_at AS posting_time
    FROM content_schedule s JOIN clients c ON c.id=s.client_id LEFT JOIN users u ON u.id=s.employee_id LEFT JOIN users db ON db.id=s.done_by
    LEFT JOIN content_schedule posted ON posted.source_schedule_id=s.id AND posted.deleted_at IS NULL
    WHERE '.implode(' AND ', $where).' ORDER BY s.scheduled_at,s.id', $params);
$dueLimit = date('Y-m-d H:i:s', time() + SCHEDULE_REMIND_BEFORE_MIN * 60);
$inTab = static fn(array $s, string $t): bool => match ($t) {
    'due' => $s['status'] === 'scheduled' && $s['scheduled_at'] <= $dueLimit,
    'upcoming' => $s['status'] === 'scheduled' && $s['scheduled_at'] > $dueLimit,
    'done' => $s['status'] === 'done',
    'cancelled' => $s['status'] === 'cancelled',
    default => true,
};
$counts = []; foreach (array_keys($tabs) as $t) $counts[$t] = count(array_filter($all, static fn($s) => $inTab($s, $t)));
$items = array_values(array_filter($all, static fn($s) => $inTab($s, $tab)));
$filesBy = schedule_files_for(array_map(static fn($item) => $item['source_schedule_id'] ?: $item['id'], $items));
if (in_array($tab, ['done', 'all'], true)) $items = array_reverse($items); // newest first
$url = static function (array $change) use ($tab, $filterClient, $filterEmployee, $search, $isAdmin, $purposeFilter): string {
    $q = array_merge(['tab' => $tab, 'purpose' => $purposeFilter, 'client' => $filterClient ?: null, 'employee' => $isAdmin && $filterEmployee ? $filterEmployee : null, 'q' => $search !== '' ? $search : null], $change);
    $q = array_filter($q, static fn($v) => $v !== null && $v !== '');
    return 'content-schedule.php'.($q ? '?'.http_build_query($q) : '');
};
page_start('Content schedule', 'content-schedule.php');
error_message($error);
?>
<div class="ot-page">
    <header class="ot-head vd-head">
        <div><p class="ot-crumb">Dashboard / Content schedule</p><h1 class="ot-title">Content schedule</h1><p class="ot-sub">Schedule when to send finished reels to the client. After approval, choose when to post them. In-app reminders appear <?= SCHEDULE_REMIND_BEFORE_MIN ?> minutes before each scheduled time.</p></div>
        <?php if ($isAdmin): ?><a class="ot-gold vd-new" href="content-schedule.php?add=1">+ Schedule content</a><?php endif; ?>
    </header>
    <section class="ot-card">
        <div class="inv-filters">
            <nav class="inv-tabs" aria-label="Filter schedules">
                <?php foreach ($tabs as $k => $l): ?><a href="<?= h($url(['tab' => $k])) ?>" class="inv-tab sc-tab-<?= $k ?><?= $tab === $k ? ' is-on' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= h($l) ?> <em><?= $counts[$k] ?></em></a><?php endforeach; ?>
            </nav>
            <form method="get" class="inv-client-filter">
                <input type="hidden" name="tab" value="<?= h($tab) ?>">
                <select name="purpose" aria-label="Filter by schedule type" onchange="this.form.submit()"><option value="">All schedule types</option><?php foreach (SCHEDULE_PURPOSES as $key=>$label): ?><option value="<?= h($key) ?>" <?= $purposeFilter === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select>
                <select name="client" aria-label="Filter by client" onchange="this.form.submit()"><option value="">All clients</option><?php foreach ($clientList as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $filterClient === (int) $c['id'] ? 'selected' : '' ?>><?= h($c['client_name']) ?></option><?php endforeach; ?></select>
                <?php if ($isAdmin): ?><select name="employee" aria-label="Filter by employee" onchange="this.form.submit()"><option value="">All employees</option><?php foreach ($employeeList as $e): ?><option value="<?= (int) $e['id'] ?>" <?= $filterEmployee === (int) $e['id'] ? 'selected' : '' ?>><?= h($e['full_name']) ?></option><?php endforeach; ?></select><?php endif; ?>
                <span class="inv-search"><input type="search" name="q" value="<?= h($search) ?>" maxlength="100" placeholder="Search name, client, platform…" aria-label="Search schedules"><button type="submit" class="button secondary">Search</button></span>
                <?php if ($purposeFilter || $filterClient || ($isAdmin && $filterEmployee) || $search !== ''): ?><a href="<?= h('content-schedule.php?tab='.$tab) ?>">Clear</a><?php endif; ?>
            </form>
        </div>
        <div class="table-scroll"><table><thead><tr><th>When</th><th>Client</th><th>Content</th><th>Post on</th><?php if ($isAdmin): ?><th>Employee</th><?php endif; ?><th>Status</th><th>Actions</th></tr></thead><tbody>
            <?php if (!$items) empty_row($isAdmin ? 7 : 6, $search !== '' ? 'Nothing matches “'.$search.'”.' : ['due' => 'Nothing due right now.', 'upcoming' => 'Nothing scheduled yet.', 'done' => 'Nothing completed yet.', 'cancelled' => 'Nothing cancelled.', 'all' => 'Nothing scheduled yet.'][$tab]);
            foreach ($items as $s):
                $ts = strtotime($s['scheduled_at']);
                $late = $s['status'] === 'scheduled' && $s['scheduled_at'] < $now;
                $soon = $s['status'] === 'scheduled' && !$late && $s['scheduled_at'] <= $dueLimit;
                $publishing = $s['purpose'] === 'publish';
                $mediaId = (int) ($s['source_schedule_id'] ?: $s['id']);
                $publishFrom = $s['source_schedule_id'] ?: ($s['status'] === 'done' && !$publishing ? $s['id'] : null);
                $canSchedule = $publishFrom && ($publishing ? $s['status'] !== 'done' : $s['posting_status'] !== 'done');
                ?>
                <tr class="<?= $late ? 'sc-late' : ($soon ? 'sc-soon' : '') ?>">
                    <td><strong><?= h(date('d M Y', $ts)) ?></strong><br><span class="sc-time"><?= h(date('h:i A', $ts)) ?></span><?php if ($late): ?> <small class="inv-overdue">Overdue</small><?php elseif ($soon): ?> <small class="sc-now">Now</small><?php endif; ?></td>
                    <td><?= h($s['client_name']) ?></td>
                    <td><span class="sc-type"><?= h(SCHEDULE_TYPES[$s['content_type']] ?? 'Post') ?></span> <?= h($s['title']) ?><br><small><?= h(SCHEDULE_PURPOSES[$s['purpose']]) ?></small><?php schedule_media_preview($filesBy[$mediaId] ?? [], schedule_links($s['media_link'])); ?></td>
                    <td><?= h($s['platforms'] ?: '—') ?></td>
                    <?php if ($isAdmin): ?><td><?= h($s['employee_name'] ?? 'Me') ?></td><?php endif; ?>
                    <td><?php if ($s['status'] === 'done'): ?><span class="badge client-status is-active"><?= $publishing ? 'Posted' : 'Sent to client' ?></span><?php if ($s['done_at']): ?><span class="scp-sent">on <?= h(date('d M Y, h:i A', strtotime($s['done_at']))) ?></span><?php endif; ?><?php if ($s['done_by_name']): ?><small class="muted">by <?= h($s['done_by_name']) ?></small><?php endif; ?>
                        <?php if ($s['posting_status'] === 'scheduled'): ?><small class="scp-sent">Posting <?= h(date('d M Y, h:i A', strtotime($s['posting_time']))) ?></small><?php elseif ($s['posting_status'] === 'done'): ?><small class="scp-sent">Posted</small><?php endif; ?>
                        <?php elseif ($s['status'] === 'cancelled'): ?><span class="badge client-status is-inactive">Cancelled</span><?php else: ?><span class="badge client-status is-<?= $late ? 'on_hold' : 'lead' ?>">Scheduled</span><?php endif; ?></td>
                    <td><div class="actions">
                        <?php if ($s['status'] === 'scheduled'): ?><form method="post" action="<?= h($url([])) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="mark_done"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button type="submit" class="button secondary"><?= $publishing ? '✓ Posted' : '✓ Sent' ?></button></form>
                        <?php elseif ($s['status'] === 'done' && !$s['posting_status']): ?><form method="post" action="<?= h($url([])) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="mark_scheduled"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button type="submit" class="icon-button" title="Undo completion" aria-label="Undo completion">↺</button></form><?php endif; ?>
                        <?php if ($canSchedule): ?><a class="button secondary" href="content-schedule.php?publish=<?= (int) $publishFrom ?>"><?= $publishing || $s['posting_status'] ? 'Change posting date' : 'Schedule posting' ?></a><?php endif; ?>
                        <?php detail_button('sched-'.$s['id']); ?>
                        <?php if ($isAdmin && !$s['source_schedule_id'] && !$s['posting_status']): ?><a class="icon-button" href="content-schedule.php?id=<?= (int) $s['id'] ?>" title="Edit" aria-label="Edit"><?= icon('edit') ?></a><?php endif; ?>
                        <?php if ($isAdmin && !$s['posting_status']) delete_button((int) $s['id'], 'delete_schedule', 'Delete '.$s['title'].'?'); ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table></div>
    </section>
</div>
<?php schedule_preview_assets();
foreach ($items as $s) {
    detail_dialog('sched-'.$s['id'], $s['title'].' · '.$s['client_name'], [
        'When' => date('d M Y, h:i A', strtotime($s['scheduled_at'])), 'Schedule type' => SCHEDULE_PURPOSES[$s['purpose']], 'Content type' => SCHEDULE_TYPES[$s['content_type']] ?? 'Post', 'Post on' => $s['platforms'],
        'Employee' => $s['employee_name'] ?? 'Managing Director', 'Links' => implode(' , ', schedule_links($s['media_link'])), 'Files' => implode(', ', array_column($filesBy[(int) ($s['source_schedule_id'] ?: $s['id'])] ?? [], 'original_name')), 'Caption / instructions' => (string) $s['caption'],
        'Reminder sent' => $s['reminded_at'] ? date('d M Y, h:i A', strtotime($s['reminded_at'])) : 'Not yet',
        'Status' => $s['status'] === 'done' && $s['purpose'] === 'publish' ? 'Posted' : (SCHEDULE_STATUSES[$s['status']] ?? 'Scheduled'), 'Done at' => $s['done_at'] ? date('d M Y, h:i A', strtotime($s['done_at'])).($s['done_by_name'] ? ' by '.$s['done_by_name'] : '') : '',
    ]);
}
page_end(); ?>
