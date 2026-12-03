<?php
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsDaemon.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsDaemonClient.php';

function assertIpcResponse($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

if (($argv[1] ?? '') === '--write') {
    $server = stream_socket_server('unix://' . $argv[2] . '/write.sock', $errno, $error);
    $stream = stream_socket_accept($server, 3);
    assertIpcResponse(is_resource($stream), 'Accept synthetic response reader');
    stream_set_timeout($stream, 2);
    stream_set_blocking($stream, false);
    $socket = socket_import_stream($stream);
    socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 1024);
    $daemon = new LocalThingsDaemon($argv[2], function () {});
    $write = new ReflectionMethod('LocalThingsDaemon', 'writeResponse');
    if (PHP_VERSION_ID < 80100) { $write->setAccessible(true); }
    $write->invoke($daemon, $stream, str_repeat('b', 32), true,
        array('applied' => true, 'data' => str_repeat('x', 900000)), null);
    fclose($stream);
    fclose($server);
    exit(0);
}

if (($argv[1] ?? '') === '--action') {
    file_put_contents($argv[2] . '/ready-' . $argv[3], 'yes');
    $limit = microtime(true) + 3;
    while (!is_file($argv[2] . '/start-actions') && microtime(true) < $limit) { usleep(5000); }
    assertIpcResponse(is_file($argv[2] . '/start-actions'), 'Bounded concurrent-action barrier');
    $client = new LocalThingsDaemonClient($argv[2], 5);
    $result = $client->request('apply', array('device' => $argv[3]), 5000);
    assertIpcResponse(($result['applied'] ?? null) === true && ($result['state'] ?? null) === 'off',
        'A queued applied action must receive its own complete response');
    echo json_encode(array('device' => $result['device'], 'applied' => true)) . "\n";
    exit(0);
}

if (($argv[1] ?? '') === '--serve') {
    $runtime = $argv[2] ?? '';
    if ($runtime === '' || !is_dir($runtime)) { throw new RuntimeException('Sandbox runtime required'); }
    $daemon = new LocalThingsDaemon($runtime, function ($operation, $payload) use ($runtime) {
        $count = (int) @file_get_contents($runtime . '/executions');
        file_put_contents($runtime . '/executions', (string) ($count + 1));
        if ($operation === 'large') { return array('applied' => true, 'data' => str_repeat('x', 900000)); }
        if ($operation === 'oversized') { return array('data' => str_repeat('x', 1048576)); }
        if ($operation === 'invalid.utf8') { return array('label' => "broken\xFFtext"); }
        if ($operation === 'nonfinite') { return array('reading' => NAN); }
        if ($operation === 'late') { usleep(200000); }
        if ($operation === 'apply') {
            $device = $payload['device'] ?? '';
            if (!in_array($device, array('one', 'two'), true)) {
                throw new InvalidArgumentException('Synthetic device required');
            }
            file_put_contents($runtime . '/applied-' . $device, "off\n", FILE_APPEND);
            usleep(150000);
            return array('device' => $device, 'state' => 'off', 'applied' => true,
                'snapshot' => str_repeat('x', 100000));
        }
        return array('applied' => true);
    }, function () use ($runtime) {
        if (!is_file($runtime . '/poll-once')) {
            file_put_contents($runtime . '/poll-once', 'yes');
            throw new Error('test poll failure');
        }
    }, null, function ($level, $message) use ($runtime) {
        file_put_contents($runtime . '/daemon.log', $message . "\n", FILE_APPEND);
    });
    exit($daemon->run());
}

