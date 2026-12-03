<?php

function __($text, $file = null) { return $text; }
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsProtocol.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsMapper.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsClient.php';

final class SubdeviceWriteSession extends LocalThingsSession
{
    public $requests = array();
    private $codes;

    public function __construct($codes)
    {
        $this->codes = array_values($codes);
    }

    public function put($pathSegments, $representation, $timeout = 15.0)
    {
        $this->requests[] = array('method' => 'put', 'href' => '/' . implode('/', (array) $pathSegments));
        if (!$this->codes) { throw new RuntimeException('Unexpected PUT'); }
        return array(array_shift($this->codes), '');
    }

    public function post($pathSegments, $representation, $timeout = 15.0)
    {
        $this->requests[] = array('method' => 'post', 'href' => '/' . implode('/', (array) $pathSegments));
        if (!$this->codes) { throw new RuntimeException('Unexpected POST'); }
        return array(array_shift($this->codes), '');
    }
}

$client = (new ReflectionClass('LocalThingsDeviceClient'))->newInstanceWithoutConstructor();
$method = new ReflectionMethod('LocalThingsDeviceClient', 'writeCommand');
@$method->setAccessible(true);
$uuid = '01234567-89ab-cdef-0123-456789abcdef';
$canonicalPath = array('mode', 'dhw', 'vs', '0');

$accepted = new SubdeviceWriteSession(array(68)); // 2.04 Changed
$result = $method->invoke($client, $accepted, 'post', $canonicalPath, $uuid, array('x.com.samsung.da.modes' => array('Eco')));
if ($accepted->requests !== array(array('method' => 'post', 'href' => '/' . $uuid . '/mode/dhw/vs/0'))) {
    throw new RuntimeException('A prefixed subdevice write must target its real on-wire href');
}
if (($result['code'] ?? null) !== 68
    || ($result['wire_path'] ?? null) !== array($uuid, 'mode', 'dhw', 'vs', '0')) {
    throw new RuntimeException('The actual prefixed POST path must be returned for verification');
}

foreach (array(128, 132, 160) as $code) { // 4.00, 4.04, 5.00
    $refused = new SubdeviceWriteSession(array($code));
    $result = $method->invoke($client, $refused, 'post', $canonicalPath, $uuid, array('x.com.samsung.da.modes' => array('Eco')));
    if ($refused->requests !== array(array('method' => 'post', 'href' => '/' . $uuid . '/mode/dhw/vs/0'))
        || ($result['code'] ?? null) !== $code) {
        throw new RuntimeException('A refused write must not switch method or namespace');
    }
}

$washer = new SubdeviceWriteSession(array(68));
$washerPath = array('washer', 'vs', '0');
$result = $method->invoke($client, $washer, 'post', $washerPath, '', array('x.com.samsung.da.rinseCycles' => '2'));
if ($washer->requests !== array(array('method' => 'post', 'href' => '/washer/vs/0'))
    || ($result['wire_path'] ?? null) !== $washerPath) {
    throw new RuntimeException('Washer writes must remain on CoAP POST');
}

// Exercise the real mapper shape, rather than a hand-built action.recipe.
$mapper = new LocalThingsMapper();
// A persisted EHS recipe can execute against a partial snapshot. The target href
// itself identifies the DHW decimal-string format even when sibling resources
// are absent. The actual reference transport uses POST, not its _async_put name.
$dhwWrite = $mapper->buildWrite(array(
    'href' => '/temperatures/dhw/vs/0',
    'field' => 'x.com.samsung.da.desired',
    'encoding' => 'numeric_string',
), 51, array());
if (($dhwWrite['method'] ?? '') !== 'post') {
    throw new RuntimeException('DHW temperature writes must use the reference CoAP POST contract');
}
if (($dhwWrite['body']['x.com.samsung.da.desired'] ?? null) !== '51.0') {
    throw new RuntimeException('DHW desired temperature must match the reference decimal string');
}
$decodedDhw = LocalThingsCbor::decode(LocalThingsCbor::encode($dhwWrite['body']));
if (($decodedDhw['x.com.samsung.da.desired'] ?? null) !== '51.0') {
    throw new RuntimeException('DHW desired must remain a decimal text string on the CBOR wire');
}

