<?php
function __($message, $file = null) { return $message; }
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsProtocol.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsMapper.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsClient.php';
$session = new class extends LocalThingsSession {
    public $code = 69;
    public $closed = false;
    public function __construct() {}
    public function isConnected() { return true; }
    public function localPort() { return 12345; }
    public function close() { $this->closed = true; }
    public function get($pathSegments, $timeout = 25.0, $query = array()) {
        return array($this->code, $this->code === 69 ? LocalThingsCbor::encode(array(
            array('href' => '/power/0', 'rep' => array('value' => true)),
        )) : '');
    }
};
$reflection = new ReflectionClass('LocalThingsDeviceClient');
$client = $reflection->newInstanceWithoutConstructor();
$messages = array();
foreach (array('mapper' => new LocalThingsMapper(),
    'logger' => function ($level, $message) use (&$messages) { $messages[] = array($level, $message); },
    'sessionCache' => array('127.0.0.1:12345:certificate' => array('session' => $session))) as $name => $value) {
    $property = $reflection->getProperty($name);
    @$property->setAccessible(true);
    $property->setValue($client, $value);
}
$read = $reflection->getMethod('readSnapshot');
@$read->setAccessible(true);
$snapshot = $read->invoke($client, '127.0.0.1', 12345, 1.0, false,
    array('device_id' => 'synthetic-device', 'device_type' => 'refrigerator', 'model' => 'test'));
if (!$snapshot['device']['connected'] || $session->closed) {
    throw new RuntimeException('Changing log levels must not change refresh success or maintained session reuse');
}
foreach ($messages as $entry) {
    if ($entry[0] !== 'debug') {
        throw new RuntimeException('Successful cached routine polling must be DEBUG only: ' . $entry[1]);
    }
}
$messages = array();
$session->code = 132;
$resources = $reflection->getMethod('readResources');
@$resources->setAccessible(true);
try { $resources->invoke($client, $session); } catch (RuntimeException $exception) {}
$failures = array_filter($messages, function ($entry) {
    return $entry[0] === 'info' && strpos($entry[1], '[CoAP] GET /device/0 -> 4.04') !== false;
});
if (!$failures) { throw new RuntimeException('A refused CoAP read must remain visible at INFO'); }
echo "LocalThings routine refresh log levels and error visibility: OK\n";
