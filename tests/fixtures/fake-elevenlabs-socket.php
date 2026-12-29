<?php

declare(strict_types=1);

// One-shot local stand-in for the ElevenLabs dialogue WebSocket.
require __DIR__ . '/fake-elevenlabs.php';
[$port, $log] = [$argv[1], $argv[2]];
$server = stream_socket_server("tcp://127.0.0.1:{$port}");
    $c = stream_socket_accept($server, 5);
    $head = '';
    while (!str_ends_with($head, "\r\n\r\n")) {
        $head .= fread($c, 1);
    }
    preg_match('/Sec-WebSocket-Key: (\S+)/', $head, $m);
    fwrite($c, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " . base64_encode(sha1($m[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)) . "\r\n\r\n");
    $seen = [$head];
    for ($i = 0; $i < 3; $i++) {
        $h = fread($c, 2);
        $len = ord($h[1]) & 0x7f;
        if ($len === 126) {
            $len = unpack('n', fread($c, 2))[1];
        }
        $mask = fread($c, 4);
        $data = fread($c, $len);
        $seen[] = $data ^ substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len);
    }
    file_put_contents($log, json_encode($seen));
    $audio = fake_elevenlabs_audio('v', 'x');
    foreach ([['audio' => base64_encode(substr($audio, 0, 100))], ['audio' => base64_encode(substr($audio, 100))], ['is_final' => true]] as $msg) {
        $json = json_encode($msg);
        $n = strlen($json);
        fwrite($c, chr(0x81) . ($n < 126 ? chr($n) : chr(126) . pack('n', $n)) . $json);
    }
    fclose($c);
