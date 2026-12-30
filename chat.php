<?php
require_once __DIR__.'/includes/layout.php';
require_once __DIR__.'/includes/zoom.php';
require_once __DIR__.'/includes/chat-messages.php';
$user=require_roles(['admin','manager','employee','client']);
const CHAT_ONLINE_SECONDS=90;
// Who can chat with whom:
//  - Managing Director / managers: employees, clients, and groups that mix employees and clients.
//  - Employees: the team (and groups they are added to).
//  - Clients: the Managing Director / managers only (and groups the Managing Director adds them to).
$isClientUser=$user['role']==='client';
$chatRoles=in_array($user['role'],['admin','manager'],true)?['admin','manager','employee','client']:($isClientUser?['admin','manager']:['admin','manager','employee']);

// Keep presence fresh while the chat page (and its 3-second polling) is open.
query('UPDATE users SET last_seen_at=NOW() WHERE id=? AND (last_seen_at IS NULL OR last_seen_at<NOW()-INTERVAL 15 SECOND)',[$user['id']]);

function chat_file_size_label(int $bytes): string
{
    if ($bytes>=1073741824) return number_format($bytes/1073741824,2).' GB';
    if ($bytes>=1048576) return number_format($bytes/1048576,1).' MB';
    if ($bytes>=1024) return number_format($bytes/1024,0).' KB';
    return $bytes.' B';
}

function chat_attachments_from_rows(array $messages): array
{
    if (!$messages) return [];
    $ids=array_map(static fn($message)=>(int)$message['id'],$messages);
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $attachments=rows("SELECT id,message_id,original_file_name,mime_type,file_size_bytes,is_voice,restored_at FROM chat_attachments WHERE message_id IN ($placeholders) ORDER BY id",$ids);
    $byMessage=[];
    foreach ($attachments as $attachment) $byMessage[(int)$attachment['message_id']][]=$attachment;
    return $byMessage;
}

function chat_short_date(?string $at): string
{
    if (!$at) return '';
    $time=strtotime($at); $day=date('Y-m-d',$time);
    if ($day===today()) return date('g:i A',$time);
    if ($day===date('Y-m-d',strtotime('-1 day'))) return 'Yesterday';
    return date('j M',$time);
}

function chat_mark_read(int $conversationId,int $userId): void
{
    query('UPDATE chat_participants p SET p.last_read_message_id=GREATEST(p.last_read_message_id,COALESCE((SELECT MAX(m.id) FROM chat_messages m WHERE m.conversation_id=?),0)) WHERE p.conversation_id=? AND p.user_id=?',[$conversationId,$conversationId,$userId]);
    // Opening the chat clears its "new message" notification.
    try { query('UPDATE notifications SET read_at=NOW() WHERE recipient_id=? AND chat_conversation_id=? AND read_at IS NULL',[$userId,$conversationId]); } catch (Throwable $e) { /* older schema */ }
}

/**
 * New message → a notification for every other member, titled with who sent it: "💬 Ravi" (private) or
 * "💬 Ravi · Design team" (group); the text is the message itself.
 * One notification per conversation stays until the chat is opened; newer messages are added to it (the last 3 are
 * shown, one per line) and its time is updated, so the screen alert shows what was actually written.
 */
