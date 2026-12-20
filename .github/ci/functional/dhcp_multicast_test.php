<?php
/** Exercise the actual discovery request on loopback; never join a multicast group. */
function __($text, $file = null) { return $text; }
class LocalThingsDiscovery { public static function checkpoint() {} }
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsProtocol.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsOcfDiagnostic.php';
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!$socket) { throw new RuntimeException('Loopback unavailable'); }
try {
    $diagnostic = new LocalThingsOcfDiagnostic('127.0.0.2');
    $result = $diagnostic->discoverHostByDi('test-id', function () {}, stream_socket_get_name($socket, false), 0.5);
    stream_set_blocking($socket, false);
    $packet = stream_socket_recvfrom($socket, 2048);
    $request = LocalThingsCoap::parse($packet);
    if ($result !== null || $request['type'] !== LocalThingsCoap::TYPE_NON
        || $request['code'] !== LocalThingsCoap::METHOD_GET
        || LocalThingsCoap::optionValues($request, LocalThingsCoap::OPTION_URI_PATH) !== array('oic', 'res')) {
        throw new RuntimeException('Multicast discovery requires a non-confirmable directory GET');
    }
} finally { fclose($socket); }
echo "LocalThings DHCP multicast format: OK\n";
