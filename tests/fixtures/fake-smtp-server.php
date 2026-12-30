<?php

declare(strict_types=1);

// Local SMTP stand-in for previews: php tests/fixtures/fake-smtp-server.php 8095 /tmp/mail.log
// Point a local app at it with SMTP_MOCK_PORT=8095.

$port = (int) ($argv[1] ?? 8095);
$log = (string) ($argv[2] ?? sys_get_temp_dir() . '/fake-smtp.log');
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
}
while ($client = @stream_socket_accept($server, -1)) {
    fwrite($client, "220 fake-smtp\r\n");
    while (($line = fgets($client)) !== false) {
        $verb = strtoupper((string) strtok(trim($line), ' '));
        if ($verb === 'QUIT') {
            fwrite($client, "221 bye\r\n");
            break;
        }
        if ($verb === 'DATA') {
            fwrite($client, "354 go\r\n");
            $data = '';
            while (($l = fgets($client)) !== false && rtrim($l) !== '.') {
                $data .= $l;
            }
            file_put_contents($log, $data . "\n----\n", FILE_APPEND);
            fwrite($client, "250 queued\r\n");
            continue;
        }
        fwrite($client, $verb === 'AUTH' ? "235 ok\r\n" : "250 ok\r\n");
    }
    fclose($client);
}