$runtime = sys_get_temp_dir() . '/lt-response-' . bin2hex(random_bytes(5));
assertIpcResponse(mkdir($runtime, 0700, true), 'Create isolated IPC runtime');
$process = proc_open(array(PHP_BINARY, __FILE__, '--serve', $runtime), array(
    0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
), $pipes, null, null, array('bypass_shell' => true));
assertIpcResponse(is_resource($process), 'Start synthetic IPC daemon');
foreach ($pipes as $pipe) { stream_set_blocking($pipe, false); }
$socket = null;
$actionProcesses = array();
try {
    $client = new LocalThingsDaemonClient($runtime, 5);
    $ready = microtime(true) + 3;
    do {
        try { $client->health(); break; } catch (LocalThingsDaemonUnavailableException $error) { usleep(10000); }
    } while (microtime(true) < $ready);
    assertIpcResponse(is_array($client->health()), 'Synthetic daemon is ready');
    $writer = proc_open(array(PHP_BINARY, __FILE__, '--write', $runtime), array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $writerPipes, null, null, array('bypass_shell' => true));
    assertIpcResponse(is_resource($writer), 'Start bounded partial-write responder');
    $ready = microtime(true) + 2;
    while (!file_exists($runtime . '/write.sock') && microtime(true) < $ready) { usleep(10000); }
    $socket = stream_socket_client('unix://' . $runtime . '/write.sock', $errno, $error, 1);
    assertIpcResponse(is_resource($socket), 'Connect isolated slow response consumer');
    stream_set_timeout($socket, 6);
    $id = str_repeat('b', 32);
    // Force backpressure past the request-read timeout, within the response budget.
    usleep(2400000);
    $frame = '';
    $limit = microtime(true) + 6;
    while (strpos($frame, "\n") === false && !feof($socket) && microtime(true) < $limit) {
        $part = fread($socket, 8192);
        assertIpcResponse(is_string($part), 'Read response bytes');
        $frame .= $part;
        assertIpcResponse(strlen($frame) <= 1048576, 'Response remains within frame limit');
        assertIpcResponse(empty(stream_get_meta_data($socket)['timed_out']), 'Bounded IPC response wait');
    }
    fclose($socket);
    $socket = null;
    $decoded = json_decode($frame, true);
    assertIpcResponse(substr($frame, -1) === "\n" && is_array($decoded),
        'Applied command must return a complete JSON frame despite partial socket writes');
    assertIpcResponse(($decoded['id'] ?? '') === $id && !empty($decoded['ok']), 'Response remains correlated');
    assertIpcResponse(($decoded['result']['data'] ?? '') === str_repeat('x', 900000), 'No bytes are lost');
    foreach ($writerPipes as $pipe) { fclose($pipe); }
    assertIpcResponse(proc_close($writer) === 0, 'Response writer exits normally');
    $writer = null;
    unlink($runtime . '/write.sock');
    $writer = proc_open(array(PHP_BINARY, __FILE__, '--write', $runtime), array(
        0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $writerPipes, null, null, array('bypass_shell' => true));
    assertIpcResponse(is_resource($writer), 'Start blocked response writer');
    $ready = microtime(true) + 2;
    while (!file_exists($runtime . '/write.sock') && microtime(true) < $ready) { usleep(10000); }
    $socket = stream_socket_client('unix://' . $runtime . '/write.sock', $errno, $error, 1);
    $started = microtime(true);
    do {
        $status = proc_get_status($writer);
        if (!$status['running']) { break; }
        usleep(20000);
    } while (microtime(true) - $started < 6);
    assertIpcResponse(!$status['running'] && microtime(true) - $started >= 4.8,
        'An unreadable peer must release the response writer within its five-second budget');
    fclose($socket);
    $socket = null;
    foreach ($writerPipes as $pipe) { fclose($pipe); }
    proc_close($writer);
    $writer = null;
    $result = $client->request('invalid.utf8', array(), 3000);
    assertIpcResponse(($result['label'] ?? '') === "broken\xEF\xBF\xBDtext",
        'Invalid UTF-8 in a device label must not discard an applied-command response');
    try {
        $client->request('oversized', array(), 3000);
        throw new RuntimeException('Oversized response should fail explicitly');
    } catch (LocalThingsDaemonRemoteException $error) {
        assertIpcResponse($error->remoteCode() === 'RESPONSE_TOO_LARGE', 'Keep the correlation ID in size errors');
        assertIpcResponse(!$error->retryable(), 'Never suggest replaying an applied operation');
    }
    assertIpcResponse((int) file_get_contents($runtime . '/executions') === 2, 'Each command runs only once');
    try {
        $client->request('nonfinite', array(), 3000);
        throw new RuntimeException('An unencodable response should fail explicitly');
    } catch (LocalThingsDaemonRemoteException $error) {
        assertIpcResponse($error->remoteCode() === 'RESPONSE_ENCODING_FAILED', 'Encoding errors remain correlated');
        assertIpcResponse(!$error->retryable(), 'Encoding errors must not replay side effects');
    }
    $abandoned = stream_socket_client('unix://' . $runtime . '/daemon.sock', $errno, $error, 1);
    fwrite($abandoned, json_encode(array('v' => 1, 'id' => str_repeat('c', 32), 'op' => 'late',
        'payload' => array(), 'expires_at_ms' => (int) floor(microtime(true) * 1000) + 3000)) . "\n");
    fclose($abandoned);
    usleep(400000);
    $client->health();
    assertIpcResponse((int) file_get_contents($runtime . '/executions') === 4,
        'A disconnected caller must not trigger a replay or kill the daemon');
    foreach (array('one', 'two') as $device) {
        $action = proc_open(array(PHP_BINARY, __FILE__, '--action', $runtime, $device), array(
            0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
        ), $actionPipes, null, null, array('bypass_shell' => true));
        assertIpcResponse(is_resource($action), 'Start concurrent synthetic action');
        foreach ($actionPipes as $pipe) { stream_set_blocking($pipe, false); }
        $actionProcesses[$device] = array($action, $actionPipes);
    }
    $limit = microtime(true) + 2;
    while ((!is_file($runtime . '/ready-one') || !is_file($runtime . '/ready-two'))
        && microtime(true) < $limit) { usleep(5000); }
    assertIpcResponse(is_file($runtime . '/ready-one') && is_file($runtime . '/ready-two'),
        'Both callers reach the concurrent-action barrier');
    file_put_contents($runtime . '/start-actions', 'yes');
    $limit = microtime(true) + 6;
    foreach ($actionProcesses as $device => $entry) {
        do {
            $status = proc_get_status($entry[0]);
            if (!$status['running']) { break; }
            usleep(10000);
        } while (microtime(true) < $limit);
        assertIpcResponse(!$status['running'], 'Queued actions finish within their deadline');
        $response = json_decode(stream_get_contents($entry[1][1]), true);
        $diagnostics = stream_get_contents($entry[1][2]);
        foreach ($entry[1] as $pipe) { fclose($pipe); }
        proc_close($entry[0]);
        unset($actionProcesses[$device]);
        assertIpcResponse($diagnostics === '' && ($response['device'] ?? null) === $device
            && ($response['applied'] ?? null) === true,
            'Each caller receives the response to its own applied action');
        assertIpcResponse(file_get_contents($runtime . '/applied-' . $device) === "off\n",
            'Each queued action applies exactly once');
    }
    $log = (string) file_get_contents($runtime . '/daemon.log');
    assertIpcResponse(preg_match('/\[Daemon\] Poll : test poll failure \[daemon_response_test\.php:\d+\]/', $log) === 1,
        'Poll errors must identify their source file and line without logging arguments');
    $client->health();
    echo "LocalThings complete bounded IPC response writes: OK\n";
    $client->stop();
} finally {
    foreach ($actionProcesses as $entry) {
        if (is_resource($entry[0])) {
            @proc_terminate($entry[0]);
            foreach ($entry[1] as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
            @proc_close($entry[0]);
        }
    }
    if (is_resource($socket)) { fclose($socket); }
    if (isset($writer) && is_resource($writer)) {
        @proc_terminate($writer);
        foreach ($writerPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        @proc_close($writer);
    }
    if (is_resource($process)) {
        @proc_terminate($process);
        foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        @proc_close($process);
    }
    foreach (glob($runtime . '/*') ?: array() as $path) { @unlink($path); }
    @rmdir($runtime);
}
