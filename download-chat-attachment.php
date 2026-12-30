<?php
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/chat-messages.php';
require_once __DIR__.'/includes/file-stream.php';

$user = require_roles(['admin','manager','employee','client']);
$attachmentId = positive_id($_GET['id'] ?? null);
$attachment = one('SELECT a.*,m.conversation_id,m.sender_id FROM chat_attachments a JOIN chat_messages m ON m.id=a.message_id
    JOIN chat_participants p ON p.conversation_id=m.conversation_id AND p.user_id=?
    LEFT JOIN chat_history_clears h ON h.conversation_id=p.conversation_id AND h.user_id=p.user_id
    WHERE a.id=? AND m.deleted_at IS NULL AND m.id>COALESCE(h.through_message_id,0)', [$user['id'], $attachmentId]);
if (!$attachment) fail(404, 'Chat attachment not found.');

$restore = $_SERVER['REQUEST_METHOD'] === 'POST';
$canRestore = (int)$user['id'] === (int)$attachment['uploaded_by'] && (int)$user['id'] === (int)$attachment['sender_id'];
if ($restore) {
    check_csrf();
    if (!$canRestore) fail(403, 'Only the sender can restore this file.');
} else {
    if ($canRestore) csrf_token();
    session_write_close();
}

$path = chat_attachment_path($attachment);
$handle = $path ? @fopen($path, 'rb') : false;
if (!$handle) $handle = chat_backup_handle($attachment);
if ($handle) {
    if ($restore) fail(409, 'This attachment is already available.');
    if ($path) chat_keep_backup($attachment, $path);
    $inline = ($_GET['play'] ?? '') === '1' && (int)$attachment['is_voice'] === 1
        && in_array($attachment['mime_type'], ['audio/webm', 'audio/ogg', 'audio/mp4'], true);
    $mime = $inline ? $attachment['mime_type'] : match ($attachment['mime_type']) {
        'application/pdf' => 'application/pdf',
        'application/zip', 'application/x-zip-compressed' => 'application/zip',
        default => 'application/octet-stream',
    };
    stream_stored_handle($handle, $mime, $attachment['original_file_name'], !$inline, 'private, no-store', (int)$attachment['file_size_bytes']);
}

if (isset($_GET['play']) || $_SERVER['REQUEST_METHOD'] === 'HEAD') fail(404, 'Chat attachment missing.');
require_once __DIR__.'/includes/layout.php';
$conversationId = (int)$attachment['conversation_id'];
$messageId = (int)$attachment['message_id'];
$chatLink = 'chat.php?id='.$conversationId.'&focus='.$messageId.'#chat-message-'.$messageId;
$error = null;
if ($restore) {
    try {
        chat_restore_attachment($attachment, $_FILES['original'] ?? [], (int)$user['id']);
        flash('File restored. Everyone who can see the message can download it again.');
        redirect($chatLink);
    } catch (Throwable $e) {
        $error = mutation_error($e);
    }
}

http_response_code($error ? 400 : 404);
page_start('Missing chat file', 'chat.php');
?>
<section class="panel">
    <h2><?= h($attachment['original_file_name']) ?></h2>
    <p>The message is here, but the file is missing from storage and backups.</p>
    <?php if ($canRestore): ?>
        <?php error_message($error); ?>
        <form method="post" enctype="multipart/form-data" data-upload-progress="chat-restore">
            <?= csrf_field() ?>
            <p>Choose the original file (<?= number_format((int)$attachment['file_size_bytes']) ?> bytes) to restore it for this chat.</p>
            <input type="file" name="original" aria-label="Original file" required>
            <button class="primary" type="submit">Restore file</button>
        </form>
    <?php else: ?>
        <p>Ask the sender to open this file in Chat and choose <strong>Restore file</strong>.</p>
    <?php endif; ?>
    <p><a href="<?= h($chatLink) ?>">Back to chat</a></p>
</section>
<?php page_end();
