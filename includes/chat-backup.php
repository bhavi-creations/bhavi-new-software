<?php
// Like client requests, keep small files with the database when the application folders are replaced.
const CHAT_DB_BACKUP_LIMIT = 30 * 1024 * 1024;
const CHAT_DB_CHUNK_BYTES = 512 * 1024;

/** Called inside the transaction creating or restoring the attachment. */
function chat_save_backup(int $id, string $path, int $size): void
{
    if ($size > CHAT_DB_BACKUP_LIMIT) return;
    $file = @fopen($path, 'rb');
    if (!$file) throw new InvalidArgumentException('Cannot read the uploaded attachment. Try again.');
    try {
        $digest = hash_init('sha256');
        $insert = db()->prepare('INSERT INTO chat_attachment_chunks (attachment_id,seq,data) VALUES (?,?,?)');
        for ($seq = 0, $remaining = $size; $remaining > 0; $seq++) {
            $bytes = min($remaining, CHAT_DB_CHUNK_BYTES);
            $chunk = fread($file, $bytes);
            if ($chunk === false || strlen($chunk) !== $bytes) throw new InvalidArgumentException('Incomplete upload. Send the file again.');
            hash_update($digest, $chunk);
            $insert->bindValue(1, $id, PDO::PARAM_INT);
            $insert->bindValue(2, $seq, PDO::PARAM_INT);
            $insert->bindValue(3, $chunk, PDO::PARAM_LOB);
            $insert->execute();
            $remaining -= $bytes;
        }
        query('UPDATE chat_attachments SET content_sha256=? WHERE id=?', [hash_final($digest), $id]);
    } finally {
        fclose($file);
    }
}

/** Old files gain protection on the first successful download. Never interrupt it if a backup fails. */
function chat_keep_backup(array $attachment, string $path): void
{
    $size = (int)$attachment['file_size_bytes'];
    chat_backup_file($path, $size); // any size, outside the project folder
    if ($size > CHAT_DB_BACKUP_LIMIT || !empty($attachment['content_sha256'])) return;
    $id = (int)$attachment['id'];
    try {
        db()->beginTransaction();
        $row = one('SELECT storage_path,content_sha256 FROM chat_attachments WHERE id=? FOR UPDATE', [$id]);
        if ($row && $row['storage_path'] === $attachment['storage_path'] && !$row['content_sha256']) {
            chat_save_backup($id, $path, $size);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        error_log('Could not back up chat attachment #'.$id.': '.$e->getMessage());
    }
}

/** Verify every part before sending headers. php://temp also works when uploads/ is read-only. */
function chat_backup_handle(array $attachment)
{
    $size = (int)$attachment['file_size_bytes'];
    if (empty($attachment['content_sha256']) || $size > CHAT_DB_BACKUP_LIMIT) return false;
    $stream = @fopen('php://temp/maxmemory:1048576', 'w+b');
    if (!$stream) return false;
    $digest = hash_init('sha256');
    $read = db()->prepare('SELECT data FROM chat_attachment_chunks WHERE attachment_id=? AND seq=?');
    for ($seq = 0, $remaining = $size; $remaining > 0; $seq++) {
        $read->execute([$attachment['id'], $seq]);
        $chunk = $read->fetchColumn();
        $bytes = min($remaining, CHAT_DB_CHUNK_BYTES);
        if (!is_string($chunk) || strlen($chunk) !== $bytes || fwrite($stream, $chunk) !== $bytes) {
            fclose($stream);
            return false;
        }
        hash_update($digest, $chunk);
        $remaining -= $bytes;
    }
    if (!hash_equals($attachment['content_sha256'], hash_final($digest)) || !rewind($stream)) {
        fclose($stream);
        return false;
    }
    return $stream;
}

/** Only the original sender can repair a missing file. Keep its old link and mark the message. */
function chat_restore_attachment(array $attachment, array $upload, int $userId): void
{
    $tmp = $upload['tmp_name'] ?? '';
    if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !upload_is_valid($tmp)) {
        throw new InvalidArgumentException('Choose the original file and try again.');
    }
    $size = (int)$attachment['file_size_bytes'];
    $name = basename(str_replace('\\', '/', (string)$upload['name']));
    if (filesize($tmp) !== $size || $size > CHUNK_UPLOAD_MAX_FILE || (!$attachment['is_voice'] && $name !== $attachment['original_file_name'])) {
        throw new InvalidArgumentException('The name or size differs from the original file.');
    }
    $file = $attachment['is_voice'] ? chat_voice_upload($upload) : ['tmp'=>$tmp, 'size'=>$size, 'mime'=>upload_detected_mime($tmp)];
    if ($file['mime'] !== $attachment['mime_type'] && !in_array('application/octet-stream', [$file['mime'], $attachment['mime_type']], true)) {
        throw new InvalidArgumentException('Choose a file of the original type.');
    }
    $digest = hash_file('sha256', $tmp);
    if (!$digest || ($attachment['content_sha256'] && !hash_equals($attachment['content_sha256'], $digest))) {
        throw new InvalidArgumentException('The file contents differ from the original upload.');
    }

    $id = (int)$attachment['id'];
    $roomId = (int)$attachment['conversation_id'];
    $relative = null;
    db()->beginTransaction();
    try {
        $room = chat_lock_conversation($roomId, $userId);
        $current = one('SELECT a.* FROM chat_attachments a JOIN chat_messages m ON m.id=a.message_id
            WHERE a.id=? AND a.uploaded_by=? AND m.sender_id=? AND m.conversation_id=? AND m.deleted_at IS NULL AND m.id>? FOR UPDATE',
            [$id, $userId, $userId, $roomId, $room['through_message_id']]);
        if (!$current || $current['storage_path'] !== $attachment['storage_path'] || $current['content_sha256'] !== $attachment['content_sha256']
            || chat_attachment_path($current) || chat_backup_handle($current)) {
            throw new InvalidArgumentException('This message changed. Open the chat and try again.');
        }
        $relative = chat_store_attachment($file);
        query('DELETE FROM chat_attachment_chunks WHERE attachment_id=?', [$id]);
        query('UPDATE chat_attachments SET storage_path=?,content_sha256=?,restored_at=NOW() WHERE id=?', [$relative, $digest, $id]);
        chat_save_backup($id, dirname(__DIR__).'/'.$relative, $size);
        $revision = (int)$room['message_revision'] + 1;
        query('UPDATE chat_messages SET change_revision=? WHERE id=?', [$revision, $current['message_id']]);
        query('UPDATE chat_conversations SET message_revision=? WHERE id=?', [$revision, $roomId]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        if ($relative) chat_remove_attachment(['storage_path'=>$relative, 'is_voice'=>$attachment['is_voice']]);
        throw $e;
    }
}
