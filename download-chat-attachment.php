<?php
require_once __DIR__.'/includes/bootstrap.php';
$user=require_roles(['admin','manager','employee','client']);
$attachmentId=positive_id($_GET['id']??null);
$attachment=one('SELECT a.*,m.conversation_id FROM chat_attachments a JOIN chat_messages m ON m.id=a.message_id JOIN chat_participants p ON p.conversation_id=m.conversation_id AND p.user_id=? WHERE a.id=? AND m.deleted_at IS NULL',[$user['id'],$attachmentId]);
if (!$attachment) fail(404,'Chat attachment not found.');
$root=realpath(__DIR__.'/storage/chat');
$path=realpath(__DIR__.'/'.$attachment['storage_path']);
$prefix=$root?rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR:'';
if (!$root || !$path || !is_file($path) || !is_readable($path) || strncmp($path,$prefix,strlen($prefix))!==0) fail(404,'Chat attachment is unavailable.');
$filename=basename((string)$attachment['original_file_name']);
$inline=($_GET['play']??'')==='1' && (int)$attachment['is_voice']===1 && in_array($attachment['mime_type'],['audio/webm','audio/ogg','audio/mp4'],true);
session_write_close();
$handle=fopen($path,'rb');
if (!$handle) fail(500,'Unable to open the chat attachment.');
$size=(int)fstat($handle)['size'];
$start=0;
$end=$size-1;
while (ob_get_level()>0) ob_end_clean();
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Type: '.($inline?$attachment['mime_type']:'application/octet-stream'));
header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.preg_replace('/[^A-Za-z0-9._-]/','_',$filename).'"; filename*=UTF-8\'\''.rawurlencode($filename));
if ($inline) {
    header('Accept-Ranges: bytes');
    if (!isset($_SERVER['HTTP_IF_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/D',$_SERVER['HTTP_RANGE']??'',$range) && ($range[1]!=='' || $range[2]!=='')) {
        if ($range[1]==='') $start=max(0,$size-(int)$range[2]);
        else {
            $start=(int)$range[1];
            if ($range[2]!=='') $end=min($end,(int)$range[2]);
        }
        if ($start>$end) {
            http_response_code(416);
            header('Content-Range: bytes */'.$size);
            header('Content-Length: 0');
            fclose($handle);
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
        fseek($handle,$start);
    }
}
$remaining=$end-$start+1;
header('Content-Length: '.$remaining);
if ($_SERVER['REQUEST_METHOD']!=='HEAD') {
    while ($remaining>0 && !feof($handle)) {
        $chunk=fread($handle,min($remaining,1024*1024));
        if ($chunk===false || $chunk==='') break;
        $remaining-=strlen($chunk);
        echo $chunk;
        flush();
    }
}
fclose($handle);