// Capture the actual CoAP frame from mapper -> client -> real session encoder.
// The synthetic ACK proves packet construction, not physical EHS acceptance.
$transport = new class extends LocalThingsDtlsClient {
    public $packets = array();
    private $frames = array();
    public function __construct() {}
    public function write($packet) {
        $request = LocalThingsCoap::parse($packet);
        $this->packets[] = $request;
        $this->frames[] = LocalThingsCoap::build(LocalThingsCoap::TYPE_ACK, 68,
            $request['message_id'], $request['token'], array(), '');
    }
    public function readFrame($timeout = 4.0) { return array_shift($this->frames); }
    public function close() {}
};
$session = new LocalThingsSession($transport);
$result = $method->invoke($client, $session, $dhwWrite['method'], $dhwWrite['path'], $uuid, $dhwWrite['body']);
if (count($transport->packets) !== 1 || $result['code'] !== 68) {
    throw new RuntimeException('DHW write must produce exactly one request');
}
$packet = $transport->packets[0];
$expectedOptions = array();
foreach (array($uuid, 'temperatures', 'dhw', 'vs', '0') as $segment) {
    $expectedOptions[] = array('number' => 11, 'value' => $segment);
}
$expectedOptions[] = array('number' => 12, 'value' => "\x3c");
$expectedOptions[] = array('number' => 17, 'value' => "\x3c");
if ($packet['code'] !== 0x02 || $packet['options'] !== $expectedOptions
    || LocalThingsCbor::decode($packet['payload']) !== array('x.com.samsung.da.desired' => '51.0')) {
    throw new RuntimeException('DHW wire contract must be POST UUID + CBOR decimal string, CF/Accept 60 and no query');
}
echo "OK: captured EHS CoAP POST (0x02), UUID path, desired text 51.0, CF/Accept 60, no query\n";
foreach (array(array(50, 51), array(50.0, 51.0), array('50.0', '51.0')) as $case) {
    $write = $mapper->buildWrite(array('href' => '/temperatures/dhw/vs/0',
        'field' => 'x.com.samsung.da.desired', 'encoding' => 'numeric_string'), 51,
        array('/temperatures/dhw/vs/0' => array('x.com.samsung.da.desired' => $case[0])));
    $beforeCount = count($transport->packets);
    $method->invoke($client, $session, $write['method'], $write['path'], $uuid, $write['body']);
    $packet = $transport->packets[$beforeCount];
    if (count($transport->packets) !== $beforeCount + 1 || $packet['code'] !== 0x02
        || $packet['options'] !== $expectedOptions
        || LocalThingsCbor::decode($packet['payload']) !== array('x.com.samsung.da.desired' => $case[1])) {
        throw new RuntimeException('The actual DHW CBOR packet must preserve numeric vs text target types');
    }
}
echo "OK: EHS wire target types match integer, float and text samples without a second write\n";

$partialResources = array('/timezone/vs/0' => array('value' => 'UTC'));
foreach (array('/power/dhw/vs/0', '/mode/dhw/vs/0', '/temperatures/dhw/vs/0',
    '/temperatures/zone2/indoor/vs/0') as $href) {
    $write = $mapper->buildWrite(array('href' => $href, 'field' => 'value'), 1, $partialResources);
    if ($write['method'] !== 'post') {
        throw new RuntimeException('Dedicated EHS path must not depend on sibling resources: ' . $href);
    }
}
foreach (array('/power/vs/0', '/mode/vs/0', '/temperatures/indoor/vs/0',
    '/washer/vs/0', '/course/vs/0') as $href) {
    $write = $mapper->buildWrite(array('href' => $href, 'field' => 'value'), 1, $partialResources);
    if ($write['method'] !== 'post') {
        throw new RuntimeException('Shared and washer resources must remain on POST: ' . $href);
    }
}

