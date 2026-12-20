<?php
/** Real probePort/snapshot mapper, synthetic PSK RPC and read-only sessions. */
$root = getenv('LOCALTHINGS_TEST_ROOT');
if (!is_string($root) || $root === '' || !is_dir($root . '/core/class')
    || realpath($root) === realpath(dirname(__DIR__, 3))) {
    throw new RuntimeException('LOCALTHINGS_TEST_ROOT must point to an isolated source copy');
}
function __($text, $file = null) { return $text; }
function checkCertificateRouting($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
mkdir($root . '/resources', 0700, true);
file_put_contents($root . '/resources/owner_psk_transport.py', <<<'PY'
import json, pathlib, sys
request = json.loads(sys.stdin.readline())
assert request['action'] == 'psk_probe' and request['host'] == '127.0.0.1'
with pathlib.Path(__file__).with_suffix('.calls').open('a') as calls:
    calls.write('probe\n')
print(json.dumps({'ok': True, 'result': {'carrier': 'psk', 'outcome': 'unknown_psk_identity', 'alert': 115}}), flush=True)
PY
);
require_once $root . '/core/class/LocalThingsProtocol.php';
require_once $root . '/core/class/LocalThingsMapper.php';
require_once $root . '/core/class/LocalThingsClient.php';
class CertificateRoutingSession extends LocalThingsSession
{
    public static $gets = array();
    private $connected = false;
    public function __construct() {}
    public function isConnected() { return $this->connected; }
    public function connect($timeout = 5.0) { $this->connected = true; }
    public function localPort() { return 12345; }
    public function close() { $this->connected = false; }
    public function get($pathSegments, $timeout = 25.0, $query = array())
    {
        $path = '/' . implode('/', (array) $pathSegments);
        self::$gets[] = $path;
        if ($path === '/device/0') {
            $payload = array(
                array('href' => '/power/0', 'rep' => array('rt' => array('oic.r.switch.binary'), 'value' => true)),
                array('href' => '/airflow/0', 'rep' => array('speed' => 3)),
                array('href' => '/airflow/vs/0', 'rep' => array('x.com.samsung.da.speedLevel' => '3')),
                array('href' => '/temperature/desired/0', 'rep' => array('temperature' => 22)),
                array('href' => '/mode/vs/0', 'rep' => array('x.com.samsung.da.modes' => array('Heat'),
                    'x.com.samsung.da.supportedModes' => array('Cool', 'Dry', 'Wind', 'Auto', 'Heat'))),
            );
        } elseif ($path === '/oic/d') {
            $payload = array('di' => '01234567-89ab-cdef-0123-456789abcdef', 'n' => 'Synthetic dual-auth AC');
        } elseif ($path === '/oic/p') {
            $payload = array('mnmn' => 'Samsung', 'mnmo' => 'ARTIK051_KRAC_18K');
        } else { $payload = array(); }
        return array(69, LocalThingsCbor::encode($payload));
    }
    public function post($pathSegments, $representation, $timeout = 15.0)
    {
        throw new RuntimeException('Discovery must never write an appliance resource');
    }
}
class CertificateRoutingClient extends LocalThingsDeviceClient
{
    public $sessions = 0;
    protected function createSession($host, $port, $readOnly = false)
    {
        $this->sessions++;
        return new CertificateRoutingSession();
    }
    public function probeEndpoint() { return $this->probePort('127.0.0.1', 49155, 1.0, false); }
}
class RetryRoutingSession extends CertificateRoutingSession
{
    public static $connects = 0;
    public function connect($timeout = 5.0)
    {
        if (self::$connects === 0) {
            self::$connects++;
            throw new RuntimeException('SSL_connect: ... write:errno=111');
        }
        self::$connects++;
        parent::connect($timeout);
    }
}
class RetryRoutingClient extends CertificateRoutingClient
{
    protected function createSession($host, $port, $readOnly = false)
    {
        return new RetryRoutingSession();
    }
}
class CoapNoResponseSession extends CertificateRoutingSession
{
    public static $connects = 0;
    public function connect($timeout = 5.0)
    {
        self::$connects++;
        throw new RuntimeException('Pas de réponse, retransmission');
    }
}
class CoapNoResponseClient extends CertificateRoutingClient
{
    protected function createSession($host, $port, $readOnly = false)
    {
        return new CoapNoResponseSession();
    }
}
$store = new LocalThingsCertificateStore($root . '/data/routing');
file_put_contents($store->caCertificatePath(), 'synthetic public CA');
$store->rememberCertificateAccess('127.0.0.1', 49155);
$client = new CertificateRoutingClient('', $store, '', new LocalThingsMapper());
try {
    $snapshot = $client->probeEndpoint();
} catch (Throwable $error) {
    throw new RuntimeException('A recently authorized certificate must bypass PSK exclusion: ' . $error->getMessage());
}
checkCertificateRouting(!is_file($root . '/resources/owner_psk_transport.calls'), 'Verified certificate must skip the PSK preflight entirely');
checkCertificateRouting($client->sessions === 1 && count($snapshot['entities']) > 0, 'Discovery still requires real business snapshot mapping');
checkCertificateRouting(in_array('/device/0', CertificateRoutingSession::$gets, true), 'Business resource is read before accepting a device');
$fan = array_values(array_filter($snapshot['entities'], function ($entity) {
    return ($entity['actions'][0]['extra']['recipe']['encoding'] ?? '') === 'airflow_level';
}));
checkCertificateRouting(count($fan) === 1, 'AC fan must work on real snapshots without the filtered /information resource');
$write = (new LocalThingsMapper())->buildWrite($fan[0]['actions'][0]['extra']['recipe'], '2', $snapshot['resources']);
checkCertificateRouting($write['body'] === array('x.com.samsung.da.speedLevel' => '2'), 'Fan speed keeps its string encoding');
$store->clearCertificateAccess('127.0.0.1', 49155);
CertificateRoutingSession::$gets = array();
$client = new CertificateRoutingClient('', $store, '', new LocalThingsMapper());
$snapshot = $client->probeEndpoint();
checkCertificateRouting($client->sessions === 1, 'Unverified PSK carrier must still try the certificate by default');
checkCertificateRouting(in_array('/device/0', CertificateRoutingSession::$gets, true),
    'Business resource must be read after an unverified PSK carrier');
checkCertificateRouting(!is_file($root . '/resources/owner_psk_transport.calls')
    || filesize($root . '/resources/owner_psk_transport.calls') > 0,
    'PSK safety probe may still run as a diagnostic');

RetryRoutingSession::$connects = 0;
CertificateRoutingSession::$gets = array();
$retryStore = new LocalThingsCertificateStore($root . '/data/retry');
file_put_contents($retryStore->caCertificatePath(), 'synthetic public CA');
$retryClient = new RetryRoutingClient('', $retryStore, '', new LocalThingsMapper());
$retrySnapshot = $retryClient->probeEndpoint();
checkCertificateRouting(RetryRoutingSession::$connects === 2, 'Transient DTLS failure must retry before failing');
checkCertificateRouting(count($retrySnapshot['entities']) > 0, 'Retry still requires a business snapshot');
checkCertificateRouting(in_array('/device/0', RetryRoutingSession::$gets, true),
    'Retry still reads business resources');

CoapNoResponseSession::$connects = 0;
$noRetryStore = new LocalThingsCertificateStore($root . '/data/no-retry');
file_put_contents($noRetryStore->caCertificatePath(), 'synthetic public CA');
$noRetryClient = new CoapNoResponseClient('', $noRetryStore, '', new LocalThingsMapper());
$noRetryThrew = false;
try {
    $noRetryClient->probeEndpoint();
} catch (Throwable $error) {
    $noRetryThrew = true;
}
checkCertificateRouting($noRetryThrew && CoapNoResponseSession::$connects === 1,
    'CoAP retransmission must not be retried as a DTLS failure');
echo "Certificate/PSK discovery routing: OK\n";
