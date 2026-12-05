<?php
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsDaemonClient.php';
function checkIpcTimeout($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
if (($argv[1] ?? '') === '--serve') {
    $runtime = $argv[2];
    $mode = $argv[3];
    $server = stream_socket_server('unix://' . $runtime . '/daemon.sock', $errno, $error);
    if (!is_resource($server)) { exit(2); }
    file_put_contents($runtime . '/ready', 'yes');
    $peer = stream_socket_accept($server, 2.0);
    if (!is_resource($peer)) { exit(3); }
    $request = json_decode((string) fgets($peer), true);
    if ($mode === 'delay') {
        usleep(650000);
    } elseif ($mode === 'truncated') {
        fwrite($peer, '{"v":1,');
    } elseif ($mode === 'fragmented' || $mode === 'trickle') {
        $response = json_encode(array('v' => 1, 'id' => $request['id'], 'ok' => true,
            'result' => array('applied' => true), 'error' => null)) . "\n";
        foreach (str_split($response, 8) as $chunk) {
            if (@fwrite($peer, $chunk) === false) { break; }
            usleep($mode === 'trickle' ? 80000 : 1000);
        }
    }
    fclose($peer);
    fclose($server);
    exit(0);
}
function syntheticIpcExchange($mode)
{
    $runtime = sys_get_temp_dir() . '/lt-ipc-wait-' . bin2hex(random_bytes(5));
    mkdir($runtime, 0700, true);
    $process = proc_open(array(PHP_BINARY, __FILE__, '--serve', $runtime, $mode),
        array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    try {
        checkIpcTimeout(is_resource($process), 'Synthetic Unix peer starts');
        $ready = microtime(true) + 2.0;
        while (!is_file($runtime . '/ready') && microtime(true) < $ready) { usleep(10000); }
        checkIpcTimeout(is_file($runtime . '/ready'), 'Synthetic Unix peer listens');
        $started = microtime(true);
        $result = null;
        $failure = null;
        try {
            $result = (new LocalThingsDaemonClient($runtime))->request('command', array(), 100);
        } catch (LocalThingsDaemonUnavailableException $error) { $failure = $error; }
        return array($result, $failure, microtime(true) - $started);
    } finally {
        if (isset($pipes)) { foreach ($pipes as $pipe) { fclose($pipe); } }
        if (is_resource($process)) { proc_terminate($process); proc_close($process); }
        foreach (glob($runtime . '/*') as $path) { unlink($path); }
        rmdir($runtime);
    }
}
list($result, $error) = syntheticIpcExchange('delay');
checkIpcTimeout($error instanceof LocalThingsDaemonTimeoutException,
    'A read timeout must be classified before fread=false/feof, not as an interrupted response');
checkIpcTimeout(!$error->retryable() && $error->phase() === 'ipc',
    'An uncertain IPC timeout must never invite an action replay');
foreach (array('close', 'truncated') as $mode) {
    list($result, $error) = syntheticIpcExchange($mode);
    checkIpcTimeout($error instanceof LocalThingsDaemonUnavailableException
        && !($error instanceof LocalThingsDaemonTimeoutException), 'Real EOF must remain distinct from timeout');
    checkIpcTimeout(!$error->retryable() && $error->phase() === 'ipc', 'Lost responses are non-retryable IPC incidents');
}
list($result, $error) = syntheticIpcExchange('fragmented');
checkIpcTimeout($error === null && $result['applied'] === true, 'A complete fragmented response still works');
list($result, $error, $elapsed) = syntheticIpcExchange('trickle');
checkIpcTimeout($error instanceof LocalThingsDaemonTimeoutException && $elapsed < 0.6,
    'Partial reads must not restart the absolute IPC deadline (elapsed=' . $elapsed . ')');
echo "LocalThings IPC timeout, EOF, fragments and absolute deadline: OK\n";