function chat_notify(int $conversationId,int $messageId,array $sender,string $body,int $fileCount,bool $voice=false,array $mentionedIds=[],bool $mentionsOnly=false): void
{
    try {
        $room=one('SELECT conversation_type,title FROM chat_conversations WHERE id=?',[$conversationId]);
        if (!$room) return;
        $title=$room['conversation_type']==='group'?mb_substr('💬 '.$sender['full_name'].' · '.($room['title']?:'Group chat'),0,200):mb_substr('💬 '.$sender['full_name'],0,200);
        $line=$body!==''?mb_strimwidth(trim((string)preg_replace('/\s+/u',' ',$body)),0,300,'…'):($voice?'🎙️ Sent a voice note':'📎 Sent '.($fileCount===1?'a file':$fileCount.' files'));
        if ($body!=='' && $fileCount) $line.=$voice?' 🎙️':' 📎';
        // In a group, each line says who wrote it, because the title only names the latest sender.
        if ($room['conversation_type']==='group') $line=$sender['full_name'].': '.$line;
        foreach (rows('SELECT p.user_id FROM chat_participants p
            LEFT JOIN chat_history_clears h ON h.conversation_id=p.conversation_id AND h.user_id=p.user_id
            WHERE p.conversation_id=? AND p.user_id<>? AND COALESCE(h.through_message_id,0)<?',[$conversationId,(int)$sender['id'],$messageId]) as $member) {
            $mentioned=in_array((int)$member['user_id'],$mentionedIds,true);
            if ($mentionsOnly && !$mentioned) continue;
            $notificationLine=$mentioned?'Mentioned you · '.$line:$line;
            $existing=one('SELECT id FROM notifications WHERE recipient_id=? AND chat_conversation_id=? AND read_at IS NULL ORDER BY id DESC LIMIT 1',[(int)$member['user_id'],$conversationId]);
            if ($existing) {
                // Keep the last 3 unread messages, oldest first.
                $lines=array_values(array_filter(explode("
",(string)(one('SELECT message FROM notifications WHERE id=?',[$existing['id']])['message']??'')),static fn($l)=>trim($l)!==''));
                $lines[]=$notificationLine;
                query('UPDATE notifications SET title=?,message=?,sender_id=?,created_at=NOW() WHERE id=?',[$title,implode("
",array_slice($lines,-3)),(int)$sender['id'],$existing['id']]);
            }
            else query("INSERT INTO notifications (recipient_id,sender_id,notification_type,title,message,chat_conversation_id) VALUES (?,?,'general',?,?,?)",[(int)$member['user_id'],(int)$sender['id'],$title,$notificationLine,$conversationId]);
        }
    } catch (Throwable $e) { error_log('Chat notification failed: '.$e->getMessage()); }
}

/** Read receipt + presence for the open conversation. */
function chat_room_state(array $conversation,int $userId): array
{
    $others=rows('SELECT p.last_read_message_id,u.last_seen_at,(u.last_seen_at IS NOT NULL AND u.last_seen_at>=NOW()-INTERVAL '.CHAT_ONLINE_SECONDS.' SECOND) AS is_online,TIMESTAMPDIFF(SECOND,u.last_seen_at,NOW()) AS seconds_ago FROM chat_participants p JOIN users u ON u.id=p.user_id WHERE p.conversation_id=? AND p.user_id<>?',[(int)$conversation['id'],$userId]);
    $readUpto=$others?min(array_map(static fn($o)=>(int)$o['last_read_message_id'],$others)):0;
    if ($conversation['conversation_type']==='group') {
        $online=count(array_filter($others,static fn($o)=>(int)$o['is_online']===1));
        return ['read_upto'=>$readUpto,'online'=>$online>0,'presence'=>$online?$online.' online':(count($others)+1).' members'];
    }
    $other=$others[0]??null;
    if (!$other || !$other['last_seen_at']) return ['read_upto'=>$readUpto,'online'=>false,'presence'=>'Offline'];
    if ((int)$other['is_online']===1) return ['read_upto'=>$readUpto,'online'=>true,'presence'=>'Online'];
    $ago=max(0,(int)$other['seconds_ago']); $seen=strtotime($other['last_seen_at']);
    if ($ago<3600) $label='Last seen '.max(1,intdiv($ago,60)).' min ago';
    elseif (date('Y-m-d',$seen)===today()) $label='Last seen today at '.date('g:i A',$seen);
    elseif (date('Y-m-d',$seen)===date('Y-m-d',strtotime('-1 day'))) $label='Last seen yesterday at '.date('g:i A',$seen);
    else $label='Last seen '.date('j M',$seen);
    return ['read_upto'=>$readUpto,'online'=>false,'presence'=>$label];
}

/** Conversation list rows with label, preview, time, unread count and online flag. */
function chat_conversation_rows(int $userId): array
{
    $list=rows("SELECT c.id,c.conversation_type,c.title,c.created_at,
        latest.id AS last_message_id,latest.body AS last_body,latest.deleted_at IS NOT NULL AS last_deleted,
        latest.sender_id AS last_sender,latest.created_at AS last_at,
        EXISTS(SELECT 1 FROM chat_attachments a WHERE a.message_id=latest.id AND a.is_voice=1) AS last_voice,
        (SELECT GROUP_CONCAT(u.full_name ORDER BY u.full_name SEPARATOR ', ') FROM chat_participants p JOIN users u ON u.id=p.user_id WHERE p.conversation_id=c.id AND p.user_id<>?) AS other_members,
        (SELECT COUNT(*) FROM chat_messages m WHERE m.conversation_id=c.id AND m.id>mine.last_read_message_id AND m.sender_id<>?) AS unread,
        (SELECT MAX(u.last_seen_at IS NOT NULL AND u.last_seen_at>=NOW()-INTERVAL ".CHAT_ONLINE_SECONDS." SECOND) FROM chat_participants p JOIN users u ON u.id=p.user_id WHERE p.conversation_id=c.id AND p.user_id<>?) AS other_online,
        (SELECT COUNT(*) FROM chat_participants p JOIN users u ON u.id=p.user_id WHERE p.conversation_id=c.id AND p.user_id<>? AND u.role='client') AS client_members
        FROM chat_conversations c JOIN chat_participants mine ON mine.conversation_id=c.id AND mine.user_id=?
        LEFT JOIN chat_history_clears h ON h.conversation_id=c.id AND h.user_id=mine.user_id
        LEFT JOIN chat_messages latest ON latest.id=(SELECT MAX(m.id) FROM chat_messages m WHERE m.conversation_id=c.id)
        WHERE h.through_message_id IS NULL OR latest.id>h.through_message_id
        ORDER BY COALESCE(latest.created_at,c.created_at) DESC,c.id DESC",[$userId,$userId,$userId,$userId,$userId]);
    foreach ($list as &$row) {
        $isGroup=$row['conversation_type']==='group';
        $row['label']=($isGroup?($row['title']?:$row['other_members']):$row['other_members'])?:'Chat';
        if ((int)$row['last_deleted']===1) $row['preview']=((int)$row['last_sender']===$userId?'You: ':'').'🚫 Message deleted';
        elseif ($row['last_body']!==null && $row['last_body']!=='') $row['preview']=((int)$row['last_sender']===$userId?'You: ':'').mb_strimwidth($row['last_body'],0,60,'…');
        elseif ($row['last_message_id']) $row['preview']=((int)$row['last_sender']===$userId?'You: ':'').($row['last_voice']?'🎙️ Voice note':'📎 File');
        else $row['preview']=$isGroup?'Group chat':'Private chat';
        $row['when']=chat_short_date($row['last_at']);
        $row['unread']=(int)$row['unread'];
        $row['online']=!$isGroup && (int)$row['other_online']===1;
        // kind: "group", "client" (private chat with a client) or "staff" (private chat with the team)
        $row['has_client']=(int)$row['client_members']>0;
        $row['kind']=$isGroup?'group':($row['has_client']?'client':'staff');
        unset($row['last_body'],$row['last_deleted'],$row['last_voice'],$row['other_online'],$row['client_members']);
    }
    unset($row);
    return $list;
}

function chat_initials(?string $name): string
{
    $out='';
    foreach (array_slice(preg_split('/\s+/',trim((string)$name))?:[],0,2) as $part) $out.=mb_strtoupper(mb_substr($part,0,1));
    return $out?:'?';
}

function chat_whatsapp_phone(int $conversationId,int $userId,bool $group): string
{
    if ($group) return '';
    $person=one("SELECT u.role,ep.phone,(SELECT COALESCE(NULLIF(cl.whatsapp,''),cl.phone) FROM clients cl WHERE cl.user_id=u.id AND cl.deleted_at IS NULL ORDER BY cl.id LIMIT 1) AS client_phone
        FROM chat_participants p JOIN users u ON u.id=p.user_id LEFT JOIN employee_profiles ep ON ep.user_id=u.id WHERE p.conversation_id=? AND p.user_id<>? ORDER BY u.full_name LIMIT 1",[$conversationId,$userId]);
    if (!$person) return '';
    $digits=preg_replace('/\D+/','',(string)($person['role']==='client'?$person['client_phone']:$person['phone']));
    if (strlen($digits)===10) $digits='91'.$digits;
    return strlen($digits)>=11?$digits:'';
}

function chat_json(array $payload): void
{
    // A buffered PHP upload notice must not turn a committed send into an invalid JSON response.
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}

if (isset($_GET['messages'])) {
    $conversationId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $afterId=filter_var($_GET['after']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $revision=filter_var($_GET['revision']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if (!$conversationId || $afterId===false || $revision===false) fail(400,'Invalid chat request.');
    $conversation=chat_conversation_for_user($conversationId,(int)$user['id']);
    if (!$conversation) fail(403,'You are not a member of this chat.');
    if (($_GET['seen']??'')==='1') chat_mark_read($conversationId,(int)$user['id']);
    $group=$conversation['conversation_type']==='group';
    $state=chat_room_state($conversation,(int)$user['id']);
    $currentRevision=(int)$conversation['message_revision'];
    $throughId=(int)$conversation['through_message_id'];
    $messages=chat_message_rows($conversationId,$throughId,'AND m.id>?',[$afterId],'m.id');
    $updates=$currentRevision>$revision
        ?chat_message_rows($conversationId,$throughId,'AND m.change_revision>? AND m.change_revision<=? AND m.id<=?',[$revision,$currentRevision,$afterId],'m.change_revision')
        :[];
    $nextRevision=count($updates)===100?(int)$updates[99]['change_revision']:$currentRevision;
    $changedMessages=array_merge($messages,$updates);
    $files=chat_attachments_from_rows($changedMessages);
    $reactions=chat_reactions_from_rows($changedMessages,(int)$user['id']);
    $waBase='https://wa.me/'.(($messages || $updates)?chat_whatsapp_phone($conversationId,(int)$user['id'],$group):'');
    $pack=static function(array $message) use ($files,$reactions,$group,$waBase,$state,$user): array {
        $attachments=$files[(int)$message['id']]??[];
        return $message+[
            'files'=>array_map(static fn($f)=>$f+['size_label'=>chat_file_size_label((int)$f['file_size_bytes'])],$attachments),
            'time'=>date('g:i A',strtotime($message['created_at'])),
            'day'=>date('Y-m-d',strtotime($message['created_at'])),
            'html'=>chat_message_html($message,$attachments,$reactions[(int)$message['id']]??[],(int)$user['id'],$group,$waBase,$state['read_upto']),
        ];
    };
    $payload=['messages'=>array_map($pack,$messages),'updates'=>array_map($pack,$updates),'revision'=>$nextRevision,
        'through_message_id'=>$conversation['through_message_id'],'mention_members'=>$group?chat_mention_members($conversationId,(int)$user['id']):[]];
    if (!isset($_GET['revision'])) {
        $payload['deleted']=array_map('intval',array_column(rows('SELECT id FROM chat_messages WHERE conversation_id=? AND id>? AND deleted_at>=NOW()-INTERVAL 1 DAY',[$conversationId,$throughId]),'id'));
    }
    chat_json($payload+$state);
}
if (isset($_GET['conversations'])) {
    chat_json(['conversations'=>chat_conversation_rows((int)$user['id'])]);
}

$error=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    check_csrf();
    $storedFiles=[];
    try {
        $action=$_POST['action']??'';
        if ($action==='create_conversation') {
            // "Employee chat" and "Client chat" are private chats; "Group" can mix employees and clients.
            $kind=(string)($_POST['chat_kind']??'');
            $type=$kind!==''?($kind==='group'?'group':'private'):(string)($_POST['conversation_type']??'');
            if (!in_array($type,['group','private'],true)) throw new InvalidArgumentException('Choose a group or private chat.');
            if ($type==='group' && $isClientUser) throw new InvalidArgumentException('Only the Managing Director can create groups.');
            $rawIds=$_POST['user_ids']??[];
            if (!is_array($rawIds)) throw new InvalidArgumentException('Choose valid chat participants.');
            $participantIds=[];
            foreach ($rawIds as $rawId) $participantIds[]=positive_id($rawId);
            $participantIds=array_values(array_unique($participantIds));
            if (in_array((int)$user['id'],$participantIds,true)) throw new InvalidArgumentException('You are already included in this chat.');
            if ($type==='private' && count($participantIds)!==1) throw new InvalidArgumentException('Choose exactly one person for a private chat.');
            if ($type==='group' && count($participantIds)<1) throw new InvalidArgumentException('Choose at least one person for a group chat.');
            $placeholders=implode(',',array_fill(0,count($participantIds),'?'));
            $rolePlaceholders=implode(',',array_fill(0,count($chatRoles),'?'));
            $validUsers=rows("SELECT id FROM users WHERE id IN ($placeholders) AND role IN ($rolePlaceholders) AND account_status='active' AND deleted_at IS NULL",array_merge($participantIds,$chatRoles));
            if (count($validUsers)!==count($participantIds)) throw new InvalidArgumentException('One or more selected users are unavailable.');
            if ($type==='private') {
                // Reuse an existing private chat with the same person instead of creating duplicates.
                $existing=one("SELECT c.id FROM chat_conversations c JOIN chat_participants a ON a.conversation_id=c.id AND a.user_id=? JOIN chat_participants b ON b.conversation_id=c.id AND b.user_id=? WHERE c.conversation_type='private' AND (SELECT COUNT(*) FROM chat_participants x WHERE x.conversation_id=c.id)=2 ORDER BY c.id LIMIT 1",[$user['id'],$participantIds[0]]);
                if ($existing) redirect('chat.php?id='.(int)$existing['id']);
            }
            $title=$type==='group'?(isset($_POST['title'])?text_input('title',120,false):''):'';
            db()->beginTransaction();
            query('INSERT INTO chat_conversations (conversation_type,title,created_by) VALUES (?,?,?)',[$type,$title?:null,$user['id']]);
            $conversationId=(int)db()->lastInsertId();
            foreach (array_merge([(int)$user['id']],$participantIds) as $participantId) {
                query('INSERT INTO chat_participants (conversation_id,user_id,added_by) VALUES (?,?,?)',[$conversationId,$participantId,$user['id']]);
            }
            db()->commit();
            redirect('chat.php?id='.$conversationId);
        }
        if ($action==='delete_conversation') {
            $conversationId=positive_id($_POST['conversation_id']??null);
            $userId=(int)$user['id'];
            if (($_POST['confirm_delete']??'')!=='me') throw new InvalidArgumentException('Confirm that you want to delete this chat for yourself.');
            db()->beginTransaction();
            chat_lock_conversation($conversationId,$userId);
            // A zero cutoff hides an empty chat. Newer messages make the chat visible again.
            $throughId=(int)one('SELECT MAX(id) AS last_id FROM chat_messages WHERE conversation_id=?',[$conversationId])['last_id'];
            query('INSERT INTO chat_history_clears (conversation_id,user_id,through_message_id) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE through_message_id=GREATEST(through_message_id,VALUES(through_message_id))',[$conversationId,$userId,$throughId]);
            query('UPDATE chat_participants SET last_read_message_id=GREATEST(last_read_message_id,?) WHERE conversation_id=? AND user_id=?',[$throughId,$conversationId,$userId]);
            query('DELETE FROM notifications WHERE recipient_id=? AND chat_conversation_id=?',[$userId,$conversationId]);
            db()->commit();
            flash('Chat deleted for you.');
            redirect('chat.php?list=1');
        }
        if ($action==='remove_member') {
            // Admins, managers and the person who created the group can remove a member.
            $conversationId=positive_id($_POST['conversation_id']??null);
            $removeId=positive_id($_POST['user_id']??null);
            $group=one("SELECT c.id,c.created_by FROM chat_conversations c JOIN chat_participants p ON p.conversation_id=c.id AND p.user_id=? WHERE c.id=? AND c.conversation_type='group'",[$user['id'],$conversationId]);
            if (!$group) throw new InvalidArgumentException('You can only manage a group you are in.');
            if (!in_array($user['role'],['admin','manager'],true) && (int)$group['created_by']!==(int)$user['id']) throw new InvalidArgumentException('Only the group creator, the Managing Director and managers can remove members.');
            if ($removeId===(int)$user['id']) throw new InvalidArgumentException('You cannot remove yourself.');
            db()->beginTransaction();
            chat_lock_conversation($conversationId,(int)$user['id']);
            $removed=one('SELECT u.full_name FROM chat_participants p JOIN users u ON u.id=p.user_id WHERE p.conversation_id=? AND p.user_id=?',[$conversationId,$removeId]);
            if (!$removed) throw new InvalidArgumentException('This person is no longer in the group.');
            query('DELETE FROM chat_participants WHERE conversation_id=? AND user_id=?',[$conversationId,$removeId]);
            query('INSERT INTO chat_messages (conversation_id,sender_id,body) VALUES (?,?,?)',[$conversationId,$user['id'],'➖ Removed '.$removed['full_name'].' from the group']);
            $messageId=(int)db()->lastInsertId();
            query('UPDATE chat_participants SET last_read_message_id=GREATEST(last_read_message_id,?) WHERE conversation_id=? AND user_id=?',[$messageId,$conversationId,$user['id']]);
            query('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=?',[$conversationId]);
            db()->commit();
            redirect('chat.php?id='.$conversationId.'#chat-latest');
        }
        if ($action==='add_members') {
            // Any member of a group can add more people to it.
            $conversationId=positive_id($_POST['conversation_id']??null);
            if (!one("SELECT c.id FROM chat_conversations c JOIN chat_participants p ON p.conversation_id=c.id AND p.user_id=? WHERE c.id=? AND c.conversation_type='group'",[$user['id'],$conversationId])) throw new InvalidArgumentException('You can only add people to a group you are in.');
            $rawIds=$_POST['user_ids']??[];
            if (!is_array($rawIds) || !$rawIds) throw new InvalidArgumentException('Choose at least one person to add.');
            $newIds=array_values(array_unique(array_map(static fn($v)=>positive_id($v),$rawIds)));
            $placeholders=implode(',',array_fill(0,count($newIds),'?'));
            if ($isClientUser) throw new InvalidArgumentException('Only the Managing Director can add people to a group.');
            $rolePlaceholders=implode(',',array_fill(0,count($chatRoles),'?'));
            db()->beginTransaction();
            chat_lock_conversation($conversationId,(int)$user['id']);
            $valid=rows("SELECT id,full_name FROM users WHERE id IN ($placeholders) AND role IN ($rolePlaceholders) AND account_status='active' AND deleted_at IS NULL AND id NOT IN (SELECT user_id FROM chat_participants WHERE conversation_id=?) ORDER BY full_name",array_merge($newIds,$chatRoles,[$conversationId]));
            if (!$valid) throw new InvalidArgumentException('Those people are already in this group.');
            // New members start "read" up to now, so old messages do not show as unread.
            $lastMessage=(int)(one('SELECT MAX(id) AS m FROM chat_messages WHERE conversation_id=?',[$conversationId])['m']??0);
            foreach ($valid as $person) query('INSERT INTO chat_participants (conversation_id,user_id,added_by,last_read_message_id) VALUES (?,?,?,?)',[$conversationId,$person['id'],$user['id'],$lastMessage]);
            query('INSERT INTO chat_messages (conversation_id,sender_id,body) VALUES (?,?,?)',[$conversationId,$user['id'],'➕ Added '.implode(', ',array_column($valid,'full_name')).' to the group']);
            $messageId=(int)db()->lastInsertId();
            query('UPDATE chat_participants SET last_read_message_id=GREATEST(last_read_message_id,?) WHERE conversation_id=? AND user_id=?',[$messageId,$conversationId,$user['id']]);
            query('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=?',[$conversationId]);
            db()->commit();
            redirect('chat.php?id='.$conversationId.'#chat-latest');
        }
        if ($action==='start_zoom') {
            // Staff start an instant Zoom meeting; the join link is posted in this chat and the starter joins as host.
            if (!in_array($user['role'],['admin','manager'],true)) throw new InvalidArgumentException('Only the Managing Director and managers can start a Zoom meeting.');
            $conversationId=positive_id($_POST['conversation_id']??null);
            $room=one('SELECT c.id,c.conversation_type,c.title FROM chat_conversations c JOIN chat_participants p ON p.conversation_id=c.id AND p.user_id=? WHERE c.id=?',[$user['id'],$conversationId]);
            if (!$room) throw new InvalidArgumentException('You are not a member of this chat.');
            if (!zoom_connected()) throw new InvalidArgumentException('Zoom account is not connected yet. Open Zoom meetings and click “Connect Zoom account”.');
            $title=($room['conversation_type']==='group' && $room['title'] ? $room['title'] : 'Chat').' · Zoom meeting';
            $zoomMeeting=zoom_create_instant_meeting($title);
            db()->beginTransaction();
            chat_lock_conversation($conversationId,(int)$user['id']);
            $meetingId=zoom_save_instant_meeting($zoomMeeting,$title,(int)$user['id']);
            $body='📹 '.$user['full_name'].' started a Zoom meeting. Join here: '.zoom_base_url().'/zoom-join.php?id='.$meetingId;
            query('INSERT INTO chat_messages (conversation_id,sender_id,body) VALUES (?,?,?)',[$conversationId,$user['id'],$body]);
            $messageId=(int)db()->lastInsertId();
            query('UPDATE chat_participants SET last_read_message_id=GREATEST(last_read_message_id,?) WHERE conversation_id=? AND user_id=?',[$messageId,$conversationId,$user['id']]);
            query('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=?',[$conversationId]);
            db()->commit();
            redirect('zoom-join.php?id='.$meetingId.'&back='.rawurlencode('chat.php?id='.$conversationId));
        }
        if ($action==='react_to_message') {
            $conversationId=positive_id($_POST['conversation_id']??null);
            $messageId=positive_id($_POST['message_id']??null);
            $emoji=$_POST['emoji']??null;
            if (!is_string($emoji) || ($emoji!=='' && !isset(CHAT_REACTIONS[$emoji]))) throw new InvalidArgumentException('Choose a valid reaction.');
            db()->beginTransaction();
            $conversation=chat_lock_conversation($conversationId,(int)$user['id']);
            if ($messageId<=$conversation['through_message_id'] || !one('SELECT id FROM chat_messages WHERE id=? AND conversation_id=? AND deleted_at IS NULL',[$messageId,$conversationId])) throw new InvalidArgumentException('This message is unavailable.');
            $previous=one('SELECT emoji FROM chat_message_reactions WHERE message_id=? AND user_id=?',[$messageId,$user['id']]);
            if ($emoji!==($previous['emoji']??'')) {
                if ($emoji==='') query('DELETE FROM chat_message_reactions WHERE message_id=? AND user_id=?',[$messageId,$user['id']]);
                else query('INSERT INTO chat_message_reactions (message_id,user_id,emoji) VALUES (?,?,?) ON DUPLICATE KEY UPDATE emoji=VALUES(emoji)',[$messageId,$user['id'],$emoji]);
                $revision=(int)$conversation['message_revision']+1;
                query('UPDATE chat_messages SET change_revision=? WHERE id=?',[$revision,$messageId]);
                query('UPDATE chat_conversations SET message_revision=? WHERE id=?',[$revision,$conversationId]);
            }
            db()->commit();
            chat_json(['ok'=>true]);
        }
        if ($action==='edit_message' || $action==='delete_message') {
            $messageId=positive_id($_POST['message_id']??null);
            $message=one('SELECT id,conversation_id FROM chat_messages WHERE id=? AND sender_id=?',[$messageId,$user['id']]);
            $verb=$action==='edit_message'?'edit':'delete';
            if (!$message) throw new InvalidArgumentException('You can '.$verb.' only your own messages.');
            $conversationId=(int)$message['conversation_id'];
            db()->beginTransaction();
            $conversation=chat_lock_conversation($conversationId,(int)$user['id']);
            $message=one('SELECT body,mentions_json FROM chat_messages WHERE id=? AND id>? AND deleted_at IS NULL FOR UPDATE',[$messageId,$conversation['through_message_id']]);
            if (!$message) throw new InvalidArgumentException('This message has been deleted.');
            $revision=(int)$conversation['message_revision']+1;
            $removedFiles=[]; $newMentions=[]; $changed=true;
            if ($action==='edit_message') {
                $body=text_input('body',5000,false);
                if (isset($_POST['edit_version']) && hash('sha256',$message['body'])!==$_POST['edit_version']) {
                    throw new InvalidArgumentException('This message changed in another window. Reopen Edit and try again.');
                }
                if ($body==='' && !one('SELECT id FROM chat_attachments WHERE message_id=? LIMIT 1',[$messageId])) throw new InvalidArgumentException('Write a message before saving.');
                $changed=$body!==$message['body'];
                if ($changed) {
                    $previous=json_decode($message['mentions_json']??'[]',true)?:[];
                    $members=$conversation['conversation_type']==='group'?chat_mention_members($conversationId,(int)$user['id']):[];
                    $mentions=chat_resolve_mentions($body,$members,$previous);
                    $newMentions=array_values(array_diff($mentions,$previous));
                    query('UPDATE chat_messages SET body=?,mentions_json=?,edited_at=NOW(),change_revision=? WHERE id=?',[$body,$mentions?json_encode($mentions):null,$revision,$messageId]);
                }
            } else {
                $removedFiles=rows('SELECT storage_path,is_voice FROM chat_attachments WHERE message_id=?',[$messageId]);
                query('DELETE FROM chat_attachments WHERE message_id=?',[$messageId]);
                query('DELETE FROM chat_message_reactions WHERE message_id=?',[$messageId]);
                query("UPDATE chat_messages SET body='',mentions_json=NULL,deleted_at=NOW(),change_revision=? WHERE id=?",[$revision,$messageId]);
            }
            if ($changed) query('UPDATE chat_conversations SET message_revision=? WHERE id=?',[$revision,$conversationId]);
            db()->commit();
            foreach ($removedFiles as $file) chat_remove_attachment($file);
            if ($newMentions) chat_notify($conversationId,$messageId,$user,$body,0,false,$newMentions,true);
            if (($_POST['ajax']??'')==='1') chat_json(['ok'=>true]);
            redirect('chat.php?id='.$conversationId.'#chat-latest');
        }
        if ($action==='send_message') {
            $conversationId=positive_id($_POST['conversation_id']??null);
            if (!one('SELECT conversation_id FROM chat_participants WHERE conversation_id=? AND user_id=?',[$conversationId,$user['id']])) throw new InvalidArgumentException('You are not a member of this chat.');
            $body=isset($_POST['body'])?text_input('body',5000,false):'';
            $upload=$_FILES['files']??null; $files=[]; $maxBytes=5*1024*1024*1024; $totalBytes=0;
            if ($upload && isset($upload['name'])) {
                if (!is_array($upload['name']) || count($upload['name'])>20) throw new InvalidArgumentException('Attach up to 20 files in one message.');
                foreach ($upload['name'] as $index=>$originalName) {
                    $uploadError=(int)($upload['error'][$index]??UPLOAD_ERR_NO_FILE);
                    if ($uploadError===UPLOAD_ERR_NO_FILE) continue;
                    if ($uploadError===UPLOAD_ERR_INI_SIZE || $uploadError===UPLOAD_ERR_FORM_SIZE) throw new InvalidArgumentException('A file is larger than the server upload limit. The app allows up to 5 GB per message; hosting limits may be lower.');
                    if ($uploadError!==UPLOAD_ERR_OK || !upload_is_valid((string)($upload['tmp_name'][$index]??''))) throw new InvalidArgumentException('A file upload failed. Check the server upload limits and try again.');
                    $size=filesize($upload['tmp_name'][$index]);
                    if ($size===false || $size<0 || $size>$maxBytes) throw new InvalidArgumentException('Each attached file must be 5 GB or smaller.');
                    $totalBytes+=$size;
                    if ($totalBytes>$maxBytes) throw new InvalidArgumentException('Attachments in one message must total 5 GB or less.');
                    $name=basename(str_replace('\\','/',(string)$originalName));
                    $name=preg_replace('/[\\x00-\\x1F\\x7F]/u','',$name)?:'chat-file';
                    if (strlen($name)>255) $name=mb_strcut($name,0,255,'UTF-8');
                    $mime=upload_detected_mime($upload['tmp_name'][$index]);
                    $files[]=['tmp'=>$upload['tmp_name'][$index],'name'=>$name,'size'=>$size,'mime'=>substr($mime,0,100)];
                }
            }
            $voice=isset($_FILES['voice']) && ($_FILES['voice']['error']??null)!==UPLOAD_ERR_NO_FILE;
            // If hosting dropped the upload or its session token, keep the draft instead of posting the caption alone.
            if (isset($_POST['voice_bytes']) && !$voice) throw new InvalidArgumentException('The voice note did not reach the server. Check file uploads and session storage, then try again.');
            if ($voice) {
                if (count($files)>=20) throw new InvalidArgumentException('Attach up to 20 items, including the voice note.');
                $recording=chat_voice_upload($_FILES['voice']);
                if (isset($_POST['voice_bytes']) && (string)$recording['size']!==$_POST['voice_bytes']) throw new InvalidArgumentException('The voice note arrived incomplete. Please send it again.');
                if ($totalBytes+$recording['size']>$maxBytes) throw new InvalidArgumentException('Attachments in one message must total 5 GB or less.');
                $files[]=$recording;
            }
            $replyId=($_POST['reply_to_message_id']??'')!==''?positive_id($_POST['reply_to_message_id']):null;
            if ($body==='' && !$files) throw new InvalidArgumentException('Write a message, record a voice note, or choose a file to send.');
            db()->beginTransaction();
            $conversation=chat_lock_conversation($conversationId,(int)$user['id']);
            if ($replyId && ($replyId<=$conversation['through_message_id'] || !one('SELECT id FROM chat_messages WHERE id=? AND conversation_id=? AND deleted_at IS NULL',[$replyId,$conversationId]))) {
                throw new InvalidArgumentException('The message you are replying to is unavailable.');
            }
            $members=$conversation['conversation_type']==='group'?chat_mention_members($conversationId,(int)$user['id']):[];
            $mentions=chat_resolve_mentions($body,$members);
            query('INSERT INTO chat_messages (conversation_id,sender_id,body,reply_to_message_id,mentions_json) VALUES (?,?,?,?,?)',[$conversationId,$user['id'],$body,$replyId,$mentions?json_encode($mentions):null]);
            $messageId=(int)db()->lastInsertId();
            foreach ($files as $file) {
                $relative=chat_store_attachment($file);
                $storedFiles[]=['storage_path'=>$relative,'is_voice'=>$file['is_voice']??0];
                query('INSERT INTO chat_attachments (message_id,original_file_name,storage_path,mime_type,file_size_bytes,uploaded_by,is_voice) VALUES (?,?,?,?,?,?,?)',[$messageId,$file['name'],$relative,$file['mime'],$file['size'],$user['id'],$file['is_voice']??0]);
                chat_save_backup((int)db()->lastInsertId(),__DIR__.'/'.$relative,$file['size']);
            }
            query('UPDATE chat_participants SET last_read_message_id=GREATEST(last_read_message_id,?) WHERE conversation_id=? AND user_id=?',[$messageId,$conversationId,$user['id']]);
            query('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=?',[$conversationId]);
            db()->commit();
            $storedFiles=[]; // Notification failures must never remove committed attachments.
            chat_notify($conversationId,$messageId,$user,$body,count($files),$voice,array_values($mentions));
            if (($_POST['ajax']??'')==='1') chat_json(['ok'=>true]);
            redirect('chat.php?id='.$conversationId.'#chat-latest');
        }
        throw new InvalidArgumentException('Invalid chat action.');
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        foreach ($storedFiles as $file) chat_remove_attachment($file);
        $error=mutation_error($exception);
        if (($_POST['ajax']??'')==='1') { http_response_code(400); chat_json(['ok'=>false,'error'=>$error]); }
    }
}

$selectedId=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$selected=$selectedId?chat_conversation_for_user($selectedId,(int)$user['id']):null;
if ($selectedId && !$selected) fail(404,'Chat not found.');
if ($selected) chat_mark_read($selectedId,(int)$user['id']);
$conversations=chat_conversation_rows((int)$user['id']);
if (!$selected && $conversations && !isset($_GET['list'])) {
    $selectedId=(int)$conversations[0]['id'];
    $selected=chat_conversation_for_user($selectedId,(int)$user['id']);
    chat_mark_read($selectedId,(int)$user['id']);
    $conversations[0]['unread']=0;
}
$throughId=(int)($selected['through_message_id']??0);
$messages=$selected?array_reverse(chat_message_rows($selectedId,$throughId)):[];
$focusId=filter_var($_GET['focus']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
if ($messages && $focusId && $focusId<(int)$messages[0]['id']) {
    $messages=array_merge(chat_message_rows($selectedId,$throughId,'AND m.id=?',[$focusId]),$messages);
}
$filesByMessage=chat_attachments_from_rows($messages);
$reactionsByMessage=chat_reactions_from_rows($messages,(int)$user['id']);
$rolePlaceholders=implode(',',array_fill(0,count($chatRoles),'?'));
$people=rows("SELECT u.id,u.full_name,u.role,COALESCE(d.name,'') AS department_name FROM users u LEFT JOIN employee_profiles ep ON ep.user_id=u.id LEFT JOIN departments d ON d.id=ep.department_id WHERE u.id<>? AND u.role IN ($rolePlaceholders) AND u.account_status='active' AND u.deleted_at IS NULL AND (u.role<>'client' OR EXISTS (SELECT 1 FROM clients cl WHERE cl.user_id=u.id AND cl.deleted_at IS NULL AND cl.is_active=1)) ORDER BY u.role='client',u.full_name",array_merge([$user['id']],$chatRoles));
$hasClients=in_array('client',array_column($people,'role'),true);
$initials='chat_initials';
$profileOf=static fn(int $id)=>one("SELECT u.id,u.full_name,u.username,u.role,u.deleted_at,ep.designation,d.name AS department_name,(SELECT cl.id FROM clients cl WHERE cl.user_id=u.id AND cl.deleted_at IS NULL ORDER BY cl.id LIMIT 1) AS client_id FROM users u LEFT JOIN employee_profiles ep ON ep.user_id=u.id LEFT JOIN departments d ON d.id=ep.department_id WHERE u.id=?",[$id]);
$dayLabel=static function(string $at): string { $d=date('Y-m-d',strtotime($at)); return $d===today()?'Today':($d===date('Y-m-d',strtotime('-1 day'))?'Yesterday':date('l, j M Y',strtotime($at))); };
$isStaff=in_array($user['role'],['admin','manager'],true);
$roomTitle=''; $roomProfile=null; $members=[]; $sharedFiles=[]; $roomState=['read_upto'=>0,'online'=>false,'presence'=>''];
$isGroupRoom=($selected['conversation_type']??'')==='group';
$mentionMembers=[];
if ($selected) {
    $members=rows("SELECT u.id,u.full_name,u.role FROM chat_participants p JOIN users u ON u.id=p.user_id WHERE p.conversation_id=? AND p.user_id<>? ORDER BY u.full_name",[$selectedId,$user['id']]);
    $memberNames=implode(', ',array_column($members,'full_name'));
    $roomTitle=$selected['conversation_type']==='group'?($selected['title']?:$memberNames):$memberNames;
    if ($selected['conversation_type']==='private' && $members) $roomProfile=$profileOf((int)$members[0]['id']);
    $sharedFiles=rows('SELECT a.id,a.message_id,a.original_file_name,a.file_size_bytes,a.created_at FROM chat_attachments a JOIN chat_messages m ON m.id=a.message_id WHERE m.conversation_id=? AND m.id>? ORDER BY a.id DESC LIMIT 12',[$selectedId,$throughId]);
    $roomState=chat_room_state($selected,(int)$user['id']);
    if ($isGroupRoom) $mentionMembers=chat_mention_members($selectedId,(int)$user['id']);
}
// Manual WhatsApp share: private chats open straight to the other person's number (adds 91 to 10-digit numbers).
$waPhone=$selected?chat_whatsapp_phone($selectedId,(int)$user['id'],$isGroupRoom):'';
$waBase='https://wa.me/'.$waPhone;
$roomSub=$roomProfile?array_filter([$roomProfile['department_name'],$roomProfile['designation']?:role_label($roomProfile['role'])]):($selected?[count($members)+1 .' members']:[]);
if ($selected && $selected['conversation_type']==='group' && !$roomState['online']) $roomSub=[]; // presence already shows the member count
page_start('Chat','chat.php'); error_message($error);
?>
<div class="emp-page tc-page">
<header class="emp-header"><div><p class="emp-crumb">Dashboard / Chat</p><h2 class="emp-title"><?= $isClientUser?'Chat with Bhavi':'Team chat' ?></h2><?php if ($isStaff): ?><p class="emp-sub">Chat with employees, with clients, or make a group with both.</p><?php endif; ?></div></header>
<div class="tc-layout<?= $selected?'':' no-room' ?>">
    <aside class="tc-list">
        <div class="tc-list-head"><h3>Chats</h3><button type="button" class="emp-btn emp-btn-dark emp-btn-sm" data-dialog="new-chat-dialog">＋ New chat</button></div>
        <label class="dept-search tc-search"><?= icon('search') ?><span class="sr-only">Search chats</span><input type="search" placeholder="Search people or groups…" data-tc-search></label>
        <?php if (!$isClientUser): ?><div class="tc-tabs<?= $isStaff?' is-four':'' ?>" role="tablist"><button type="button" class="active" data-tc-tab="all">All</button><button type="button" data-tc-tab="staff"><?= $isStaff?'Team':'Private' ?></button><?php if ($isStaff): ?><button type="button" data-tc-tab="client">Clients</button><?php endif; ?><button type="button" data-tc-tab="group">Groups</button></div><?php endif; ?>
        <div class="tc-items chat-list">
            <?php if (!$conversations): ?><p class="muted tc-none"><?= $isClientUser?'Start a chat with the Bhavi team.':'Start a private or group chat to begin.' ?></p><?php endif; ?>
            <?php foreach ($conversations as $conversation): $isGroup=$conversation['conversation_type']==='group'; $active=(int)$conversation['id']===$selectedId; ?>
            <a class="tc-item chat-list-item<?= $active?' active':'' ?><?= !$active&&$conversation['unread']?' has-unread':'' ?>" data-chat-id="<?= (int)$conversation['id'] ?>" data-type="<?= h($conversation['conversation_type']) ?>" data-kind="<?= h($conversation['kind']) ?>" data-name="<?= h(mb_strtolower($conversation['label'].' '.$conversation['other_members'])) ?>" href="chat.php?id=<?= (int)$conversation['id'] ?>">
                <span class="tc-avatar<?= $isGroup?' is-group':'' ?>"><?= $isGroup?icon('people'):h($initials($conversation['label'])) ?><i class="tc-dot" data-tc-dot<?= $conversation['online']?'':' hidden' ?>></i></span>
                <span class="tc-item-text"><strong><?= h($conversation['label']) ?><?php if ($isStaff && $conversation['has_client']): ?> <em class="tc-kind is-client"><?= $conversation['kind']==='group'?'With client':'Client' ?></em><?php endif; ?></strong><small data-tc-preview><?= h($conversation['preview']) ?></small></span>
                <span class="tc-item-meta"><time data-tc-when><?= h($conversation['when']) ?></time><b class="tc-unread" data-tc-unread<?= !$active&&$conversation['unread']?'':' hidden' ?>><?= $conversation['unread']>99?'99+':(int)$conversation['unread'] ?></b></span>
            </a>
            <?php endforeach; ?>
        </div>
    </aside>

    <section class="tc-room" <?= $selected?'data-chat-room data-conversation="'.(int)$selectedId.'"':'' ?>>
        <?php if (!$selected): ?>
            <div class="tc-empty"><span class="tc-empty-icon"><?= icon('chat') ?></span><h3>Your conversation appears here</h3><p class="muted">Choose a chat on the left or start a new one.</p><button type="button" class="emp-btn emp-btn-gold" data-dialog="new-chat-dialog">＋ New chat</button></div>
        <?php else: ?>
            <header class="tc-room-head">
                <a class="tc-back" href="chat.php?list=1" aria-label="Back to chats">‹</a>
                <span class="tc-avatar tc-avatar-lg<?= $selected['conversation_type']==='group'?' is-group':'' ?>"><?= $selected['conversation_type']==='group'?icon('people'):h($initials($roomTitle)) ?></span>
                <div class="tc-room-title"><strong><?= h($roomTitle?:'Chat') ?></strong><small><span class="tc-presence<?= $roomState['online']?' is-online':'' ?>" data-tc-presence><?= h($roomState['presence']) ?></span><?php foreach ($roomSub as $part): ?> · <?= h($part) ?><?php endforeach; ?></small></div>
                <label class="tc-msg-search" data-tc-msg-search-wrap hidden><span class="sr-only">Search messages</span><input type="search" placeholder="Search in chat…" data-tc-msg-search></label>
                <?php if ($isStaff && zoom_connected()): ?><form method="post" class="tc-zoom-form" data-confirm="Start a Zoom meeting now and post the join link in this chat?"><?= csrf_field() ?><input type="hidden" name="action" value="start_zoom"><input type="hidden" name="conversation_id" value="<?= (int)$selectedId ?>"><button type="submit" class="tc-head-btn tc-zoom-btn" title="Start a Zoom meeting" aria-label="Start a Zoom meeting"><?= icon('video') ?></button></form><?php endif; ?>
                <button type="button" class="tc-head-btn" data-tc-msg-search-toggle title="Search messages" aria-label="Search messages"><?= icon('search') ?></button>
                <button type="button" class="tc-head-btn" data-tc-info-toggle title="Chat details" aria-label="Chat details"><?= icon('kebab') ?></button>
            </header>
            <div class="tc-messages chat-messages" id="chat-messages" aria-live="polite">
                <?php $lastDay=''; foreach ($messages as $message): $day=date('Y-m-d',strtotime($message['created_at'])); if ($day!==$lastDay): $lastDay=$day; ?><div class="tc-day" data-day="<?= h($day) ?>"><span><?= h($dayLabel($message['created_at'])) ?></span></div><?php endif; ?>
                <?= chat_message_html($message,$filesByMessage[(int)$message['id']]??[],$reactionsByMessage[(int)$message['id']]??[],(int)$user['id'],$isGroupRoom,$waBase,$roomState['read_upto']) ?>
                <?php endforeach; ?>
                <?php if (!$messages): ?><p class="tc-first muted">No messages yet — say hello 👋</p><?php endif; ?>
                <span id="chat-latest"></span>
            </div>
            <form method="post" enctype="multipart/form-data" class="tc-compose" data-chat-compose>
                <?= csrf_field() ?><input type="hidden" name="action" value="send_message"><input type="hidden" name="conversation_id" value="<?= (int)$selectedId ?>"><input type="hidden" name="reply_to_message_id" value="">
                <div class="tc-compose-context tc-quote" data-tc-context hidden>
                    <div><strong data-tc-context-title></strong><span data-tc-context-text></span></div>
                    <button type="button" class="tc-tool" data-tc-context-cancel aria-label="Cancel reply or edit">×</button>
                </div>
                <div class="tc-voice-draft" data-tc-voice-draft hidden>
                    <span data-tc-voice-time></span>
                    <audio controls aria-label="Preview voice note" hidden></audio>
                    <button type="button" class="tc-tool" data-tc-voice-stop>Stop</button>
                    <button type="button" class="tc-tool" data-tc-voice-discard>Discard</button>
                </div>
                <div class="tc-compose-row">
                    <input id="chat-files" name="files[]" type="file" multiple hidden>
                    <div class="tc-compose-tools">
                        <label class="tc-tool tc-attach" for="chat-files" title="Attach files" aria-label="Attach files"><?= icon('paperclip') ?></label>
                        <button type="button" class="tc-tool" data-tc-emoji aria-expanded="false" aria-controls="chat-emojis" title="Add emoji" aria-label="Add emoji" hidden><?= icon('smile') ?></button>
                        <?php if ($isGroupRoom): ?><button type="button" class="tc-tool" data-tc-mention aria-expanded="false" aria-controls="chat-mentions" title="Mention group member" aria-label="Mention group member" hidden>@</button><?php endif; ?>
                        <button type="button" class="tc-tool" data-tc-voice title="Record voice note" aria-label="Record voice note" hidden><?= icon('mic') ?></button>
                    </div>
                    <div class="tc-compose-popover tc-emoji-picker" id="chat-emojis" aria-label="Choose an emoji" hidden></div>
                    <?php if ($isGroupRoom): ?><div class="tc-compose-popover tc-mention-picker" id="chat-mentions" aria-label="Group members" hidden></div><?php endif; ?>
                    <label class="sr-only" for="chat-body">Message</label><textarea id="chat-body" name="body" rows="1" maxlength="5000" placeholder="Write a message…"></textarea>
                    <button class="tc-send" type="submit" aria-label="Send"><?= icon('send') ?></button>
                </div>
                <div class="tc-compose-foot"><small class="tc-hint">Enter to send · Up to 5 GB per message</small><small id="chat-file-names"></small><progress id="chat-upload-progress" max="100" value="0" hidden></progress><small id="chat-upload-status" role="status"></small></div>
            </form>
        <?php endif; ?>
    </section>

    <?php if ($selected): ?>
    <aside class="tc-info" data-tc-info>
        <button type="button" class="tc-info-close" data-tc-info-toggle aria-label="Close details">×</button>
        <?php if ($roomProfile): ?>
            <span class="tc-avatar tc-avatar-xl"><?= h($initials($roomProfile['full_name'])) ?></span>
            <h3 class="tc-info-name"><?= h($roomProfile['full_name']) ?></h3>
            <p class="tc-info-sub"><?= h(implode(' · ',array_filter([$roomProfile['role']==='client'?'Client':($roomProfile['designation']?:role_label($roomProfile['role'])),$roomProfile['department_name'],($roomProfile['deleted_at'] || str_starts_with((string)$roomProfile['username'],'!deleted'))?'Former employee':'@'.$roomProfile['username']]))) ?></p>
        <?php else: ?>
            <span class="tc-avatar tc-avatar-xl is-group"><?= icon('people') ?></span>
            <h3 class="tc-info-name"><?= h($roomTitle) ?></h3>
            <p class="tc-info-sub">Group · <?= count($members)+1 ?> members</p>
        <?php endif; ?>
        <button type="button" class="tc-action tc-delete-chat" data-dialog="delete-chat-dialog" aria-haspopup="dialog"><?= icon('delete') ?> Delete chat</button>
        <?php if ($roomProfile): ?>
            <?php if ($isStaff && $roomProfile['role']==='client' && $roomProfile['client_id']): ?>
                <p class="tc-info-label">Quick actions</p>
                <a class="tc-action" href="client-profile.php?id=<?= (int)$roomProfile['client_id'] ?>">View client profile</a>
                <a class="tc-action" href="client-monthly-meeting.php?client=<?= (int)$roomProfile['client_id'] ?>">Monthly meeting</a>
            <?php endif; ?>
            <?php if ($isStaff && $roomProfile['role']==='employee'): ?>
                <p class="tc-info-label">Quick actions</p>
                <a class="tc-action" href="manager-assign-work.php">+ Assign a task</a>
                <a class="tc-action" href="manager-assigned-status.php?employee=<?= (int)$roomProfile['id'] ?>">View their tasks</a>
            <?php endif; ?>
        <?php else: ?>
            <p class="tc-info-label">Members</p>
            <div class="tc-members"><span class="tc-member"><span class="tc-avatar tc-avatar-xs"><?= h($initials($user['full_name'])) ?></span><?= h($user['full_name']) ?> <small>(you)</small></span><?php $canManageGroup=$isStaff || (int)($selected['created_by']??0)===(int)$user['id']; foreach ($members as $member): ?><span class="tc-member"><span class="tc-avatar tc-avatar-xs"><?= h($initials($member['full_name'])) ?></span><span class="tc-member-name"><?= h($member['full_name']) ?><?php if ($member['role']==='client'): ?> <em class="tc-kind is-client">Client</em><?php endif; ?></span><?php if ($canManageGroup): ?><form method="post" class="tc-remove-member" onsubmit="return confirm('Remove <?= h(addslashes($member['full_name'])) ?> from this group? They will no longer see its messages.')"><?= csrf_field() ?><input type="hidden" name="action" value="remove_member"><input type="hidden" name="conversation_id" value="<?= (int)$selectedId ?>"><input type="hidden" name="user_id" value="<?= (int)$member['id'] ?>"><button type="submit" title="Remove from group" aria-label="Remove <?= h($member['full_name']) ?> from group">×</button></form><?php endif; ?></span><?php endforeach; ?></div>
            <?php $memberIds=array_map(static fn($m)=>(int)$m['id'],$members); $addable=$isClientUser?[]:array_values(array_filter($people,static fn($p)=>!in_array((int)$p['id'],$memberIds,true))); if ($addable): ?><button type="button" class="tc-add-members" data-dialog="add-members-dialog"><?= icon('plus') ?> Add people to group</button><?php endif; ?>
        <?php endif; ?>
        <p class="tc-info-label">Shared files</p>
        <div class="tc-nofiles" data-tc-nofiles<?= $sharedFiles?' hidden':'' ?>>No files shared yet</div>
        <div class="tc-shared" data-tc-shared><?php foreach ($sharedFiles as $file): ?><a data-message="<?= (int)$file['message_id'] ?>" href="download-chat-attachment.php?id=<?= (int)$file['id'] ?>"><?= icon('document') ?><span><?= h($file['original_file_name']) ?></span><small><?= h(chat_file_size_label((int)$file['file_size_bytes'])) ?></small></a><?php endforeach; ?></div>
    </aside>
    <?php endif; ?>
</div>
</div>

<?php if ($selected): ?>
<dialog id="chat-mic-dialog" class="detail-dialog tc-dialog" aria-labelledby="chat-mic-title" aria-describedby="chat-mic-message">
    <div class="dialog-heading"><h2 id="chat-mic-title">Record a voice note</h2><button type="button" data-close-dialog aria-label="Close">×</button></div>
    <p id="chat-mic-message" role="status"></p>
    <div class="tc-mic-actions">
        <div data-tc-mic-access hidden><microphone></microphone></div>
        <a class="button" data-tc-open-chat href="chat.php?id=<?= (int)$selectedId ?>" target="_blank" rel="noopener" hidden>Open chat in a new tab</a>
        <button type="button" class="button" data-tc-mic-retry>Try again</button>
        <button type="button" class="button secondary" data-tc-choose-recording>Choose recording</button>
        <input type="file" data-tc-recording accept=".webm,.m4a,.ogg,audio/webm,audio/mp4,audio/ogg" hidden>
    </div>
    <small>Choose a WebM, M4A or Ogg recording up to 10 MB.</small>
</dialog>
<dialog id="delete-chat-dialog" class="detail-dialog tc-dialog" aria-labelledby="delete-chat-title" aria-describedby="delete-chat-description">
    <div class="dialog-heading"><h2 id="delete-chat-title">Delete chat?</h2><button type="button" data-close-dialog aria-label="Close">×</button></div>
    <p id="delete-chat-description">Your history with <strong><?= h($roomTitle?:'this chat') ?></strong>, including all messages, files and voice notes, will be removed from your account. <?= $isGroupRoom?'You’ll stay in the group. Other members keep their history.':'The other person keeps their history.' ?> You can’t undo this.</p>
    <form method="post" class="tc-delete-actions">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_conversation"><input type="hidden" name="conversation_id" value="<?= (int)$selectedId ?>">
        <button type="button" class="button" data-close-dialog autofocus>Cancel</button>
        <button type="submit" class="button danger" name="confirm_delete" value="me">Delete for me</button>
    </form>
</dialog>
<?php endif; ?>

<?php if ($selected && $selected['conversation_type']==='group' && !empty($addable)): ?>
<dialog id="add-members-dialog" class="detail-dialog tc-dialog">
    <div class="dialog-heading"><h2>Add people to <?= h($roomTitle) ?></h2><button type="button" data-close-dialog aria-label="Close">×</button></div>
    <form method="post" class="tc-new-form" data-add-members-form><?= csrf_field() ?><input type="hidden" name="action" value="add_members"><input type="hidden" name="conversation_id" value="<?= (int)$selectedId ?>">
        <label class="dept-search"><?= icon('search') ?><span class="sr-only">Search people</span><input type="search" placeholder="Search people…" data-add-search></label>
        <div class="tc-people-bar"><p class="help">Choose one or more people. They will see new messages from now on.</p><button type="button" class="tc-select-all" data-add-all>Select all</button></div>
        <div class="tc-people">
            <?php foreach ($addable as $person): ?><label class="tc-person" data-name="<?= h(mb_strtolower($person['full_name'].' '.$person['department_name'])) ?>"><input type="checkbox" name="user_ids[]" value="<?= (int)$person['id'] ?>"><span class="tc-avatar tc-avatar-sm"><?= h($initials($person['full_name'])) ?></span><span class="tc-person-text"><strong><?= h($person['full_name']) ?></strong><small><?= h($person['role']==='client'?'Client':($person['department_name'] ?: role_label($person['role']))) ?></small></span></label><?php endforeach; ?>
        </div>
        <button class="emp-btn emp-btn-gold" type="submit" data-add-submit disabled>Add to group</button>
    </form>
</dialog>
<script>
(() => {
    const form = document.querySelector('[data-add-members-form]'); if (!form) return;
    const boxes = form.querySelectorAll('input[type=checkbox]'), submit = form.querySelector('[data-add-submit]');
    const count = () => { const n = Array.from(boxes).filter(b => b.checked).length; submit.disabled = n === 0; submit.textContent = n ? 'Add ' + n + (n === 1 ? ' person' : ' people') + ' to group' : 'Add to group'; };
    boxes.forEach(b => b.addEventListener('change', count));
    form.querySelector('[data-add-all]').addEventListener('click', () => { const visible = Array.from(boxes).filter(b => !b.closest('.tc-person').hidden); const all = visible.every(b => b.checked); visible.forEach(b => { b.checked = !all; }); count(); });
    form.querySelector('[data-add-search]').addEventListener('input', e => { const q = e.target.value.trim().toLowerCase(); form.querySelectorAll('.tc-person').forEach(p => { p.hidden = q !== '' && !p.dataset.name.includes(q); }); });
})();
</script>
<?php endif; ?>
<dialog id="new-chat-dialog" class="detail-dialog tc-dialog">
    <div class="dialog-heading"><h2>New chat</h2><button type="button" data-close-dialog aria-label="Close">×</button></div>
    <form method="post" class="tc-new-form chat-start-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_conversation">
        <?php if ($isClientUser): ?><input type="hidden" name="chat_kind" value="employee"><p class="help">Choose who you want to chat with at Bhavi.</p>
        <?php else: ?><div class="cl-segment tc-type<?= $isStaff&&$hasClients?' is-three':'' ?>"><label><input type="radio" name="chat_kind" value="employee" checked><span><?= $isStaff?'Employee chat':'Private chat' ?></span></label><?php if ($isStaff && $hasClients): ?><label><input type="radio" name="chat_kind" value="client"><span>Client chat</span></label><?php endif; ?><label><input type="radio" name="chat_kind" value="group"><span><?= $isStaff&&$hasClients?'Group (employees + clients)':'Group chat' ?></span></label></div><?php endif; ?>
        <label id="chat-title-field" hidden>Group name (optional)<input id="chat-title" name="title" maxlength="120" placeholder="e.g. Design team"></label>
        <label class="dept-search"><?= icon('search') ?><span class="sr-only">Search people</span><input type="search" placeholder="Search people…" data-tc-people-search></label>
        <div class="tc-people-bar"><p class="help" id="chat-people-help">Private chat: choose one person.</p><button type="button" class="tc-select-all" data-tc-select-all<?= in_array('employee',array_column($people,'role'),true)?'':' hidden' ?>>Select all employees</button></div>
        <div class="tc-people" data-tc-people>
            <?php foreach ($people as $person): ?><label class="tc-person" data-role="<?= h($person['role']) ?>" data-name="<?= h(mb_strtolower($person['full_name'].' '.$person['department_name'].($person['role']==='client'?' client':''))) ?>"<?= $person['role']==='client'?' hidden':'' ?>><input type="radio" name="user_ids[]" value="<?= (int)$person['id'] ?>" data-tc-person><span class="tc-avatar tc-avatar-sm<?= $person['role']==='client'?' is-client':'' ?>"><?= h($initials($person['full_name'])) ?></span><span><strong><?= h($person['full_name']) ?></strong><small><?= h($person['role']==='client'?'Client':role_label($person['role'])) ?><?= $person['department_name']?' · '.h($person['department_name']):'' ?></small></span></label><?php endforeach; ?>
        </div>
        <button class="emp-btn emp-btn-gold" type="submit">Start chat</button>
    </form>
</dialog>
<script type="module">
import { initChatComposer } from './assets/js/chat-composer.js?v=<?= filemtime(__DIR__.'/assets/js/chat-composer.js') ?>';

(() => {
    const selectedId=<?= (int)$selectedId ?>, waBase=<?= json_encode($waBase ?? 'https://wa.me/',JSON_HEX_TAG|JSON_HEX_AMP) ?>, waPhone=<?= json_encode($waPhone ?? '',JSON_HEX_TAG|JSON_HEX_AMP) ?>;
    // WhatsApp: phones open the app via wa.me. On a computer each message has two links:
    // "WhatsApp Web" (one reused Chrome tab) and "App" (WhatsApp Desktop) - use whichever is logged in.
    const isMobile=/Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
    if(isMobile){document.documentElement.classList.add('tc-is-mobile');document.querySelectorAll('.tc-wa[data-mode=web]').forEach(a=>{a.textContent='WhatsApp';});}
    const waQuery=text=>(waPhone?'phone='+waPhone+'&':'')+'text='+encodeURIComponent(text);
    let waTab=null;
    const openWhatsApp=(text,mode)=>{
        if(isMobile){window.location.href=waBase+'?text='+encodeURIComponent(text);return;}
        if(mode==='app'){window.location.href='whatsapp://send?'+waQuery(text);return;}
        const url='https://web.whatsapp.com/send?'+waQuery(text);
        if(waTab&&!waTab.closed){waTab.location.href=url;waTab.focus();return;}
        waTab=window.open(url,'bhavi_whatsapp');
        if(!waTab)waToast('Browser blocked the WhatsApp tab. Click WhatsApp Web again.');
    };
    // Media: WhatsApp links cannot carry files. On a computer the first image is copied to the clipboard
    // (paste it in WhatsApp with Ctrl+V) and other files are downloaded (attach them with 📎); then WhatsApp opens.
    // On phones the share sheet sends the files straight to WhatsApp.
    const waToast=msg=>{let t=document.querySelector('.tc-wa-toast');if(!t){t=document.createElement('div');t.className='tc-wa-toast';t.setAttribute('role','status');document.body.append(t);}t.textContent=msg;t.hidden=false;clearTimeout(t._h);t._h=setTimeout(()=>{t.hidden=true;},9000);};
    const fileUrl=f=>`download-chat-attachment.php?id=${f.id}`;
    const downloadFile=f=>{const a=document.createElement('a');a.href=fileUrl(f);a.download=f.name;document.body.append(a);a.click();a.remove();};
    const fetchFile=async f=>{const r=await fetch(fileUrl(f),{credentials:'same-origin'});if(!r.ok)throw new Error('download');return new File([await r.blob()],f.name,{type:f.mime||'application/octet-stream'});};
    const toPng=blob=>new Promise((resolve,reject)=>{const img=new Image(),url=URL.createObjectURL(blob);img.onload=()=>{const c=document.createElement('canvas');c.width=img.naturalWidth;c.height=img.naturalHeight;c.getContext('2d').drawImage(img,0,0);URL.revokeObjectURL(url);c.toBlob(b=>b?resolve(b):reject(new Error('png')),'image/png');};img.onerror=()=>{URL.revokeObjectURL(url);reject(new Error('img'));};img.src=url;});
    async function sendMediaToWhatsApp(link,text,files,mode){
        const label=link.textContent;link.textContent='Preparing…';
        try{
            if(isMobile){
                try{const shared=await Promise.all(files.map(fetchFile));const data={files:shared};if(text)data.text=text;if(navigator.canShare&&navigator.canShare(data)){await navigator.share(data);return;}}catch(err){if(err&&err.name==='AbortError')return;}
                files.forEach(downloadFile);waToast('File downloaded. In WhatsApp tap 📎 and attach it.');openWhatsApp(text,mode);return;
            }
            const image=files.find(f=>/^image\/(png|jpe?g|gif|webp|bmp)$/i.test(f.mime||''));
            let copied=false;
            if(image&&navigator.clipboard&&window.ClipboardItem){try{const png=await toPng(await fetchFile(image));await navigator.clipboard.write([new ClipboardItem({'image/png':png})]);copied=true;}catch(_){}}
            const rest=files.filter(f=>!(copied&&f===image));
            rest.forEach(downloadFile);
            waToast(copied?(rest.length?'Image copied: in WhatsApp press Ctrl+V. Other files downloaded: attach them with 📎.':'Image copied: in WhatsApp press Ctrl+V, then Send.'):'File downloaded: in WhatsApp click 📎 and attach it, then Send.');
            openWhatsApp(text,mode);
        }finally{link.textContent=label;}
    }
    document.addEventListener('click',e=>{
        const link=e.target.closest('.tc-wa');if(!link)return;e.preventDefault();
        let files=[];try{files=JSON.parse(link.dataset.files||'[]');}catch(_){}
        const text=link.dataset.text||'',mode=link.dataset.mode||'web';
        if(files.length)sendMediaToWhatsApp(link,text,files,mode);else openWhatsApp(text,mode);
    });
    const icons=<?= json_encode(['people'=>icon('people'),'document'=>icon('document')],JSON_HEX_TAG|JSON_HEX_AMP) ?>;
    const initials=n=>(n||'').trim().split(/\s+/).slice(0,2).map(p=>p.charAt(0).toUpperCase()).join('')||'?';
    const el=(tag,cls,text)=>{const e=document.createElement(tag);if(cls)e.className=cls;if(text!==undefined)e.textContent=text;return e;};
    const pad=n=>String(n).padStart(2,'0');
    const localKey=d=>`${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`;
    const dayLabel=key=>{const today=new Date(),y=new Date();y.setDate(y.getDate()-1);if(key===localKey(today))return'Today';if(key===localKey(y))return'Yesterday';const [yr,mo,da]=key.split('-').map(Number),d=new Date(yr,mo-1,da);return `${d.toLocaleDateString('en-GB',{weekday:'long'})}, ${da} ${d.toLocaleDateString('en-GB',{month:'short'})} ${yr}`;};

    // New chat dialog: private = one person (radio), group = many (checkbox)
    const dialog=document.getElementById('new-chat-dialog');
    if(dialog){
        const titleField=document.getElementById('chat-title-field'),help=document.getElementById('chat-people-help');
        const selectAll=dialog.querySelector('[data-tc-select-all]');
        const employeeInputs=()=>Array.from(dialog.querySelectorAll('.tc-person[data-role="employee"] [data-tc-person]'));
        const kind=()=>{const k=dialog.querySelector('[name=chat_kind]:checked')||dialog.querySelector('[name=chat_kind]');return k?k.value:'employee';};
        const isGroup=()=>kind()==='group';
        // Employee chat: the team · Client chat: clients · Group: everyone.
        const applySearch=()=>{const q=(dialog.querySelector('[data-tc-people-search]').value||'').trim().toLowerCase();dialog.querySelectorAll('.tc-person').forEach(p=>{p.hidden=p.dataset.kindHidden==='1'||(q!==''&&!p.dataset.name.includes(q));});};
        const showPeople=()=>{const k=kind();dialog.querySelectorAll('.tc-person').forEach(p=>{const isClient=p.dataset.role==='client';p.dataset.kindHidden=(k==='employee'&&isClient)||(k==='client'&&!isClient)?'1':'';});applySearch();};
        const updateCount=()=>{
            const picked=dialog.querySelectorAll('[data-tc-person]:checked').length,emps=employeeInputs();
            const allPicked=isGroup()&&emps.length>0&&emps.every(i=>i.checked);
            if(selectAll)selectAll.textContent=allPicked?'Clear all employees':'Select all employees';
            help.textContent=isGroup()?(picked?`${picked} selected for this group.`:'Select employees and clients for this group.'):(kind()==='client'?'Client chat: choose one client.':'Private chat: choose one person.');
        };
        dialog.querySelectorAll('[name=chat_kind]').forEach(r=>r.addEventListener('change',()=>{const group=isGroup();titleField.hidden=!group;dialog.querySelectorAll('[data-tc-person]').forEach(i=>{i.type=group?'checkbox':'radio';i.checked=false;});if(selectAll)selectAll.hidden=kind()==='client'||!employeeInputs().length;showPeople();updateCount();}));
        showPeople();
        dialog.querySelector('[data-tc-people]').addEventListener('change',updateCount);
        // "Select all employees" switches to a group chat and ticks every active employee (click again to clear).
        selectAll?.addEventListener('click',()=>{
            if(!isGroup()){const groupRadio=dialog.querySelector('[name=chat_kind][value=group]');groupRadio.checked=true;groupRadio.dispatchEvent(new Event('change'));}
            const emps=employeeInputs(),check=!emps.every(i=>i.checked);
            emps.forEach(i=>{i.checked=check;});
            updateCount();
        });
        dialog.querySelector('[data-tc-people-search]').addEventListener('input',applySearch);
        dialog.querySelector('form').addEventListener('submit',e=>{if(!dialog.querySelector('[data-tc-person]:checked')){e.preventDefault();help.textContent='Choose at least one person to start the chat.';}});
    }

    // Chat list: search + tabs + live refresh (preview, time, unread badge, online dot, order)
    let tab='all';
    const list=document.querySelector('.tc-items'),search=document.querySelector('[data-tc-search]');
    const filterList=()=>{const q=(search?.value||'').trim().toLowerCase();document.querySelectorAll('.tc-item').forEach(i=>{i.hidden=(tab!=='all'&&(i.dataset.kind||i.dataset.type)!==tab)||(q!==''&&!(i.dataset.name||'').includes(q));});};
    search?.addEventListener('input',filterList);
    document.querySelectorAll('[data-tc-tab]').forEach(b=>b.addEventListener('click',()=>{tab=b.dataset.tcTab;document.querySelectorAll('[data-tc-tab]').forEach(x=>x.classList.toggle('active',x===b));filterList();}));
    const buildItem=c=>{
        const group=c.conversation_type==='group',link=el('a','tc-item chat-list-item');
        link.dataset.chatId=c.id;link.dataset.type=c.conversation_type;link.dataset.kind=c.kind||'';link.dataset.name=`${c.label} ${c.other_members||''}`.toLowerCase();link.href=`chat.php?id=${c.id}`;
        const av=el('span','tc-avatar'+(group?' is-group':''));if(group)av.innerHTML=icons.people;else av.textContent=initials(c.label);
        const dot=el('i','tc-dot');dot.dataset.tcDot='';dot.hidden=true;av.append(dot);
        const text=el('span','tc-item-text'),preview=el('small');preview.dataset.tcPreview='';text.append(el('strong','',c.label),preview);
        const meta=el('span','tc-item-meta'),when=el('time');when.dataset.tcWhen='';const badge=el('b','tc-unread');badge.dataset.tcUnread='';badge.hidden=true;meta.append(when,badge);
        link.append(av,text,meta);return link;
    };
    async function refreshConversations(){
        if(!list)return;
        try{
            const response=await fetch('chat.php?conversations=1',{credentials:'same-origin',cache:'no-store'});if(!response.ok)return;
            const payload=await response.json();
            const visibleIds=new Set(payload.conversations.map(c=>String(c.id)));
            list.querySelectorAll('.tc-item').forEach(item=>{if(!visibleIds.has(item.dataset.chatId))item.remove();});
            payload.conversations.forEach((c,index)=>{
                let item=list.querySelector(`[data-chat-id="${c.id}"]`);if(!item)item=buildItem(c);
                const active=Number(c.id)===selectedId,unread=active?0:Number(c.unread)||0;
                item.querySelector('[data-tc-preview]').textContent=c.preview;
                item.querySelector('[data-tc-when]').textContent=c.when||'';
                const badge=item.querySelector('[data-tc-unread]');badge.hidden=!unread;badge.textContent=unread>99?'99+':unread;
                item.classList.toggle('active',active);
                item.classList.toggle('has-unread',unread>0);
                item.querySelector('[data-tc-dot]').hidden=!c.online;
                const items=list.querySelectorAll('.tc-item');if(items[index]!==item)list.insertBefore(item,items[index]||null);
            });
            if(payload.conversations.length)list.querySelector('.tc-none')?.remove();
            else if(!list.querySelector('.tc-none'))list.append(el('p','muted tc-none','Start a new chat to begin.'));
            filterList();
        }catch(_){}
    }
    window.setInterval(refreshConversations,5000);

    // Details panel toggle (mobile/tablet) + message search
    document.querySelectorAll('[data-tc-info-toggle]').forEach(b=>b.addEventListener('click',()=>document.querySelector('.tc-layout')?.classList.toggle('show-info')));
    const msgSearchWrap=document.querySelector('[data-tc-msg-search-wrap]'),msgSearch=document.querySelector('[data-tc-msg-search]');
    document.querySelector('[data-tc-msg-search-toggle]')?.addEventListener('click',()=>{msgSearchWrap.hidden=!msgSearchWrap.hidden;if(!msgSearchWrap.hidden)msgSearch.focus();else{msgSearch.value='';msgSearch.dispatchEvent(new Event('input'));}});
    msgSearch?.addEventListener('input',()=>{const q=msgSearch.value.trim().toLowerCase();document.querySelectorAll('.tc-msg').forEach(m=>{m.classList.toggle('is-dim',q!==''&&!m.textContent.toLowerCase().includes(q));});});

    const room=document.querySelector('[data-chat-room]'),box=document.getElementById('chat-messages');
    if(!room||!box)return;
    const form=document.querySelector('[data-chat-compose]');
    const chatUrl='chat.php?id='+selectedId;
    const clearedThrough=<?= json_encode($selected['through_message_id']??null) ?>;
    const latest=document.getElementById('chat-latest'),presence=document.querySelector('[data-tc-presence]');
    const shared=document.querySelector('[data-tc-shared]'),noShared=document.querySelector('[data-tc-nofiles]');
    const reactionOptions=<?= json_encode(CHAT_REACTIONS,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG) ?>;
    const pendingReactions=new Set();
    let reactionPicker=null;
    let lastId=Math.max(0,...Array.from(box.querySelectorAll('[data-message-id]'),item=>Number(item.dataset.messageId)||0));
    let lastDay=Array.from(box.querySelectorAll('.tc-day')).pop()?.dataset.day||'';
    let revision=<?= (int)($selected['message_revision']??0) ?>;
    const findMessage=id=>document.getElementById('chat-message-'+id);
    const nearBottom=()=>box.scrollHeight-box.scrollTop-box.clientHeight<120;
    const filterMessage=item=>{
        const q=(msgSearch?.value||'').trim().toLowerCase();
        item.classList.toggle('is-dim',q!==''&&!item.textContent.toLowerCase().includes(q));
    };
    const applyReceipts=readUpto=>box.querySelectorAll('.tc-msg.own [data-tc-status]').forEach(status=>{
        const seen=Number(status.closest('[data-message-id]').dataset.messageId)<=readUpto;
        status.textContent=seen?'Seen':'Sent';
        status.classList.toggle('is-seen',seen);
    });
    function refreshSharedFiles(message){
        if(!shared)return;
        if(Number(message.is_deleted)){
            shared.querySelectorAll('[data-message="'+message.id+'"]').forEach(link=>link.remove());
        }else{
            for(const file of message.files){
                const url='download-chat-attachment.php?id='+file.id;
                if(shared.querySelector('[href="'+url+'"]'))continue;
                const link=el('a');
                link.href=url;
                link.dataset.message=message.id;
                link.innerHTML=icons.document;
                link.append(el('span','',file.original_file_name),el('small','',file.size_label));
                shared.prepend(link);
            }
            while(shared.childElementCount>12)shared.lastElementChild.remove();
        }
        if(noShared)noShared.hidden=shared.childElementCount>0;
    }
    function renderMessage(message,updating=false){
        const existing=findMessage(message.id);
        if(existing && Number(existing.dataset.revision)>=Number(message.change_revision))return;
        const template=document.createElement('template');
        template.innerHTML=message.html.trim();
        const item=template.content.firstElementChild;
        if(isMobile)item.querySelectorAll('.tc-wa[data-mode=web]').forEach(link=>{link.textContent='WhatsApp';});
        let displayed=item;
        if(existing && !item.dataset.deleted){
            // Edits can change text and actions while a voice note is playing.
            const oldBubble=existing.querySelector('.tc-bubble'),newBubble=item.querySelector('.tc-bubble');
            if(oldBubble && newBubble){if(oldBubble.innerHTML!==newBubble.innerHTML)oldBubble.replaceWith(newBubble);}
            else if(oldBubble)oldBubble.remove();
            else if(newBubble){
                const body=existing.querySelector('.tc-msg-body');
                body.insertBefore(newBubble,body.querySelector('[data-tc-attachment], .tc-reactions'));
            }
            const oldReactions=existing.querySelector('.tc-reactions'),newReactions=item.querySelector('.tc-reactions');
            if(oldReactions.innerHTML!==newReactions.innerHTML)oldReactions.replaceWith(newReactions);
            const oldMeta=existing.querySelector('.tc-meta'),newMeta=item.querySelector('.tc-meta');
            if(reactionPicker && existing.contains(reactionPicker))newMeta.querySelector('[data-tc-react]').setAttribute('aria-expanded','true');
            if(oldMeta.innerHTML!==newMeta.innerHTML)oldMeta.replaceWith(newMeta);
            existing.dataset.revision=item.dataset.revision;
            existing.dataset.excerpt=item.dataset.excerpt;
            displayed=existing;
        }else if(existing){
            if(reactionPicker && existing.contains(reactionPicker))closeReactionPicker();
            existing.replaceWith(item);
        }else if(!updating){
            box.querySelector('.tc-first')?.remove();
            if(message.day!==lastDay){
                lastDay=message.day;
                const separator=el('div','tc-day');
                separator.dataset.day=message.day;
                separator.append(el('span','',dayLabel(message.day)));
                box.insertBefore(separator,latest);
            }
            box.insertBefore(item,latest);
            lastId=Math.max(lastId,Number(message.id));
        }
        filterMessage(displayed);
        if(updating){
            box.querySelectorAll('[data-tc-quote="'+message.id+'"] span').forEach(quote=>{quote.textContent=item.dataset.excerpt;});
            composer.updateReply(item);
        }
        if(!updating||item.dataset.deleted)refreshSharedFiles(message);
    }
    function jumpToMessage(item){
        item.scrollIntoView({block:'center'});
        box.querySelector('.is-highlighted')?.classList.remove('is-highlighted');
        item.classList.add('is-highlighted');
    }
    function closeReactionPicker(){
        if(!reactionPicker)return;
        reactionPicker.closest('[data-message-id]').querySelector('[data-tc-react]').setAttribute('aria-expanded','false');
        reactionPicker.remove();
        reactionPicker=null;
    }
    function openReactionPicker(button){
        const sameMessage=reactionPicker && button.closest('[data-message-id]').contains(reactionPicker);
        closeReactionPicker();
        if(sameMessage)return;
        const picker=el('div','tc-reaction-picker');
        picker.setAttribute('aria-label','Choose a reaction');
        for(const [emoji,label] of Object.entries(reactionOptions)){
            const option=el('button','tc-reaction',emoji);
            option.type='button';
            option.dataset.tcReaction=emoji;
            option.title=label;
            option.setAttribute('aria-label',label);
            picker.append(option);
        }
        button.closest('.tc-msg-body').append(picker);
        button.setAttribute('aria-expanded','true');
        reactionPicker=picker;
        if(document.activeElement===button)picker.firstElementChild.focus();
    }
    async function saveReaction(button){
        const item=button.closest('[data-message-id]'),id=item.dataset.messageId;
        if(pendingReactions.has(id))return;
        const emoji=button.dataset.tcReaction;
        const selected=item.querySelector('.tc-reactions [aria-pressed=true]')?.dataset.tcReaction;
        const data=new FormData();
        data.append('csrf',form.elements.csrf.value);
        data.append('action','react_to_message');
        data.append('conversation_id',String(selectedId));
        data.append('message_id',id);
        data.append('emoji',emoji===selected?'':emoji);
        data.append('ajax','1');
        pendingReactions.add(id);
        closeReactionPicker();
        try{
            const response=await fetch(chatUrl,{method:'POST',body:data,credentials:'same-origin'});
            const payload=await response.json().catch(()=>({}));
            if(!response.ok||!payload.ok)throw new Error(payload.error||'The reaction could not be saved.');
            refresh(false);
        }catch(error){
            composer.showError(error.message);
        }finally{
            pendingReactions.delete(id);
        }
    }
    document.addEventListener('pointerdown',event=>{
        if(!event.target.closest('[data-tc-react],.tc-reaction-picker'))closeReactionPicker();
    });
    box.addEventListener('keydown',event=>{
        if(event.key==='Escape' && reactionPicker){
            const trigger=reactionPicker.closest('[data-message-id]').querySelector('[data-tc-react]');
            closeReactionPicker();
            trigger.focus();
        }
    });
    box.addEventListener('click',async event=>{
        const reaction=event.target.closest('[data-tc-reaction]');
        if(reaction){await saveReaction(reaction);return;}
        const reactButton=event.target.closest('[data-tc-react]');
        if(reactButton){openReactionPicker(reactButton);return;}
        const quote=event.target.closest('[data-tc-quote]');
        const target=quote&&findMessage(quote.dataset.tcQuote);
        if(target && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey){
            event.preventDefault();
            jumpToMessage(target);
            return;
        }
        const btn=event.target.closest('[data-tc-delete]');
        if(!btn||!confirm('Delete this message for everyone?'))return;
        const data=new FormData();
        data.append('csrf',form.elements.csrf.value);
        data.append('action','delete_message');
        data.append('message_id',btn.closest('[data-message-id]').dataset.messageId);
        data.append('ajax','1');
        btn.disabled=true;
        try{
            const response=await fetch(chatUrl,{method:'POST',body:data,credentials:'same-origin'});
            const payload=await response.json().catch(()=>({}));
            if(!response.ok||!payload.ok)throw new Error(payload.error||'Message could not be deleted.');
            refresh(false);
            refreshConversations();
        }catch(error){
            alert(error.message);
            btn.disabled=false;
        }
    });
    const composer=initChatComposer(form,box,{
        chatUrl,
        members:<?= json_encode($mentionMembers,JSON_HEX_TAG|JSON_HEX_AMP|JSON_UNESCAPED_UNICODE) ?>,
        onSaved:sent=>{refresh(sent);refreshConversations();}
    });

    let busy=false,queuedScroll=null;
    async function refresh(forceScroll){
        if(busy){queuedScroll=forceScroll||queuedScroll||false;return;}
        busy=true;
        try{
            const stick=forceScroll||nearBottom(),seen=document.visibilityState==='visible'&&document.hasFocus()?1:0;
            const response=await fetch(chatUrl+'&messages=1&after='+lastId+'&revision='+revision+'&seen='+seen,{credentials:'same-origin',cache:'no-store'});
            if(!response.ok)return;
            const payload=await response.json();
            if(payload.through_message_id!==clearedThrough){location.replace('chat.php?list=1');return;}
            payload.messages.forEach(message=>renderMessage(message));
            payload.updates.forEach(message=>renderMessage(message,true));
            revision=payload.revision;
            composer.setMembers(payload.mention_members);
            applyReceipts(Number(payload.read_upto)||0);
            if(presence){
                presence.textContent=payload.presence;
                presence.classList.toggle('is-online',!!payload.online);
            }
            if((payload.messages.length||forceScroll)&&stick)box.scrollTop=box.scrollHeight;
        }catch(_){}finally{
            busy=false;
            if(queuedScroll!==null){
                const scroll=queuedScroll;
                queuedScroll=null;
                refresh(scroll);
            }
        }
    }
    const focused=findMessage(<?= $focusId ?>);
    if(focused)jumpToMessage(focused);
    else box.scrollTop=box.scrollHeight;
    window.setInterval(()=>refresh(false),3000);
    window.addEventListener('focus',()=>refresh(false));
    document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible'){refresh(false);refreshConversations();}});
})();
</script>
<?php page_end(); ?>
