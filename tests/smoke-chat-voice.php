<?php
declare(strict_types=1);

// Exercise chat upload, download and playback against a disposable database.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__).'/database/install.php';
require dirname(__DIR__).'/includes/database.php';
require dirname(__DIR__).'/includes/chat-messages.php';
$config = require dirname(__DIR__).'/config.php';
$database = 'bhavi_portal_test_'.bin2hex(random_bytes(6));
$pdo = portal_connect($config, false);
$server = null;
$tmp = [];

function check_voice(bool $ok, string $description): void
{
    if (!$ok) throw new RuntimeException($description);
    echo "PASS $description\n";
}

function voice_request(CurlHandle $browser, string $path, ?array $data = null): array
{
    global $base;
    curl_setopt($browser, CURLOPT_URL, $base.'/'.$path);
    if ($data === null) curl_setopt($browser, CURLOPT_HTTPGET, true);
    else curl_setopt($browser, CURLOPT_POSTFIELDS, $data);
    $body = curl_exec($browser);
    if ($body === false) throw new RuntimeException(curl_error($browser));
    if (preg_match('~(?:Warning|Notice|Fatal error|Deprecated)(?:</b>)?:~', $body)) {
        throw new RuntimeException($path.' returned '.substr(strip_tags($body), 0, 600));
    }
    return [curl_getinfo($browser, CURLINFO_RESPONSE_CODE), $body, curl_getinfo($browser, CURLINFO_CONTENT_TYPE)];
}

