<?php
declare(strict_types=1);

require __DIR__ . '/../src/storage.php';
if (getenv('DB_NAME') !== 'contact_test' ||
    !in_array(getenv('DB_HOST'), ['check-db','127.0.0.1','localhost'], true)) {
    throw new RuntimeException('Run only with an isolated contact_test database.');
}

$passed = 0;
function check(bool $valid, string $test): void
{
    global $passed;
    if (!$valid) {
        throw new RuntimeException("FAIL: $test");
    }
    echo 'ok ', ++$passed, " - $test\n";
}

function server(int $port, bool $offline = false)
{
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    if ($offline) {
        $env['DB_HOST'] = '127.0.0.1';
        $env['DB_PORT'] = '1';
    }
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:$port", '-t', 'public', 'router.php'],
        [['pipe','r'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], ['redirect',1]],
        $pipes, dirname(__DIR__), $env);
    if (!$process) throw new RuntimeException("Cannot launch PHP on $port");
    fclose($pipes[0]);
    for ($i=0; $i<100; $i++) {
        usleep(30000);
        if (!proc_get_status($process)['running']) break;
        $socket = @fsockopen('127.0.0.1', $port);
        if ($socket) {
            fclose($socket);
            return $process;
        }
    }
    proc_terminate($process);
    throw new RuntimeException("Could not start server on $port");
}

function sendRequest(int $port, string $key, array|string $input, string $type='application/json',
    string $method='POST', string $path='/api/contacts')
{
    $body = is_array($input) ? json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $input;
    $socket = fsockopen('127.0.0.1', $port, $errno, $errstr, 3);
    stream_set_timeout($socket, 10);
    fwrite($socket, "$method $path HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nContent-Type: $type\r\n"
        . "Idempotency-Key: $key\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
    return $socket;
}

function readResponse($socket): array
{
    $response = stream_get_contents($socket);
    fclose($socket);
    [$headers,$body] = explode("\r\n\r\n", $response, 2);
    return [(int)explode(' ', $headers)[1], json_decode($body, true, 8, JSON_THROW_ON_ERROR), $headers];
}

function callApi(...$args): array
{
    return readResponse(sendRequest(...$args));
}

function resetFixtures(PDO $db): void
{
    $db->exec('DELETE FROM contacts');
    $db->exec('DELETE FROM submission_limits');
}

$db = connectDb();
$servers = [];
$key = '211519ed-a349-4ae3-9592-15ec9129d0dd';
$data = ['name'=>"Ana D'Ávila", 'email'=>'ana@example.test', 'message'=>"Olá! 🌎\nQuero agendar uma conversa."];
try {
    resetFixtures($db);
    $servers[] = server(18621);
    $servers[] = server(18622);
    $servers[] = server(18623, true);
    check(callApi(18621, '', '', method:'GET', path:'/api/health')[0] === 200, 'health reads schema');
    check(callApi(18621, '', '', method:'GET')[0] === 405, 'no public contact list');
    check(callApi(18621, '', '', path:'/src/storage.php')[0] === 404, 'private files outside web root');
    check(callApi(18621, $key, $data, 'text/plain')[0] === 415, 'content type');
    check(callApi(18621, $key, '{')[0] === 400, 'malformed JSON');
    check(callApi(18621, $key, '[]')[0] === 400, 'requires an object');
    check(callApi(18621, '', $data)[0] === 400, 'missing key');
    check(callApi(18621, $key, str_repeat('a',16385))[0] === 413, 'body size');
    foreach (['name'=>'  ', 'email'=>'bad', 'message'=>[], 'website'=>'bot', 'extra'=>1] as $field=>$value) {
        check(callApi(18621, $key, array_replace($data, [$field=>$value]))[0] === 422, "validation $field");
    }
    check(callApi(18621, $key, array_replace($data, ['message'=>str_repeat('🌎',2001)]))[0] === 422, 'Unicode length');
    [$status,$body] = callApi(18623, $key, $data);
    check($status === 503 && $body === ['error'=>'service_unavailable'], 'offline response hides internals');
    // Both connections are opened before reading either response.
    $a = sendRequest(18621, $key, $data);
    $b = sendRequest(18622, $key, $data);
    $pair = [readResponse($a),readResponse($b)];
    usort($pair, fn($a,$b) => $a[0] <=> $b[0]);
    check(array_column($pair,0) === [200,201], 'concurrent retry after outage');
    check($pair[0][1]['id'] === $pair[1][1]['id'] && $pair[0][1]['replayed'] && !$pair[1][1]['replayed'], 'one receipt');
    check($db->query('SELECT name,email,message FROM contacts')->fetchAll(PDO::FETCH_ASSOC) === [$data], 'one Unicode contact');
    check((int)$db->query('SELECT COUNT(*) FROM mail_previews')->fetchColumn() === 1, 'one simulated delivery');
    check(callApi(18621, $key, array_replace($data,['name'=>'Outra Pessoa']))[0] === 409, 'changed payload');
    check(callApi(18621, $key, array_replace($data,['name'=>"  Ana D'Ávila  "]))[0] === 200, 'normalized retry');
    // Avoid crossing the fixed minute boundary during the quota test.
    if (time() % 60 >= 55) sleep(61 - time() % 60);
    resetFixtures($db);
    for ($i=0; $i<5; $i++) {
        check(callApi(18621, substr($key,0,-1).$i, $data)[0] === 201, 'new submission '.($i+1));
    }
    [$status,$body,$headers] = callApi(18621, $key, $data);
    check($status === 429 && str_contains($headers,'Retry-After: '.$body['retry_after']), 'quota and retry delay');
    check(callApi(18622, substr($key,0,-1).'0', $data)[0] === 200, 'retry works at quota');
    check((int)$db->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 5, 'quota rolls back insert');
    resetFixtures($db);
    $db->exec('RENAME TABLE mail_previews TO offline_previews');
    try {
        check(callApi(18621, $key, $data)[0] === 503, 'simulated delivery failure');
        check((int)$db->query('SELECT COUNT(*) FROM contacts')->fetchColumn() === 0, 'contact rolled back');
        check((int)$db->query('SELECT COUNT(*) FROM submission_limits')->fetchColumn() === 0, 'quota rolled back');
    } finally {
        $db->exec('RENAME TABLE offline_previews TO mail_previews');
    }
    check(callApi(18621, $key, $data)[0] === 201, 'recovery after rollback');
    echo "$passed checks passed\n";
} finally {
    foreach ($servers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    resetFixtures($db);
}