$resources = array(
    '/power/vs/0' => array('x.com.samsung.da.power' => 'On'),
    '/mode/dhw/vs/0' => array(
        'x.com.samsung.da.modes' => 'eco',
        'x.com.samsung.da.supportedModes' => array('eco', 'std'),
    ),
);
$mapped = $mapper->map($resources);
$beforeKeys = array_column($mapped['entities'], 'key');
$decorate = new ReflectionMethod('LocalThingsDeviceClient', 'decorateSubdeviceActions');
@$decorate->setAccessible(true);
$args = array(&$mapped['entities'], $uuid);
$decorate->invokeArgs(null, $args);
$actionCount = 0;
foreach ($mapped['entities'] as $entity) {
    foreach ($entity['actions'] as $action) {
        $recipe = $action['extra']['recipe'];
        if (($recipe['subdevice_uuid'] ?? '') !== $uuid) {
            throw new RuntimeException('Mapped subdevice actions lost the UUID in extra.recipe');
        }
        $write = $mapper->buildWrite($recipe, $action['fixed_value'] ?? 'eco', $resources);
        $session = new SubdeviceWriteSession(array(68));
        $result = $method->invoke($client, $session, $write['method'], $write['path'],
            $recipe['subdevice_uuid'], $write['body']);
        if (strpos($session->requests[0]['href'], '/' . $uuid . '/') !== 0) {
            throw new RuntimeException('A generated EHS action was routed to the parent namespace');
        }
        $actionCount++;
    }
}
if ($actionCount < 3 || $beforeKeys !== array_column($mapped['entities'], 'key')) {
    throw new RuntimeException('Decoration must preserve entity IDs and all generated actions');
}

// Exercise a complete cached-session action including readback and remapping.
$flowSession = new class($uuid, $resources) extends LocalThingsSession {
    public $paths = array();
    private $uuid;
    private $resources;
    public function __construct($uuid, $resources) { $this->uuid = $uuid; $this->resources = $resources; }
    public function isConnected() { return true; }
    public function localPort() { return 0; }
    public function close() {}
    public function get($pathSegments, $timeout = 25.0, $query = array()) {
        $path = '/' . implode('/', (array) $pathSegments);
        $this->paths[] = array('get', $path);
        if ($path === '/' . $this->uuid . '/device/0') {
            $batch = array();
            foreach ($this->resources as $href => $rep) {
                $batch[] = array('href' => '/' . $this->uuid . $href, 'rep' => $rep);
            }
            return array(69, LocalThingsCbor::encode($batch));
        }
        if ($path === '/' . $this->uuid . '/mode/dhw/vs/0') {
            return array(69, LocalThingsCbor::encode($this->resources['/mode/dhw/vs/0']));
        }
        throw new RuntimeException('Unexpected resource read');
    }
    public function post($pathSegments, $body, $timeout = 15.0) {
        $path = '/' . implode('/', (array) $pathSegments);
        $this->paths[] = array('post', $path);
        if ($path !== '/' . $this->uuid . '/mode/dhw/vs/0') {
            throw new RuntimeException('Write escaped the subdevice namespace');
        }
        $this->resources['/mode/dhw/vs/0'] = $body + $this->resources['/mode/dhw/vs/0'];
        return array(68, '');
    }
    public function put($pathSegments, $body, $timeout = 15.0) { throw new RuntimeException('EHS must not switch to PUT'); }
};
$property = new ReflectionProperty('LocalThingsDeviceClient', 'mapper');
if (PHP_VERSION_ID < 80100) { $property->setAccessible(true); }
$property->setValue($client, $mapper);
$cache = new ReflectionProperty('LocalThingsDeviceClient', 'sessionCache');
if (PHP_VERSION_ID < 80100) { $cache->setAccessible(true); }
$cache->setValue($client, array('127.0.0.1:5684:certificate' => array('session' => $flowSession, 'last_used' => microtime(true))));
$execute = new ReflectionMethod('LocalThingsDeviceClient', 'executeUnlocked');
@$execute->setAccessible(true);
$result = $execute->invoke($client, '127.0.0.1', 5684, array(
    'href' => '/mode/dhw/vs/0', 'field' => 'x.com.samsung.da.modes',
    'encoding' => 'same', 'subdevice_uuid' => $uuid,
), 'std', false);
foreach ($result['entities'] as $entity) {
    foreach ($entity['actions'] as $action) {
        if (($action['extra']['recipe']['subdevice_uuid'] ?? '') !== $uuid) {
            throw new RuntimeException('Post-write remapping lost the subdevice namespace');
        }
    }
}
if (!in_array(array('get', '/' . $uuid . '/mode/dhw/vs/0'), $flowSession->paths, true)) {
    throw new RuntimeException('Write verification must read the actual prefixed path');
}

