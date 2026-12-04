<?php
/** Exercise recovery and real snapshot mapping in an isolated source copy. */
$root = getenv('LOCALTHINGS_TEST_ROOT');
if (!is_string($root) || $root === '' || !is_dir($root . '/core/class')
    || realpath($root) === realpath(dirname(__DIR__, 3))) {
    throw new RuntimeException('LOCALTHINGS_TEST_ROOT must point to an isolated source copy');
}
function __($text, $file = null) { return $text; }
function checkPskRecovery($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
// Replace only this sandbox dependency: no multicast or appliance is contacted.
file_put_contents($root . '/core/class/LocalThingsOcfDiagnostic.php', "<?php\n");
class LocalThingsOcfDiagnostic
{
    public static $ports = array();
    public static $failure = null;
    public static $calls = 0;
    public function __construct($host) { checkPskRecovery($host === '127.0.0.1', 'Loopback only'); }
    public function discoverPortsForIdentity($identity, $logger) { self::$calls++; return array(); }
    public function discoverPorts($logger)
    {
        self::$calls++;
        if (self::$failure !== null) { throw self::$failure; }
        return self::$ports;
    }
}
require_once $root . '/core/class/LocalThingsProtocol.php';
require_once $root . '/core/class/LocalThingsMapper.php';
require_once $root . '/core/class/LocalThingsClient.php';

final class PskRecoverySession extends LocalThingsSession
{
    public $paths = array();
    public $closed = false;
    public $identity = '01234567-89ab-cdef-0123-456789abcdef';
    public $business = true;
    public $failure = null;
    public $finalIdentityFailure = null;
    public $expireAfterIdentity = false;
    public function __construct() {}
    public function isConnected() { return !$this->closed; }
    public function localPort() { return 12345; }
    public function close() { $this->closed = true; }
    public function get($pathSegments, $timeout = 25.0, $query = array())
    {
        $path = '/' . implode('/', (array) $pathSegments);
        $this->paths[] = $path;
        if ($this->failure !== null) { throw $this->failure; }
        if ($path === '/oic/res') {
            if ($this->expireAfterIdentity) {
                LocalThingsOperationDeadline::setEpochMilliseconds((microtime(true) - 1.0) * 1000.0);
            }
            if ($this->finalIdentityFailure !== null) { throw $this->finalIdentityFailure; }
        }
        if (substr($path, -9) === '/device/0') {
            $payload = $this->business
                ? array(array('href' => '/power/0', 'rep' => array('rt' => array('oic.r.switch.binary'), 'value' => true)))
                : array(array('href' => '/information/vs/0', 'rep' => array('x.com.samsung.da.model' => 'MIM-H04EN')));
        } elseif ($path === '/oic/d') {
            $payload = $this->identity === '' ? array() : array('di' => $this->identity, 'n' => 'Synthetic module');
        } elseif ($path === '/oic/p') {
            $payload = array('mnmn' => 'Samsung', 'mnmo' => 'MIM-H04EN');
        } else {
            $payload = array();
        }
        return array(69, LocalThingsCbor::encode($payload));
    }
    public function post($pathSegments, $representation, $timeout = 15.0)
    {
        throw new RuntimeException('Recovery must never write an appliance resource');
    }
}
final class PskRecoveryClient extends LocalThingsDeviceClient
{
    public $scans = array();
    public $probe = array(5684 => array('kind' => 'hello_verify_request', 'responder_port' => 54023));
    public $probeFailure = null;
    protected function scanDtlsDiagnostic($host, $port)
    {
        $this->scans[] = array($host, $port);
        if ($this->probeFailure !== null) { throw $this->probeFailure; }
        return $this->probe;
    }
}
$counter = 0;
function pskRecoveryFixture($credential = true)
{
    global $root, $counter;
    $directory = $root . '/data/recovery-' . (++$counter);
    $store = new LocalThingsCertificateStore($directory);
    if ($credential) {
        (new LocalThingsOwnerPsk($store->dataDirectory()))->saveVerified('127.0.0.1', array(
            'owner_uuid' => '11234567-89ab-cdef-0123-456789abcdef',
            'device_uuid' => '01234567-89ab-cdef-0123-456789abcdef',
            'key' => str_repeat('19', 16),
        ));
    }
    $logs = array();
    $client = new PskRecoveryClient('', $store, '', new LocalThingsMapper(), function ($level, $message) use (&$logs) {
        $logs[] = $message;
    });
    $session = new PskRecoverySession();
    $cache = new ReflectionProperty('LocalThingsDeviceClient', 'sessionCache');
    @$cache->setAccessible(true);
    $cache->setValue($client, array(
        '127.0.0.1:54023:' . ($credential ? 'owner_psk' : 'certificate') => array('session' => $session),
    ));
    LocalThingsOcfDiagnostic::$ports = array();
    LocalThingsOcfDiagnostic::$failure = null;
    LocalThingsOcfDiagnostic::$calls = 0;
    return array($client, $session, &$logs);
}
$recover = new ReflectionMethod('LocalThingsDeviceClient', 'recoverRefreshEndpoint');
@$recover->setAccessible(true);
$context = array('auth_mode' => 'owner_psk', 'ocf_di' => '01234567-89ab-cdef-0123-456789abcdef');
$timeout = new RuntimeException('Session OwnerPSK impossible [ownerpsk_connect_timeout]');
function expectOriginalPskFailure($client, $context, $error)
{
    global $recover;
    try {
        $recover->invoke($client, '127.0.0.1', 38313, $context, $error);
    } catch (Throwable $actual) {
        checkPskRecovery($actual === $error, 'The original failure must be preserved');
        return;
    }
    throw new RuntimeException('Recovery unexpectedly accepted a candidate');
}

list($client, $session) = pskRecoveryFixture();
try {
    $snapshot = $recover->invoke($client, '127.0.0.1', 38313, $context, $timeout);
} catch (Throwable $error) {
    throw new RuntimeException('Missing fallback: public discovery returned no ports, but DTLS entry point identified 54023', 0, $error);
}
checkPskRecovery($snapshot['device']['port'] === 54023 && $snapshot['states'], 'A real mapped snapshot returns the validated port');
checkPskRecovery($client->scans === array(array('127.0.0.1', 5684)), 'One stateless entry-point probe only');
checkPskRecovery(in_array('/oic/d', $session->paths, true), 'Fresh identity is read before accepting a parent');

// Normal successful refresh and existing advertised-port recovery remain untouched.
list($client, $session) = pskRecoveryFixture();
$snapshot = $client->refresh('127.0.0.1', 54023, $context);
checkPskRecovery($client->scans === array() && LocalThingsOcfDiagnostic::$calls === 0, 'Healthy refresh must not discover or probe');
list($client, $session) = pskRecoveryFixture();
LocalThingsOcfDiagnostic::$ports = array(54023);
$snapshot = $recover->invoke($client, '127.0.0.1', 38313, $context, $timeout);
checkPskRecovery($client->scans === array(), 'Advertised recovery retains priority without a new probe');

foreach (array('certificate', LocalThingsDeviceClient::AUTH_READ_ONLY, 'legacy_token', '') as $mode) {
    list($client) = pskRecoveryFixture();
    expectOriginalPskFailure($client, array('auth_mode' => $mode), $timeout);
    checkPskRecovery($client->scans === array(), 'Other authentication modes must not enter this fallback');
}
foreach (array('ownerpsk_connect_auth_failed', 'ownerpsk_read_timeout', 'ownerpsk_rpc_timeout', 'arbitrary protocol failure') as $failure) {
    list($client) = pskRecoveryFixture();
    expectOriginalPskFailure($client, $context, new RuntimeException($failure));
    checkPskRecovery($client->scans === array(), 'Only handshake timeout/refusal authorizes the fallback');
}
list($client) = pskRecoveryFixture(false);
expectOriginalPskFailure($client, $context, $timeout);
checkPskRecovery($client->scans === array(), 'A stored credential is required');

foreach (array(
    array(5684 => array('kind' => 'no_response')),
    array(5684 => array('kind' => 'alert', 'alert' => 115, 'responder_port' => 54023)),
    array(5684 => array('kind' => 'hello_verify_request', 'responder_port' => 38313)),
    array(5684 => array('kind' => 'server_hello', 'responder_port' => 54023), 49155 => array('kind' => 'server_hello', 'responder_port' => 54024)),
) as $probe) {
    list($client, $session) = pskRecoveryFixture();
    $client->probe = $probe;
    expectOriginalPskFailure($client, $context, $timeout);
    checkPskRecovery(count($client->scans) === 1 && !$session->paths, 'Silent, refused, stale or ambiguous probes must not authenticate');
}
foreach (array('different_identity', 'missing_identity', 'no_business', 'read_refused') as $case) {
    list($client, $session) = pskRecoveryFixture();
    if ($case === 'different_identity') { $session->identity = '21234567-89ab-cdef-0123-456789abcdef'; }
    if ($case === 'missing_identity') { $session->identity = ''; }
    if ($case === 'no_business') { $session->business = false; }
    if ($case === 'read_refused') { $session->failure = new RuntimeException('ownerpsk_connect_auth_failed'); }
    expectOriginalPskFailure($client, $context, $timeout);
    checkPskRecovery($session->closed, 'Rejected recovery sessions must be evicted and closed');
    checkPskRecovery(count($client->scans) === 1, 'No recursive recovery after a rejected candidate');
}
list($client) = pskRecoveryFixture();
$client->probeFailure = new RuntimeException('Synthetic probe unavailable');
expectOriginalPskFailure($client, $context, $timeout);
list($client) = pskRecoveryFixture();
LocalThingsOcfDiagnostic::$failure = new RuntimeException('Synthetic discovery unavailable');
$snapshot = $recover->invoke($client, '127.0.0.1', 38313, $context, $timeout);
checkPskRecovery($snapshot['device']['port'] === 54023, 'Public discovery errors may also use the gated fallback');

list($client, $session) = pskRecoveryFixture();
$subContext = $context + array('subdevice_uuid' => '31234567-89ab-cdef-0123-456789abcdef', 'parent_device_id' => $context['ocf_di']);
$snapshot = $recover->invoke($client, '127.0.0.1', 38313, $subContext, $timeout);
checkPskRecovery(in_array('/' . $subContext['subdevice_uuid'] . '/device/0', $session->paths, true), 'Recovery preserves the subequipment namespace');
checkPskRecovery($snapshot['device']['subdevice_uuid'] === $subContext['subdevice_uuid'], 'Recovery preserves the subequipment identity');

list($client) = pskRecoveryFixture();
$cancel = new LocalThingsDiscoveryCancelled('Synthetic cancellation');
$client->probeFailure = $cancel;
try {
    $recover->invoke($client, '127.0.0.1', 38313, $context, $timeout);
    throw new RuntimeException('Cancellation was swallowed');
} catch (LocalThingsDiscoveryCancelled $actual) {
    checkPskRecovery($actual === $cancel, 'Probe cancellation propagates unchanged');
}
foreach (array('optional_deadline', 'optional_cancel', 'expired_after_read') as $case) {
    list($client, $session) = pskRecoveryFixture();
    $failure = $case === 'optional_cancel'
        ? new LocalThingsDiscoveryCancelled('Synthetic identity cancellation')
        : new LocalThingsOperationDeadlineExceeded('Synthetic identity deadline');
    $session->finalIdentityFailure = $case === 'expired_after_read' ? null : $failure;
    $session->expireAfterIdentity = $case === 'expired_after_read';
    try {
        try {
            $recover->invoke($client, '127.0.0.1', 38313, $context, $timeout);
            throw new RuntimeException('Identity cancellation/deadline wrongly accepted: ' . $case);
        } catch (LocalThingsDiscoveryCancelled $actual) {
            checkPskRecovery($case === 'optional_cancel' && $actual === $failure, 'Identity cancellation must propagate');
        } catch (LocalThingsOperationDeadlineExceeded $actual) {
            checkPskRecovery($case !== 'optional_cancel', 'Deadline must propagate, not become the original timeout');
        }
        checkPskRecovery($session->closed, 'A cancelled/expired recovery candidate must be evicted and closed');
    } finally {
        LocalThingsOperationDeadline::clear();
    }
}
echo "LocalThings gated OwnerPSK endpoint recovery: OK\n";
