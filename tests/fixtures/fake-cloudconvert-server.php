<?php

declare(strict_types=1);

// Local mock of the CloudConvert jobs API for previews. Runs the FFmpeg arguments locally and never contacts CloudConvert.
$dir = sys_get_temp_dir() . '/fake-cloudconvert';
@mkdir($dir);
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$base = 'http://' . $_SERVER['HTTP_HOST'] . '/v2';
$method = $_SERVER['REQUEST_METHOD'];
header('Content-Type: application/json');

$load = static fn (string $id): ?array => is_file("{$dir}/{$id}.json") ? json_decode((string) file_get_contents("{$dir}/{$id}.json"), true) : null;
$save = static fn (array $job) => file_put_contents("{$dir}/{$job['id']}.json", json_encode($job));

if ($method === 'POST' && $path === '/v2/jobs') {
    $payload = json_decode((string) file_get_contents('php://input'), true);
    $id = 'mock-' . bin2hex(random_bytes(6));
    mkdir("{$dir}/{$id}");
    $tasks = [];
    foreach ($payload['tasks'] as $name => $task) {
        $tasks[] = ['name' => $name, 'operation' => $task['operation'], 'status' => 'waiting', 'credits' => 0, 'result' => $name === 'source' ? ['form' => ['url' => "{$base}/upload/{$id}", 'parameters' => ['key' => $id]]] : null];
    }
    $job = ['id' => $id, 'status' => 'waiting', 'tasks' => $tasks, 'payload' => $payload];
    $save($job);
    http_response_code(201);
    exit(json_encode(['data' => $job]));
}

if ($method === 'POST' && preg_match('#^/v2/upload/(mock-[0-9a-f]+)$#', $path, $m) === 1 && ($job = $load($m[1])) !== null) {
    $work = "{$dir}/{$job['id']}";
    move_uploaded_file($_FILES['file']['tmp_name'], "{$work}/mix.mp3");
    $ok = !is_file("{$dir}/fail");
    foreach ($job['tasks'] as &$task) {
        $spec = $job['payload']['tasks'][$task['name']];
        if ($spec['operation'] === 'command') {
            $args = str_replace(['/input/source/', '/input/master/', '/output/'], ["{$work}/", "{$work}/", "{$work}/"], $spec['arguments']);
            exec('ffmpeg -nostdin -y ' . implode(' ', array_map('escapeshellarg', explode(' ', $args))) . ' 2>&1', $lines, $code);
            $output = implode("\n", $lines);
            $lines = [];
            $ok = $ok && $code === 0;
            $task['credits'] = 1;
            $task['result'] = $spec['capture_output'] ? ['output' => $output] : [];
        } elseif ($spec['operation'] === 'export/url') {
            $task['result'] = ['files' => [['filename' => 'master.mp3', 'url' => "{$base}/files/{$job['id']}/master.mp3"]]];
        }
        $task['status'] = 'finished';
    }
    unset($task);
    $job['status'] = $ok ? 'finished' : 'error';
    $job['ready'] = time() + 3;
    $save($job);
    http_response_code(201);
    exit('');
}

if (preg_match('#^/v2/jobs/(mock-[0-9a-f]+)$#', $path, $m) === 1 && ($job = $load($m[1])) !== null) {
    if ($method === 'DELETE') {
        http_response_code(204);
        exit('');
    }
    if (time() < ($job['ready'] ?? 0)) {
        $job['status'] = 'processing';
    }
    exit(json_encode(['data' => $job]));
}

if (preg_match('#^/v2/files/(mock-[0-9a-f]+)/master\.mp3$#', $path, $m) === 1 && is_file("{$dir}/{$m[1]}/master.mp3")) {
    header('Content-Type: audio/mpeg');
    readfile("{$dir}/{$m[1]}/master.mp3");
    exit;
}
http_response_code(404);
echo '{}';
