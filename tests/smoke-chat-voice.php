<?php
declare(strict_types=1);

// Exercise the chat upload and playback endpoints against a disposable database.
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
    $php = [PHP_BINARY];
    if (getenv('BHAVI_TEST_NO_FILEINFO') === '1') {
        // XAMPP with just the required extensions loaded.
        array_push($php, '-n', '-d', 'extension_dir='.ini_get('extension_dir'), '-d', 'extension=mbstring', '-d', 'extension=pdo_mysql', '-d', 'extension=openssl');
    }
    $server = proc_open([...$php, '-d', 'session.save_path='.sys_get_temp_dir(), '-d', 'upload_max_filesize=32K', '-d', 'post_max_size=64K',
        '-S', $address, '-t', dirname(__DIR__)], [0 => ['pipe','r'], 1 => ['file',$log,'a'], 2 => ['file',$log,'a']], $pipes, dirname(__DIR__), $env);
    for ($i = 0; $i < 50 && !@stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1); $i++) usleep(100000);
    [$sender, $csrf] = voice_login('sender');
    [$receiver] = voice_login('receiver');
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
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try {
        foreach ($pdo->query("SELECT storage_path,is_voice FROM `$database`.chat_attachments") as $row) {
            if ($path = chat_attachment_path($row)) $tmp[] = $path;
        }
    } finally {
        $pdo->exec("DROP DATABASE IF EXISTS `$database`");
        foreach ($tmp as $path) if (is_file($path)) unlink($path);
    }
}