// A 2.04 carrying an explicit business refusal is not acceptance, even when
// the requested value was already present before the write.
$refusalSession = new class($uuid) extends LocalThingsSession {
    public $writes = 0;
    public $verificationReads = 0;
    private $uuid;
    public function __construct($uuid) { $this->uuid = $uuid; }
    public function isConnected() { return true; }
    public function localPort() { return 0; }
    public function close() {}
    public function get($pathSegments, $timeout = 25.0, $query = array()) {
        $href = '/' . implode('/', (array) $pathSegments);
        $rep = array('x.com.samsung.da.desired' => 51, 'x.com.samsung.da.minimum' => 40,
            'x.com.samsung.da.maximum' => 63, 'x.com.samsung.da.increment' => 1);
        if ($href === '/' . $this->uuid . '/device/0') {
            return array(69, LocalThingsCbor::encode(array(array(
                'href' => '/' . $this->uuid . '/temperatures/dhw/vs/0', 'rep' => $rep))));
        }
        if ($href === '/' . $this->uuid . '/temperatures/dhw/vs/0') {
            $this->verificationReads++;
            return array(69, LocalThingsCbor::encode($rep));
        }
        throw new RuntimeException('Unexpected resource read');
    }
    public function post($pathSegments, $body, $timeout = 15.0) {
        $this->writes++;
        if ($pathSegments !== array($this->uuid, 'temperatures', 'dhw', 'vs', '0')) {
            throw new RuntimeException('Refused command lost its subdevice path');
        }
        return array(68, LocalThingsCbor::encode(array('controlResponse' => array(
            'result' => false, 'errorCode' => 'unsupported'))));
    }
    public function put($pathSegments, $body, $timeout = 15.0) {
        throw new RuntimeException('A business refusal must never trigger PUT');
    }
};
$cache->setValue($client, array('127.0.0.1:5684:certificate' => array(
    'session' => $refusalSession, 'last_used' => microtime(true))));
$refusal = null;
try {
    $execute->invoke($client, '127.0.0.1', 5684, array('href' => '/temperatures/dhw/vs/0',
        'field' => 'x.com.samsung.da.desired', 'encoding' => 'numeric_string',
        'subdevice_uuid' => $uuid), 51, false);
} catch (LocalThingsCommandRejectedException $exception) {
    $refusal = $exception->getMessage();
}
if ($refusal === null || strpos($refusal, 'controlResponse.result=false') === false
    || strpos($refusal, 'unsupported') === false) {
    throw new RuntimeException('An explicit application refusal must retain its reason instead of claiming acceptance');
}
if ($refusalSession->writes !== 1 || $refusalSession->verificationReads !== 0
    || ($cache->getValue($client)['127.0.0.1:5684:certificate']['session'] ?? null) !== $refusalSession) {
    throw new RuntimeException('Business refusal must preserve the live session without retry or acceptance verification');
}

echo "LocalThings CoAP POST contracts and generated UUID recipes: OK\n";
