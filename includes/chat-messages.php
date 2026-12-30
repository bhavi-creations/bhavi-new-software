<?php
require_once __DIR__.'/chat-backup.php';

const CHAT_VOICE_MAX_BYTES = 10 * 1024 * 1024;
const CHAT_VOICE_DIR = 'uploads/voice';
const CHAT_FILE_DIR = 'storage/chat';
const CHAT_BACKUP_DIR = 'uploads/chat';
const CHAT_SAFE_DIR = 'bhavi-chat-files';
const CHAT_REACTIONS = ['👍'=>'Thumbs up','❤️'=>'Heart','😂'=>'Laugh','😮'=>'Surprised','🙏'=>'Thanks','🎉'=>'Celebrate','✅'=>'Done'];

function chat_reactions_from_rows(array $messages, int $userId): array
{
    if (!$messages) return [];
    $ids=array_column($messages, 'id');
    $placeholders=implode(',', array_fill(0, count($ids), '?'));
    $byMessage=[];
    foreach (rows("SELECT message_id,emoji,COUNT(*) AS total,MAX(user_id=?) AS mine FROM chat_message_reactions
        WHERE message_id IN ($placeholders) GROUP BY message_id,emoji ORDER BY emoji", [$userId, ...$ids]) as $reaction) {
        $byMessage[(int)$reaction['message_id']][]=$reaction;
    }
    return $byMessage;
}

function chat_voice_format(string $path): array
{
    $detected = upload_detected_mime($path);
    $format = match ($detected) {
        'audio/webm', 'video/webm' => ['audio/webm', 'webm'],
        'audio/ogg', 'application/ogg' => ['audio/ogg', 'ogg'],
        'audio/mp4', 'audio/x-m4a', 'video/mp4' => ['audio/mp4', 'm4a'],
        default => null,
    };
    if ($format) return $format;

    // Older MIME databases may report browser recordings as Matroska or generic binary.
    // Check the container bytes, never the submitted filename or Content-Type.
    $header = file_get_contents($path, false, null, 0, 4096);
    if ($header !== false) {
        if (str_starts_with($header, "\x1a\x45\xdf\xa3") && str_contains(substr($header, 0, 128), "\x42\x82\x84webm")
            && (str_contains($header, 'A_OPUS') || str_contains($header, 'A_VORBIS'))) return ['audio/webm', 'webm'];
        if (str_starts_with($header, "OggS\x00") && (str_contains($header, 'OpusHead') || str_contains($header, "\x01vorbis"))) return ['audio/ogg', 'ogg'];
        if (substr($header, 4, 4) === 'ftyp' && preg_match('/^(?:M4A |isom|iso[2-9]|mp4[12]|dash|cmfa)$/D', substr($header, 8, 4))) return ['audio/mp4', 'm4a'];
    }
    throw new InvalidArgumentException('Unsupported voice recording. Choose a WebM, M4A or Ogg audio file.');
}

function chat_voice_upload(array $upload): array
{
    $path = $upload['tmp_name'] ?? '';
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('The recording exceeds the server upload limit. Refresh the chat and try a shorter recording.');
    }
    if ($error === UPLOAD_ERR_NO_TMP_DIR || $error === UPLOAD_ERR_CANT_WRITE) {
        throw new InvalidArgumentException('The server cannot save temporary uploads. Check the hosting upload directory and disk space.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_string($path) || !upload_is_valid($path)) {
        throw new InvalidArgumentException('The voice note could not be uploaded. Try a shorter recording.');
    }
    $size = filesize($path);
    if (!$size || $size > CHAT_VOICE_MAX_BYTES) {
        throw new InvalidArgumentException('Voice notes must contain audio and be 10 MB or smaller.');
    }
    [$mime, $ext] = chat_voice_format($path);
    return ['tmp' => $path, 'size' => $size, 'name' => 'Voice note.'.$ext, 'mime' => $mime, 'is_voice' => 1, 'extension' => $ext];
}

/** Deployments may replace the whole project folder, so the main copy of every chat file lives beside it. */
function chat_backup_directory(): string
{
    $directory = getenv('BHAVI_CHAT_BACKUP_DIR');
    return $directory ? rtrim($directory, '/\\') : dirname(__DIR__, 2).'/'.CHAT_SAFE_DIR;
}

function chat_prepare_directory(string $directory): bool
{
    // Hosts may block folders outside the project (open_basedir); treat that as unavailable.
    if (!@is_dir($directory) && !@mkdir($directory, 0700, true) && !@is_dir($directory)) return false;
    if (!@is_writable($directory)) return false;
    $deny = $directory.'/.htaccess';
    return is_file($deny) || @file_put_contents($deny, "Require all denied\n") !== false;
}

/** Immutable uploads can survive removal of the main file without using twice the disk space. */
function chat_backup_file(string $path, int $size): bool
{
    // Fall back to uploads/ when the host does not allow a folder outside the project.
    return chat_backup_file_to(chat_backup_directory(), $path, $size)
        || chat_backup_file_to(dirname(__DIR__).'/'.CHAT_BACKUP_DIR, $path, $size);
}

function chat_backup_file_to(string $directory, string $path, int $size): bool
{
    $name = basename($path);
    if (!preg_match('/^[a-f0-9]{48}\.bin$/D', $name) || !chat_prepare_directory($directory)) return false;
    $target = $directory.'/'.$name;
    if (is_file($target)) return !is_link($target) && is_readable($target) && filesize($target) === $size;
    if (function_exists('link') && @link($path, $target)) return true;

    // Different filesystems and hosts without hard links need a full copy.
    $temp = $target.'.'.bin2hex(random_bytes(8)).'.part';
    try {
        return @copy($path, $temp) && @filesize($temp) === $size && @rename($temp, $target);
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}

function chat_store_attachment(array $file): string
{
    $voice = !empty($file['is_voice']);
    // Existing installs may only grant PHP write access to the original private chat folder.
    foreach ($voice ? [CHAT_VOICE_DIR, CHAT_FILE_DIR, CHAT_BACKUP_DIR] : [CHAT_FILE_DIR, CHAT_BACKUP_DIR] as $folder) {
        $directory = dirname(__DIR__).'/'.$folder;
        if (!chat_prepare_directory($directory)) continue;
        $relative = $folder.'/'.bin2hex(random_bytes(24)).'.'.($folder === CHAT_VOICE_DIR ? $file['extension'] : 'bin');
        $path = dirname(__DIR__).'/'.$relative;
        if (!@upload_move($file['tmp'], $path)) continue;
        if (!is_readable($path) || @filesize($path) !== $file['size']) {
            @unlink($path);
            throw new InvalidArgumentException('The saved attachment was incomplete. Please send the file again.');
        }
        if (!$voice && !chat_backup_file($path, $file['size'])) {
            error_log('Chat backup could not be saved. Check the chat backup directory permissions and free space.');
        }
        return $relative;
    }
    throw new InvalidArgumentException($voice
        ? 'Cannot store the voice note. Check disk space and PHP write access to uploads/voice or storage/chat.'
        : 'Cannot store the attachment. Check disk space and PHP write access to storage/chat or uploads/chat.');
}

/** Look up the random storage key only, never a user-supplied filename. */
function chat_attachment_paths(array $attachment): Generator
{
    $relative = ltrim(str_replace('\\', '/', (string)($attachment['storage_path'] ?? '')), '/');
    $base = dirname(__DIR__);
    $name = basename($relative);
    $folder = dirname($relative);
    if ($name === '' || $name[0] === '.' || str_contains($name, ':') || str_contains($name, "\0")) return;
    if ($folder === CHAT_FILE_DIR || $folder === CHAT_BACKUP_DIR) {
        $directories = [$base.'/'.$folder];
        // Only generated storage keys may be looked up outside the recorded directory.
        if (preg_match('/^[a-f0-9]{48}\.bin$/D', $name)) {
            $directories[] = $base.'/'.CHAT_FILE_DIR;
            $directories[] = chat_backup_directory();
            $directories[] = $base.'/'.CHAT_BACKUP_DIR;
            // Early chat.php versions wrote to the parent of the project.
            $directories[] = dirname($base).'/'.CHAT_FILE_DIR;
        }
    } elseif (!empty($attachment['is_voice']) && $folder === CHAT_VOICE_DIR) {
        $directories = [$base.'/'.CHAT_VOICE_DIR];
    } else {
        return;
    }
    foreach (array_unique($directories) as $directory) {
        $root = @realpath($directory);
        if (!$root) continue;
        $candidate = $root.DIRECTORY_SEPARATOR.$name;
        $path = @realpath($candidate);
        if ($path && dirname($path) === $root && !is_link($candidate) && is_file($path)) yield $path;
    }
}

function chat_attachment_path(array $attachment): ?string
{
    foreach (chat_attachment_paths($attachment) as $path) {
        if (!is_readable($path)) continue;
        if (isset($attachment['file_size_bytes']) && @filesize($path) !== (int)$attachment['file_size_bytes']) continue;
        if (!empty($attachment['content_sha256']) && (int)$attachment['file_size_bytes'] <= CHAT_DB_BACKUP_LIMIT
            && @hash_file('sha256', $path) !== $attachment['content_sha256']) continue;
        return $path;
    }
    return null;
}

function chat_remove_attachment(array $attachment): void
{
    foreach (chat_attachment_paths($attachment) as $path) @unlink($path);
}

function chat_conversation_for_user(int $conversationId, int $userId): ?array
{
    return one('SELECT c.*,h.through_message_id FROM chat_conversations c
        JOIN chat_participants p ON p.conversation_id=c.id
        LEFT JOIN chat_history_clears h ON h.conversation_id=c.id AND h.user_id=p.user_id
        WHERE c.id=? AND p.user_id=?', [$conversationId, $userId]);
}

function chat_lock_conversation(int $conversationId, int $userId): array
{
    // Lock the room before participant or message writes to serialize changes and revision allocation.
    $room = one('SELECT id,conversation_type,message_revision FROM chat_conversations WHERE id=? FOR UPDATE', [$conversationId]);
    $participant = one('SELECT p.user_id,COALESCE(h.through_message_id,0) AS through_message_id FROM chat_participants p
        LEFT JOIN chat_history_clears h ON h.conversation_id=p.conversation_id AND h.user_id=p.user_id
        WHERE p.conversation_id=? AND p.user_id=? FOR UPDATE', [$conversationId, $userId]);
    if (!$room || !$participant) {
        throw new InvalidArgumentException('You are not a member of this chat.');
    }
    $room['through_message_id'] = (int)$participant['through_message_id'];
    return $room;
}

function chat_mention_members(int $conversationId, int $userId): array
{
    $members = rows("SELECT u.id,u.full_name,u.username FROM chat_participants p JOIN users u ON u.id=p.user_id
        WHERE p.conversation_id=? AND p.user_id<>? AND u.account_status='active' AND u.deleted_at IS NULL ORDER BY u.full_name,u.username", [$conversationId, $userId]);
    foreach ($members as &$member) {
        $username = $member['username'];
        $member['token'] = preg_match('~^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$~D', $username)
            ? '@'.$username : '@['.$username.']';
        unset($member['username']);
    }
    unset($member);
    return $members;
}

function chat_text_matches(string $body): array
{
    $pattern = <<<'REGEX'
~(?<url>https?://[^\s<>"']+)|(?<mention>(?<![\pL\pN_.@-])@(?:\[[A-Za-z0-9._ -]{1,100}\]|[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*))~iu
REGEX;
    preg_match_all($pattern, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
    return $matches;
}

function chat_resolve_mentions(string $body, array $members, array $previous = []): array
{
    $eligible = array_change_key_case(array_column($members, 'id', 'token'));
    $mentions = [];
    foreach (chat_text_matches($body) as $match) {
        if ($match['mention'][0] === null) continue;
        $token = strtolower($match[0][0]);
        $id = $previous[$token] ?? $eligible[$token] ?? null;
        if ($id !== null) $mentions[$token] = (int)$id;
    }
    return $mentions;
}

function chat_linkify(string $body, array $mentions, int $userId): string
{
    $out = '';
    $last = 0;
    foreach (chat_text_matches($body) as $match) {
        [$text, $position] = $match[0];
        if ($match['url'][0] !== null) {
            $text = rtrim($text, '.,!?)');
            $markup = '<a href="'.h($text).'" target="_blank" rel="noopener noreferrer">'.h($text).'</a>';
        } else {
            $mentioned = $mentions[strtolower($text)] ?? null;
            if ($mentioned === null) continue;
            $markup = '<mark class="tc-mention'.((int)$mentioned === $userId ? ' is-self' : '').'">'.h($text).'</mark>';
        }
        $out .= h(substr($body, $last, $position-$last)).$markup;
        $last = $position+strlen($text);
    }
    return $out.h(substr($body, $last));
}

function chat_message_rows(int $conversationId, int $throughId, string $filter = '', array $params = [], string $order = 'm.id DESC'): array
{
    return rows("SELECT m.id,m.conversation_id,m.sender_id,u.full_name AS sender_name,m.body,m.created_at,
        m.deleted_at IS NOT NULL AS is_deleted,m.edited_at,m.change_revision,m.mentions_json,m.reply_to_message_id,
        r.id AS reply_id,r.body AS reply_body,r.deleted_at IS NOT NULL AS reply_deleted,ru.full_name AS reply_sender,
        EXISTS(SELECT 1 FROM chat_attachments a WHERE a.message_id=r.id AND a.is_voice=1) AS reply_voice
        FROM chat_messages m JOIN users u ON u.id=m.sender_id
        LEFT JOIN chat_messages r ON r.id=m.reply_to_message_id AND r.conversation_id=m.conversation_id AND r.id>?
        LEFT JOIN users ru ON ru.id=r.sender_id
        WHERE m.conversation_id=? AND m.id>? $filter ORDER BY $order LIMIT 100", [$throughId, $conversationId, $throughId, ...$params]);
}

function chat_message_excerpt(?string $body, bool $deleted, bool $voice): string
{
    if ($deleted) return 'Message deleted';
    if ($body === null) return 'Message unavailable';
    if ($body !== '') return mb_strimwidth(trim((string)preg_replace('/\s+/u', ' ', $body)), 0, 140, '…');
    return $voice ? 'Voice note' : 'Attachment';
}

function chat_message_html(array $message, array $files, array $reactions, int $userId, bool $group, string $waBase, int $readUpto): string
{
    $id = (int)$message['id'];
    $own = (int)$message['sender_id'] === $userId;
    $deleted = (bool)$message['is_deleted'];
    $voice = in_array(1, array_map('intval', array_column($files, 'is_voice')), true);
    $excerpt = chat_message_excerpt($message['body'], $deleted, $voice);
    $mentions = json_decode($message['mentions_json'] ?? '[]', true) ?: [];
    $waFiles = json_encode(array_map(static fn($f) => ['id' => (int)$f['id'], 'name' => $f['original_file_name'], 'mime' => $f['mime_type']], $files), JSON_UNESCAPED_UNICODE);
    $replyId = (int)$message['reply_id'];
    ob_start();
    ?>
    <article class="tc-msg chat-message<?= $own ? ' own' : '' ?>" id="chat-message-<?= $id ?>" data-message-id="<?= $id ?>" data-revision="<?= (int)$message['change_revision'] ?>" data-sender="<?= h($own ? 'You' : $message['sender_name']) ?>" data-excerpt="<?= h($excerpt) ?>"<?= $deleted ? ' data-deleted="1"' : '' ?>>
        <?php if (!$own): ?><span class="tc-avatar tc-avatar-xs" title="<?= h($message['sender_name']) ?>"><?= h(chat_initials($message['sender_name'])) ?></span><?php endif; ?>
        <div class="tc-msg-body">
            <?php if (!$own && $group): ?><small class="tc-sender"><?= h($message['sender_name']) ?></small><?php endif; ?>
            <?php if ($deleted): ?>
                <p class="tc-bubble tc-deleted">🚫 This message was deleted</p>
            <?php else: ?>
                <?php if ($replyId): ?>
                    <a class="tc-quote" data-tc-quote="<?= $replyId ?>" href="chat.php?id=<?= (int)$message['conversation_id'] ?>&amp;focus=<?= $replyId ?>#chat-message-<?= $replyId ?>">
                        <strong><?= h($message['reply_sender'] ?? '') ?></strong>
                        <span><?= h(chat_message_excerpt($message['reply_body'], (bool)$message['reply_deleted'], (bool)$message['reply_voice'])) ?></span>
                    </a>
                <?php elseif ($message['reply_to_message_id']): ?>
                    <span class="tc-quote">Message unavailable</span>
                <?php endif; ?>
                <?php if ($message['body'] !== ''): ?><p class="tc-bubble"><?= chat_linkify($message['body'], $mentions, $userId) ?></p><?php endif; ?>
                <?php foreach ($files as $file): $fileUrl = 'download-chat-attachment.php?id='.(int)$file['id']; ?>
                    <?php if ((int)$file['is_voice'] === 1): ?>
                        <div class="tc-voice-message" data-tc-attachment="<?= (int)$file['id'] ?>">
                            <span>Voice note</span>
                            <audio controls preload="none" src="<?= h($fileUrl) ?>&amp;play=1" aria-label="Play voice note"></audio>
                            <a href="<?= h($fileUrl) ?>" title="Download voice note" aria-label="Download voice note"><?= icon('download') ?></a>
                        </div>
                    <?php else: ?>
                        <a class="tc-file chat-attachment" data-tc-attachment="<?= (int)$file['id'] ?>" href="<?= h($fileUrl) ?>"><?= icon('download') ?><span><?= h($file['original_file_name']) ?></span><small><?= h(chat_file_size_label((int)$file['file_size_bytes'])) ?></small></a>
                    <?php endif; ?>
                <?php endforeach; ?>
                <div class="tc-reactions" <?= $reactions ? '' : 'hidden' ?>>
                    <?php foreach ($reactions as $reaction): $emoji=$reaction['emoji']; ?>
                        <button type="button" class="tc-reaction" data-tc-reaction="<?= h($emoji) ?>" aria-pressed="<?= $reaction['mine'] ? 'true' : 'false' ?>" aria-label="<?= h((CHAT_REACTIONS[$emoji]??$emoji).', '.$reaction['total'].' reactions') ?>"><?= h($emoji) ?> <span><?= (int)$reaction['total'] ?></span></button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <small class="tc-meta">
                <time datetime="<?= h($message['created_at']) ?>"><?= h(date('g:i A', strtotime($message['created_at']))) ?></time>
                <?php if ($own): $seen = $id <= $readUpto; ?> · <span class="tc-status<?= $seen ? ' is-seen' : '' ?>" data-tc-status><?= $seen ? 'Seen' : 'Sent' ?></span><?php endif; ?>
                <?php if (!$deleted): ?>
                    <?php if (array_filter(array_column($files, 'restored_at'))): ?> · <span class="tc-edited">File restored by sender</span><?php endif; ?>
                    <?php if ($message['edited_at']): ?> · <span class="tc-edited" title="<?= h($message['edited_at']) ?>">Edited</span><?php endif; ?>
                    · <button type="button" class="tc-msg-action" data-tc-reply>Reply</button>
                    · <button type="button" class="tc-msg-action" data-tc-react aria-expanded="false">React</button>
                    <?php if ($own): ?> · <button type="button" class="tc-msg-action" data-tc-edit data-edit-version="<?= hash('sha256',$message['body']) ?>" data-body="<?= h($message['body']) ?>">Edit</button><?php endif; ?>
                    <?php if ($message['body'] !== '' || $files): ?>
                        · <a class="tc-wa" href="<?= h($waBase.'?text='.rawurlencode($message['body'])) ?>" target="bhavi_whatsapp" data-mode="web" data-text="<?= h($message['body']) ?>" data-files="<?= h($waFiles) ?>" title="Open in WhatsApp Web (Chrome)">WhatsApp Web</a><span class="tc-wa-app"> · <a class="tc-wa" href="whatsapp://send" data-mode="app" data-text="<?= h($message['body']) ?>" data-files="<?= h($waFiles) ?>" title="Open in WhatsApp app">App</a></span>
                    <?php endif; ?>
                    <?php if ($own): ?> · <button type="button" class="tc-del" data-tc-delete title="Delete this message">Delete</button><?php endif; ?>
                <?php endif; ?>
            </small>
        </div>
    </article>
    <?php
    return (string)ob_get_clean();
}
