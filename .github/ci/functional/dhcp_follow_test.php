<?php
/** Run a DHCP move through refreshDirect, with an isolated store and simulated OCF responders. */
$root = getenv('LOCALTHINGS_TEST_ROOT');
if (!$root || !is_dir($root . '/core/class') || realpath($root) === realpath(dirname(__DIR__, 3))) {
    throw new RuntimeException('Expected isolated sources');
}
function __($text, $file = null) { return $text; }
function checkMove($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
class cmd {
    public static $commands = array();
    private $fields = array();
    private $config = array();
    public function execCmd() { return 1; }
    public function __call($method, $args) {
        $field = substr($method, 3);
        if (substr($method, 0, 3) === 'get') { return $this->fields[$field] ?? ''; }
        if (substr($method, 0, 3) !== 'set') { throw new RuntimeException($method); }
        $this->fields[$field] = $args[0];
    }
    public function setConfiguration($key, $value) { $this->config[$key] = $value; }
    public function getConfiguration($key, $default = '') { return $this->config[$key] ?? $default; }
    public function save() {
        if (!$this->getId()) { $this->setId(count(self::$commands) + 1); }
        self::$commands[$this->getLogicalId()] = $this;
    }
}
class config {
    public static function byKey($key, $plugin = '', $default = '') {
        return $key === 'discovery_networks' ? '192.0.2.0/24' : ($key === 'inventoryRefreshInterval' ? 0 : $default);
    }
}
class log {
    public static $messages = array();
    public static function add($name, $level, $message) { self::$messages[] = $message; }
}
class eqLogic {
    public static $saved = array();
    public $configuration = array('device_id' => 'test-device', 'ocf_di' => 'test-device',
        'host' => '192.0.2.5', 'port' => 49155, 'auth_mode' => 'certificate');
    public static function byType($type, $enabled = false) { return array_map(function ($eq) { return clone $eq; }, self::$saved); }
    public static function byTypeAndSearchConfiguration($type, $filter) {
        return array_filter(self::byType($type), function ($eq) use ($filter) {
            return $eq->getConfiguration(key($filter)) === reset($filter);
        });
    }
    public $id = 1;
    public function getId() { return $this->id; }
    public function getName() { return 'Test'; }
    public function getHumanName() { return 'Test'; }
    public function getCmd($type, $id = null) {
        if ($id !== null) { return cmd::$commands[$id] ?? null; }
        return array_values(array_filter(cmd::$commands, function ($c) use ($type) { return $c->getType() === $type; }));
    }
    public function getConfiguration($key, $default = '') { return $this->configuration[$key] ?? $default; }
    public function setConfiguration($key, $value) { $this->configuration[$key] = $value; }
    public function checkAndUpdateCmd($cmd, $value, $repeat = false) {}
    public function save($direct = false) { self::$saved[$this->id] = clone $this; }
}
class LocalThingsOcfDiagnostic {
    public static $ip = '192.0.2.8';
    public function __construct($host) {}
    public function discoverPortsForIdentity($di, $logger) { return array(); }
    public function discoverPorts($logger) { return array(); }
    public function discoverHostByDi($di, $logger) { return array('ip' => self::$ip, 'ports' => array(49154)); }
}
mkdir($root . '/plugins/localthings', 0700, true);
mkdir($root . '/core/php', 0700, true);
file_put_contents($root . '/core/php/core.inc.php', "<?php\n");
mkdir($root . '/plugins/localthings/core/class', 0700, true);
foreach (glob($root . '/core/class/*.php') as $file) {
    if (basename($file) === 'LocalThingsOcfDiagnostic.php') { continue; }
    copy($file, $root . '/plugins/localthings/core/class/' . basename($file));
}
file_put_contents($root . '/plugins/localthings/core/class/LocalThingsOcfDiagnostic.php', "<?php\n");
require_once $root . '/plugins/localthings/core/class/localthings.class.php';
class MovedSession extends LocalThingsSession {
    public $di = 'test-device';
    public $closed = false;
    public $business = true;
    public $child = '';
    public $paths = array();
    public $expired = false;
    public function __construct() {}
    public function isConnected() { return !$this->closed; }
    public function close() { $this->closed = true; }
    public function get($pathSegments, $timeout = 25.0, $query = array()) {
        $path = '/' . implode('/', (array) $pathSegments);
        $this->paths[] = $path;
        $payload = array();
        if ($this->child !== '' && $path === '/' . $this->child . '/device/0') {
            $payload = array(array('href' => '/power/0', 'rep' => array('value' => true)));
        } elseif ($path === '/device/0') {
            $payload = array(array('href' => $this->business ? '/power/0' : '/configuration/vs/0', 'rep' => array('value' => true)));
            if ($this->child !== '') {
                $payload[] = array('href' => '/subdevices/vs/0', 'rep' => array('x.com.samsung.da.subdeviceIdList' => array($this->child)));
            }
        } elseif ($path === '/oic/d') { $payload = array('di' => $this->di); }
        if ($path === '/oic/res' && $this->expired) { throw new LocalThingsOperationDeadlineExceeded('expired'); }
        return array(69, LocalThingsCbor::encode($payload));
    }
    public function post($pathSegments, $representation, $timeout = 15.0) { throw new LogicException('Unexpected write'); }
}
class MoveClient extends LocalThingsDeviceClient {
    public $candidate;
    public $opens = 0;
    public $pskOpens = 0;
    public $refreshes = 0;
    protected function createOwnerPskSession($host, $port, array $credential) {
        $this->pskOpens++;
        checkMove($host === '192.0.2.8' && $port === 49154 && $credential['device_uuid'] === '01234567-89ab-cdef-0123-456789abcdef', 'Wrong PSK binding');
        return $this->candidate;
    }
    public function refresh($host, $port, $knownDevice = array()) {
        $this->refreshes++;
        if ($host === '192.0.2.5') { throw new RuntimeException('Old address offline'); }
        throw new RuntimeException('A light read is not sufficient to verify a DHCP candidate');
    }
    protected function createSession($host, $port, $readOnly = false) {
        $this->opens++;
        return $this->candidate;
    }
}
$daemon = new ReflectionProperty('localthings', 'daemonDeviceClient');
if (PHP_VERSION_ID < 80100) { $daemon->setAccessible(true); }
foreach (array('wrong', 'missing', 'metadata', 'outside', 'psk-missing', 'ok') as $case) {
    $client = new MoveClient('', new LocalThingsCertificateStore($root . '/data/' . $case), '');
    $client->candidate = new MovedSession();
    $daemon->setValue(null, $client);
    $eq = new localthings();
    $eq->save();
    LocalThingsOcfDiagnostic::$ip = $case === 'outside' ? '198.51.100.10' : '192.0.2.8';
    if ($case === 'wrong') { $client->candidate->di = 'other-device'; }
    if ($case === 'missing') { $client->candidate->di = ''; }
    if ($case === 'metadata') { $client->candidate->business = false; }
    if ($case === 'psk-missing') { $eq->setConfiguration('auth_mode', 'owner_psk'); $eq->save(); }
    $error = null;
    try { $eq->refreshDirect(); } catch (RuntimeException $exception) { $error = $exception; }
    $saved = eqLogic::$saved[1];
    if ($case === 'ok') {
        checkMove(!$error && $saved->getConfiguration('host') === '192.0.2.8'
            && $saved->getConfiguration('port') === 49154 && $client->opens === 1, 'Verified DHCP move must be persisted');
    } else {
        checkMove($error && $saved->getConfiguration('host') === '192.0.2.5'
            && $saved->getConfiguration('port') === 49155, 'Unverified DHCP move persisted: ' . $case);
        checkMove($client->opens === 0 || $client->candidate->closed, 'Rejected session must be discarded');
        if (in_array($case, array('outside', 'psk-missing'), true)) {
            checkMove($client->opens === 0, 'Do not try another network or downgrade OwnerPSK');
        }
    }
}
// An IP was reassigned while the known device was identified by its DI, not its old logical ID.
$other = new localthings();
$other->id = 2;
$other->setConfiguration('device_id', 'other');
$other->setConfiguration('ocf_di', 'other');
$other->setConfiguration('host', '192.0.2.42');
$other->save();
$registered = localthings::registerSnapshot(array('device' => array('host' => '192.0.2.42', 'port' => 49155,
    'device_id' => 'new-serial', 'ocf_di' => 'test-device', 'di_verified' => true)));
checkMove($registered['id'] === 1 && eqLogic::$saved[2]->getConfiguration('device_id') === 'other',
    'Stable identity must win over a reassigned IP');

// A PAC and its EHS zone share a module. Only a fresh authenticated read may
// rebind the previously provisioned module; never try a certificate or other key.
$di = '01234567-89ab-cdef-0123-456789abcdef';
$child = '31234567-89ab-cdef-0123-456789abcdef';
foreach (array('different', 'no-state', 'collision', 'expired', 'verified') as $case) {
    $dir = $root . '/data/psk-' . $case;
    $store = new LocalThingsOwnerPsk($dir);
    $credential = LocalThingsOwnerPsk::validate(array('device_uuid' => $di, 'owner_uuid' => '11234567-89ab-cdef-0123-456789abcdef',
        'key' => bin2hex(random_bytes(16)), 'profile' => 'peer'));
    $store->saveVerified('192.0.2.5', $credential);
    if ($case === 'collision') {
        $store->saveVerified('192.0.2.8', array_merge($credential, array('device_uuid' => $child)));
    }
    $client = new MoveClient('', new LocalThingsCertificateStore($dir), '');
    $client->candidate = new MovedSession();
    $client->candidate->di = $case === 'different' ? $child : $di;
    $client->candidate->business = $case !== 'no-state';
    $client->candidate->expired = $case === 'expired';
    if ($case === 'verified') { $client->candidate->child = $child; }
    $daemon->setValue(null, $client);
    eqLogic::$saved = cmd::$commands = array();
    $eq = new localthings();
    $eq->setConfiguration('device_id', 'module');
    $eq->setConfiguration('ocf_di', $di);
    $eq->setConfiguration('auth_mode', 'owner_psk');
    $eq->save();
    $zone = clone $eq;
    $zone->id = 2;
    $zone->setConfiguration('ocf_di', '');
    $zone->setConfiguration('device_id', 'module:' . $child);
    $zone->setConfiguration('parent_device_id', 'module');
    $zone->setConfiguration('subdevice_uuid', $child);
    $zone->save();
    $error = null;
    try {
        if ($case === 'verified') { localthings::pollDirect(); }
        else { $eq->refreshDirect(); }
    } catch (RuntimeException $e) { $error = $e; }
    checkMove($client->opens === 0, 'OwnerPSK recovery cannot downgrade to certificate');
    checkMove($client->pskOpens === ($case === 'collision' ? 0 : 1), 'Use only the bound PSK for a move: ' . $case);
    if ($case === 'verified') {
        checkMove($client->refreshes === 1, 'Do not poll a migrated child from the stale pre-move list');
        checkMove(!$error && $store->load('192.0.2.8') === $credential && $store->load('192.0.2.5') === null, 'Verified binding follows the module');
        checkMove(count(eqLogic::$saved) === 2 && in_array('/' . $child . '/device/0', $client->candidate->paths, true), 'Verify zone namespace');
        foreach (eqLogic::$saved as $saved) {
            checkMove($saved->getConfiguration('host') === '192.0.2.8' && $saved->getConfiguration('port') === 49154
                && $saved->getConfiguration('auth_mode') === 'owner_psk', 'Parent and verified zone retain PSK');
        }
    } else {
        checkMove($error && $store->load('192.0.2.5') === $credential && eqLogic::$saved[1]->getConfiguration('host') === '192.0.2.5', 'Failed migration must keep original binding: ' . $case);
        checkMove(($store->load('192.0.2.8')['device_uuid'] ?? '') === ($case === 'collision' ? $child : ''), 'No other binding changed');
        if ($case === 'expired') { checkMove($error instanceof LocalThingsOperationDeadlineExceeded, 'Do not swallow expiry'); }
    }
    checkMove(strpos(implode(' ', log::$messages), $credential['key']) === false, 'No credential in logs');
}
class ReassignedAddressClient extends LocalThingsDeviceClient {
    public $sessions = array();
    protected function createSession($host, $port, $readOnly = false) {
        $session = new MovedSession();
        $session->di = $host === '192.0.2.5' ? 'different-device' : 'test-device';
        $this->sessions[] = $session;
        return $session;
    }
}
eqLogic::$saved = cmd::$commands = array();
$client = new ReassignedAddressClient('', new LocalThingsCertificateStore($root . '/data/reused-ip'), '');
$daemon->setValue(null, $client);
$eq = new localthings();
$eq->save();
$eq->refreshDirect();
checkMove(eqLogic::$saved[1]->getConfiguration('host') === '192.0.2.8' && $client->sessions[0]->closed,
    'An AC answering on the previous IP must not impersonate the expected AC');
$saved = eqLogic::$saved[1];
$saved->refreshDirect();
$saved->refreshDirect();
$live = end($client->sessions);
checkMove(count(array_keys($live->paths, '/oic/d', true)) === 1 && count(array_keys($live->paths, '/device/0', true)) === 2,
    'Check the certificate endpoint once per session, not once per poll');
try {
    $client->execute('192.0.2.5', 49155, array('href' => '/power/0', 'field' => 'value', 'encoding' => 'bool',
        'expected_di' => 'test-device', 'auth_mode' => 'certificate'), true, true);
    throw new LogicException('Unexpected write success');
} catch (RuntimeException $error) {
    checkMove(end($client->sessions)->paths === array('/oic/d'), 'Check identity before attempting a write to a stale IP');
}
$daemon->setValue(null, null);
echo "LocalThings DHCP identity and persistence: OK\n";