function voice_login(string $username): array
{
    $browser = curl_init();
    curl_setopt_array($browser, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    [, $page] = voice_request($browser, 'login.php');
    preg_match('/name="csrf" value="([a-f0-9]+)"/', $page, $token);
    [$status] = voice_request($browser, 'authenticate.php', ['username' => $username, 'password' => 'Test-Voice-123', 'csrf' => $token[1]]);
    if ($status !== 303) throw new RuntimeException('Login failed');
    [, $page] = voice_request($browser, 'chat.php');
    if (!preg_match('/name="csrf" value="([a-f0-9]+)"/', $page, $token)) throw new RuntimeException('Chat did not load');
    return [$browser, $token[1]];
}

try {
    portal_install($pdo, $database);
    $hash = password_hash('Test-Voice-123', PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (id,full_name,username,password_hash,role,must_change_password) VALUES
        (1,'Sender','sender',?,'admin',0),(2,'Receiver','receiver',?,'manager',0),(3,'Other','other',?,'manager',0)")->execute([$hash, $hash, $hash]);
    $pdo->exec("INSERT INTO chat_conversations (id,conversation_type,created_by) VALUES (1,'private',1)");
    $pdo->exec('INSERT INTO chat_participants (conversation_id,user_id,added_by) VALUES (1,1,1),(1,2,1)');

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $base = 'http://'.$address;
    $env = getenv();
    foreach ($config as $key => $value) $env['BHAVI_'.strtoupper($key)] = (string)$value;
    $env['BHAVI_APP_ENV'] = 'local';
    $env['BHAVI_DB_NAME'] = $database;
    $log = $tmp[] = tempnam(sys_get_temp_dir(), 'voice-log');
    $php = [PHP_BINARY, '-d', 'upload_tmp_dir='.sys_get_temp_dir()];
    if (getenv('BHAVI_TEST_NO_FILEINFO') === '1') {
        // XAMPP with just the required extensions loaded.
        array_push($php, '-n', '-d', 'extension_dir='.ini_get('extension_dir'), '-d', 'extension=mbstring', '-d', 'extension=pdo_mysql', '-d', 'extension=openssl');
    }
    $server = proc_open([...$php, '-d', 'session.save_path='.sys_get_temp_dir(), '-d', 'upload_max_filesize=32K', '-d', 'post_max_size=64K',
        '-S', $address, '-t', dirname(__DIR__)], [0 => ['pipe','r'], 1 => ['file',$log,'a'], 2 => ['file',$log,'a']], $pipes, dirname(__DIR__), $env);
    for ($i = 0; $i < 50 && !@stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1); $i++) usleep(100000);
    [$sender, $csrf] = voice_login('sender');
    [$receiver, $receiverCsrf] = voice_login('receiver');
    [$other] = voice_login('other');
    $send = ['csrf' => $csrf, 'ajax' => '1', 'action' => 'send_message', 'conversation_id' => '1'];
    $part = $tmp[] = tempnam(sys_get_temp_dir(), 'voice-part');
    $file = new CURLFile($part, 'audio/webm', 'voice-note.webm');
    file_put_contents($part, 'plain text');
    [$status] = voice_request($sender, 'chat.php', $send + ['voice' => $file]);
    check_voice($status === 400, 'A renamed text file is rejected');
    [$status] = voice_request($sender, 'chat.php', ['body' => 'caption', 'voice_bytes' => '123'] + $send);
    check_voice($status === 400 && !$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn(), 'Missing voice data never posts a caption on its own');

    // WebM EBML header with the Opus codec identifier, padded for a multi-piece transport test.
    $header = hex2bin('1a45dfa39f4286810142f7810142f2810442f381084282847765626d4287810242858102')."A_OPUS";
    file_put_contents($part, $header);
    [$status] = voice_request($sender, 'chat.php', $send + ['voice' => $file, 'voice_bytes' => (string)(strlen($header) + 1)]);
    check_voice($status === 400, 'Truncated recording is rejected');
    [$status, $json] = voice_request($sender, 'chat.php', $send + ['voice' => $file, 'voice_bytes' => (string)strlen($header)]);
    check_voice($status === 200 && json_decode($json, true, 512, JSON_THROW_ON_ERROR)['ok'], 'Short voice-only message saved');
    $bytes = $header.str_repeat("\x01", 70000);
    $id = bin2hex(random_bytes(16));
    foreach (str_split($bytes, 8192) as $i => $piece) {
        file_put_contents($part, $piece);
        [$status, $json] = voice_request($sender, 'upload-chunk.php', ['csrf' => $csrf, 'upload_id' => $id, 'offset' => (string)($i * 8192),
            'size' => (string)strlen($bytes), 'name' => 'voice-note.webm', 'chunk' => $file]);
        if ($status !== 200) throw new RuntimeException('Chunk failed '.$json);
    }
    $token = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['token'];
    $payload = ['body' => 'with caption', '__chunked_files[]' => $token.'|voice', 'voice_bytes' => (string)strlen($bytes)] + $send;
    [$status, $json] = voice_request($sender, 'chat.php', $payload);
    check_voice($status === 200 && json_decode($json, true, 512, JSON_THROW_ON_ERROR)['ok'], 'Recording exceeding both PHP limits saved in pieces');
    [$status] = voice_request($sender, 'chat.php', $payload);
    check_voice($status === 400 && (int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn() === 2, 'Expired upload token cannot create another message');
    [, $json] = voice_request($receiver, 'chat.php?id=1&messages=1&after=0');
    $messages = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['messages'];
    check_voice(count($messages) === 2 && str_contains($messages[1]['html'], '<audio') && $messages[1]['body'] === 'with caption', 'Receiver sees the voice player and caption');
    $url = 'download-chat-attachment.php?play=1&id='.$messages[1]['files'][0]['id'];
    [$status, $body, $type] = voice_request($receiver, $url);
    check_voice($status === 200 && $type === 'audio/webm' && $body === $bytes, 'Playback returns the exact recording');
    check_voice(voice_request($other, $url)[0] === 404, 'Non-members cannot access the recording');
    [$status, $json] = voice_request($sender, 'chat.php', $send + ['body' => 'Text message']);
    check_voice($status === 200 && json_decode($json, true, 512, JSON_THROW_ON_ERROR)['ok'], 'Text messages still send without a recording');

    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    file_put_contents($part, $pdf);
    [$status] = voice_request($sender, 'chat.php', $send + ['files[0]' => new CURLFile($part, 'application/pdf', 'Work report.pdf')]);
    check_voice($status === 200, 'PDF sent in a regular chat upload');
    $archive = $tmp[] = $part.'.zip';
    $zip = new PharData($archive);
    $zip['design.txt'] = str_repeat('Sample work', 101000);
    unset($zip);
    $zipBytes = file_get_contents($archive);
    $id = bin2hex(random_bytes(16));
    foreach (str_split($zipBytes, 8192) as $i => $piece) {
        file_put_contents($part, $piece);
        [$status, $json] = voice_request($sender, 'upload-chunk.php', ['csrf'=>$csrf, 'upload_id'=>$id, 'offset'=>(string)($i*8192),
            'size'=>(string)strlen($zipBytes), 'name'=>'Designs.zip', 'chunk'=>new CURLFile($part, 'application/octet-stream', 'chunk')]);
        if ($status !== 200) throw new RuntimeException('ZIP chunk failed '.$json);
    }
    $token = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['token'];
    [$status] = voice_request($sender, 'chat.php', $send + ['__chunked_files[]' => $token.'|files[]']);
    check_voice($status === 200 && strlen($zipBytes)>65536, 'ZIP sent in chunks above the server upload limit');

    $attachments = $pdo->query('SELECT * FROM chat_attachments WHERE is_voice=0 ORDER BY id')->fetchAll();
    check_voice(count($attachments) === 2, 'Both documents saved');
    $headers = [];
    curl_setopt($receiver, CURLOPT_HEADERFUNCTION, static function ($curl, $line) use (&$headers) {
        $headers[] = trim($line);
        return strlen($line);
    });
    foreach ($attachments as $i => $attachment) {
        $name = $attachment['original_file_name'];
        $expected = [$pdf, $zipBytes][$i];
        $url = 'download-chat-attachment.php?id='.$attachment['id'];
        $paths = iterator_to_array(chat_attachment_paths($attachment));
        check_voice(count($paths) === 2 && $paths[0] !== $paths[1], "$name has a protected backup");
        $windowsPath = str_replace('/', '\\', $attachment['storage_path']);
        check_voice(chat_attachment_path(['storage_path'=>$windowsPath] + $attachment) === $paths[0], "$name resolves with Windows path separators");
        $headers = [];
        [$status, $body] = voice_request($receiver, $url);
        check_voice($status === 200 && $body === $expected && str_contains(implode("\n", $headers), 'Content-Disposition: attachment;') &&
            str_contains(implode("\n", $headers), rawurlencode($name)), "$name downloads with original name and bytes");
        check_voice(voice_request($other, $url)[0] === 404, "Non-member cannot download $name");
        unlink($paths[0]);
        check_voice(voice_request($receiver, $url)[1] === $expected, "$name still downloads after losing the primary file");
        file_put_contents($paths[0], 'truncated');
        check_voice(voice_request($sender, $url)[1] === $expected, "$name skips a truncated primary file");
        curl_setopt($receiver, CURLOPT_RANGE, '4-13');
        [$status, $body] = voice_request($receiver, $url);
        curl_setopt($receiver, CURLOPT_RANGE, null);
        check_voice($status === 206 && $body === substr($expected, 4, 10), "$name supports resuming downloads");
        if ($i === 0) {
            unlink($paths[1]);
            check_voice(voice_request($receiver, $url)[1] === $pdf, 'The database still serves the original PDF if both folders are lost');
            $pdo->prepare('UPDATE chat_attachment_chunks SET data=? WHERE attachment_id=?')->execute([str_repeat('x', strlen($pdf)), $attachment['id']]);
            [$status, $body] = voice_request($receiver, $url);
            check_voice($status === 404 && !str_contains($body, 'name="original"'), 'A corrupt backup is refused and the receiver cannot restore it');
            check_voice(str_contains(voice_request($sender, $url)[1], 'name="original"'), 'The sender can restore an absent original on the old link');
            file_put_contents($part, str_replace('1.4','1.5',$pdf));
            $restore = ['csrf'=>$csrf, 'original'=>new CURLFile($part,'application/pdf',$name)];
            check_voice(voice_request($sender, $url, $restore)[0] === 400, 'A different same-size file cannot replace a hashed attachment');
            file_put_contents($part, $pdf);
            check_voice(voice_request($receiver, $url, ['csrf'=>$receiverCsrf]+$restore)[0] === 403, 'Receiver cannot restore someone else’s file');
            check_voice(voice_request($sender, $url, $restore)[0] === 303 && voice_request($receiver, $url)[1] === $pdf, 'Restored PDF downloads via its original link');
            check_voice(voice_request($sender, $url, $restore)[0] === 409, 'A working upload cannot be replaced');
            unlink($paths[0]);
        } else {
            unlink($paths[1]);
            check_voice(voice_request($receiver, $url)[1] === $zipBytes, 'Multi-part ZIP downloads from the database without a disk copy');
            curl_setopt($receiver, CURLOPT_RANGE, '524280-524305');
            [$status, $body] = voice_request($receiver, $url);
            curl_setopt($receiver, CURLOPT_RANGE, null);
            check_voice($status === 206 && $body === substr($zipBytes, 524280, 26), 'Partial download crosses the database chunk boundary');
        }
    }
    // Every file type must download, also after a deployment replaced all file folders.
    $types = ['sitemap.xml'=>'<?xml version="1.0"?><urlset></urlset>', 'Fixes.docx'=>substr($zipBytes, 0, 20000), 'Data.xlsx'=>substr($zipBytes, 0, 20000), 'photo.png'=>base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
        'notes.txt'=>'notes', 'page.html'=>'<b>x</b>', 'code.php'=>'<?php echo 1;', 'Design.psd'=>'8BPS'.str_repeat("\0", 40), 'no-extension'=>'abc', 'తెలుగు ఫైల్.pdf'=>$pdf, 'empty.txt'=>''];
    foreach ($types as $typeName => $typeBytes) {
        file_put_contents($part, $typeBytes);
        [$status, $reply] = voice_request($sender, 'chat.php', $send + ['files[0]'=>new CURLFile($part, 'application/octet-stream', $typeName)]);
        if ($status !== 200) throw new RuntimeException("$typeName was not sent: $reply");
        $typeRow = $pdo->query('SELECT * FROM chat_attachments ORDER BY id DESC LIMIT 1')->fetch();
        $typeUrl = 'download-chat-attachment.php?id='.$typeRow['id'];
        $first = voice_request($receiver, $typeUrl);
        chat_remove_attachment($typeRow);
        clearstatcache();
        $second = voice_request($receiver, $typeUrl);
        check_voice($typeRow['original_file_name'] === $typeName && $first[0] === 200 && $first[1] === $typeBytes && $second[0] === 200 && $second[1] === $typeBytes, "$typeName downloads, also after all folders are lost");
    }
    // Files above the database limit must survive a deployment that replaces the project folders.
    $bigKey = bin2hex(random_bytes(24)).'.bin';
    $bigPath = dirname(__DIR__).'/'.CHAT_FILE_DIR.'/'.$bigKey;
    $bigBytes = str_pad('%PDF-1.4 big', CHAT_DB_BACKUP_LIMIT + 1048576, 'large pdf ');
    file_put_contents($bigPath, $bigBytes);
    $pdo->prepare('INSERT INTO chat_attachments (message_id,original_file_name,storage_path,mime_type,file_size_bytes,uploaded_by,is_voice) VALUES (?,?,?,?,?,1,0)')
        ->execute([$attachment['message_id'], 'Big.pdf', CHAT_FILE_DIR.'/'.$bigKey, 'application/pdf', strlen($bigBytes)]);
    $bigUrl = 'download-chat-attachment.php?id='.$pdo->lastInsertId();
    check_voice(voice_request($receiver, $bigUrl)[1] === $bigBytes, 'PDF above 30 MB downloads');
    check_voice(is_file(chat_backup_directory().'/'.$bigKey), 'Large PDF is copied outside the project folder');
    unlink($bigPath);
    check_voice(voice_request($receiver, $bigUrl)[1] === $bigBytes, 'Large PDF still downloads after the project folders are replaced');
    voice_request($receiver, 'chat.php', ['csrf'=>$receiverCsrf, 'action'=>'delete_conversation', 'conversation_id'=>'1', 'confirm_delete'=>'me']);
    check_voice(voice_request($receiver, $url)[0] === 404 && voice_request($sender, $url)[1] === $zipBytes, 'Clearing history hides backups only for that participant');
    voice_request($sender, 'chat.php', ['csrf'=>$csrf, 'action'=>'delete_message', 'message_id'=>(string)$attachment['message_id']]);
    clearstatcache();
    check_voice(!is_file(chat_backup_directory().'/'.$bigKey), 'Message deletion removes the large file too');
    check_voice(!is_file($paths[0]) && !is_file($paths[1]) && voice_request($sender, $url)[0] === 404, 'Deleting the message removes both copies');
    check_voice(!(int)$pdo->query('SELECT COUNT(*) FROM chat_attachment_chunks WHERE attachment_id='.(int)$attachment['id'])->fetchColumn(), 'Message deletion removes all database chunks');
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try {
        foreach ($pdo->query("SELECT storage_path,is_voice FROM `$database`.chat_attachments") as $row) {
            chat_remove_attachment($row);
        }
    } finally {
        $pdo->exec("DROP DATABASE IF EXISTS `$database`");
        foreach ($tmp as $path) if (is_file($path)) unlink($path);
    }
}
