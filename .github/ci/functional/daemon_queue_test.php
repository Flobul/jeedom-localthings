<?php
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsDaemon.php';
function checkQueue($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
if (($argv[1] ?? '') === '--serve') {
    $runtime = $argv[2];
    $daemon = new LocalThingsDaemon($runtime, function ($operation, $payload) use ($runtime) {
        file_put_contents($runtime . '/events', 'op:' . $operation . "\n", FILE_APPEND);
        if ($operation === 'hold') {
            file_put_contents($runtime . '/holding', 'yes');
            $deadline = microtime(true) + 2.0;
            while (!is_file($runtime . '/release') && microtime(true) < $deadline) { usleep(1000); }
        }
        return array('executed' => $operation);
    }, function ($shouldYield = null) use ($runtime) {
        file_put_contents($runtime . '/yield-capable', is_callable($shouldYield) ? 'yes' : 'no');
        file_put_contents($runtime . '/events', "tick\n", FILE_APPEND);
        usleep(100000);
    });
    exit($daemon->run());
}
function queueRequest($runtime, $operation, $id, $expiresAtMs = null)
{
    $peer = stream_socket_client('unix://' . $runtime . '/daemon.sock', $errno, $error, 1.0);
    checkQueue(is_resource($peer), 'Queued peer connected');
    stream_set_timeout($peer, 3);
    fwrite($peer, json_encode(array('v' => 1, 'id' => str_repeat($id, 32), 'op' => $operation,
        'payload' => array(), 'deadline_ms' => 3000,
        'expires_at_ms' => $expiresAtMs === null ? (int) floor(microtime(true) * 1000) + 3000 : $expiresAtMs)) . "\n");
    return $peer;
}
$runtime = sys_get_temp_dir() . '/lt-ipc-q-' . bin2hex(random_bytes(5));
mkdir($runtime, 0700, true);
$process = proc_open(array(PHP_BINARY, __FILE__, '--serve', $runtime),
    array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
$peers = array();
try {
    checkQueue(is_resource($process), 'Isolated daemon starts');
    $ready = microtime(true) + 2.0;
    while (!file_exists($runtime . '/daemon.sock') && microtime(true) < $ready) { usleep(10000); }
    checkQueue(file_exists($runtime . '/daemon.sock'), 'Isolated daemon listens');
    $peers[] = queueRequest($runtime, 'hold', '1');
    while (!is_file($runtime . '/holding') && microtime(true) < $ready) { usleep(1000); }
    checkQueue(is_file($runtime . '/holding'), 'First handler holds the sole execution slot');
    $peers[] = queueRequest($runtime, 'second', '2');
    $peers[] = queueRequest($runtime, 'third', '3');
    $peers[] = queueRequest($runtime, 'expired', '4', (int) floor(microtime(true) * 1000) - 1);
    file_put_contents($runtime . '/release', 'yes');
    foreach ($peers as $index => $peer) {
        $response = json_decode((string) fgets($peer), true);
        if ($index < 3) {
            checkQueue(!empty($response['ok']), 'Every live queued operation gets one complete response');
        } else {
            checkQueue(($response['error']['code'] ?? '') === 'DEADLINE_EXCEEDED'
                && $response['error']['retryable'] === true, 'An expired queued request is rejected before the handler');
        }
    }
    $events = file($runtime . '/events', FILE_IGNORE_NEW_LINES);
    $start = array_search('op:hold', $events, true);
    $end = array_search('op:third', $events, true);
    checkQueue(array_slice($events, $start, $end - $start + 1) === array('op:hold', 'op:second', 'op:third'),
        'Scheduled polling must not overtake already queued IPC commands: ' . implode(',', $events));
    checkQueue(!in_array('op:expired', $events, true) && count(array_keys($events, 'op:second', true)) === 1,
        'Queued work is never replayed and expired work never executes');
    $idleDeadline = microtime(true) + 1.0;
    while (!is_file($runtime . '/yield-capable') && microtime(true) < $idleDeadline) { usleep(1000); }
    checkQueue(is_file($runtime . '/yield-capable') && file_get_contents($runtime . '/yield-capable') === 'yes',
        'Idle polling must resume with the live queue predicate');

    // Let the next tick become due while a handler is active, then queue stop.
    unlink($runtime . '/release');
    unlink($runtime . '/holding');
    $peers[] = queueRequest($runtime, 'hold', '5');
    $stopReady = microtime(true) + 2.0;
    while (!is_file($runtime . '/holding') && microtime(true) < $stopReady) { usleep(1000); }
    checkQueue(is_file($runtime . '/holding'), 'Shutdown test owns an active handler');
    $peers[] = queueRequest($runtime, 'stop', '6');
    usleep(1100000);
    file_put_contents($runtime . '/release', 'yes');
    checkQueue(!empty(json_decode((string) fgets($peers[4]), true)['ok']), 'Active handler completes before stop');
    checkQueue(!empty(json_decode((string) fgets($peers[5]), true)['ok']), 'Queued stop answers');
    $stopDeadline = microtime(true) + 2.0;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) { break; }
        usleep(10000);
    } while (microtime(true) < $stopDeadline);
    checkQueue(!$status['running'] && !file_exists($runtime . '/daemon.sock'), 'Stop cleans the isolated runtime');
    $events = file($runtime . '/events', FILE_IGNORE_NEW_LINES);
    $lastHold = max(array_keys($events, 'op:hold', true));
    checkQueue(array_slice($events, $lastHold + 1) === array(), 'A stop request must not launch another scheduled poll');
} finally {
    foreach ($peers as $peer) { fclose($peer); }
    foreach ($pipes as $pipe) { fclose($pipe); }
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    foreach (glob($runtime . '/*') as $path) { @unlink($path); }
    @rmdir($runtime);
}
echo "LocalThings queued IPC priority: OK\n";
