<?php
/** Exercise the real mapper and command synchronizer against an in-memory equipment. */
$root = getenv('LOCALTHINGS_TEST_ROOT');
if (!$root || !is_dir($root . '/core/class') || realpath($root) === realpath(dirname(__DIR__, 3))) {
    throw new RuntimeException('Expected isolated sources');
}
function __($text, $file = null) { return $text; }
function checkClimate($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
class cmd {
    public static $commands = array();
    private $fields = array();
    private $config = array();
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
class eqLogic {
    public $type = 'airconditioner';
    public function getId() { return 1; }
    public function getCmd($type, $id = null) {
        if ($id !== null) { return cmd::$commands[$id] ?? null; }
        return array_values(array_filter(cmd::$commands, function ($c) use ($type) { return $c->getType() === $type; }));
    }
    public function getConfiguration($key, $default = '') { return $key === 'device_type' ? $this->type : $default; }
}
mkdir($root . '/plugins/localthings', 0700, true);
mkdir($root . '/core/php', 0700, true);
file_put_contents($root . '/core/php/core.inc.php', "<?php\n");
mkdir($root . '/plugins/localthings/core/class', 0700, true);
foreach (glob($root . '/core/class/*.php') as $file) {
    copy($file, $root . '/plugins/localthings/core/class/' . basename($file));
}
require_once $root . '/plugins/localthings/core/class/localthings.class.php';
$equipment = new localthings();
$sync = new ReflectionMethod('localthings', 'syncCommands');
if (PHP_VERSION_ID < 80100) { $sync->setAccessible(true); }
$mapper = new LocalThingsMapper();
$apply = function ($resources) use ($equipment, $sync, $mapper) {
    $sync->invoke(null, $equipment, $mapper->map($resources)['entities']);
};
$choices = array('Cool', 'Dry', 'Wind', 'Auto', 'Heat', 'HOMECARE_WIZARD_V2');
$standard = array('/mode/0' => array('modes' => array('Heat'), 'supportedModes' => $choices));
$vendor = array('/mode/vs/0' => array('x.com.samsung.da.modes' => array('Heat'), 'x.com.samsung.da.supportedModes' => $choices));
$apply($standard + $vendor);
checkClimate(count(cmd::$commands) === 2, 'Expected just one HVAC info/action pair on a new AC');
$action = $equipment->getCmd('action')[0];
checkClimate(strpos($action->getConfiguration('entityKey'), 'mode_vs_0_modes_') === 0
    && $action->getValue() === $equipment->getCmd('info')[0]->getId(), 'Prefer linked Samsung mode');
cmd::$commands = array();
$apply($standard);
$old = $equipment->getCmd('action')[0];
checkClimate(count(cmd::$commands) === 2 && $old->getIsVisible() && strpos($old->getConfiguration('listValue'), 'HOMECARE_') === false,
    'Keep a standalone selector but exclude metadata');
$oldId = $old->getId();
$apply($vendor + $standard);
checkClimate(count(cmd::$commands) === 4 && !$old->getIsVisible() && !$equipment->getCmd('info')[0]->getIsVisible()
    && cmd::$commands[$old->getLogicalId()]->getId() === $oldId, 'Hide the old pair without breaking scenario IDs');
$old->setIsVisible(1);
$apply($vendor + $standard);
checkClimate($old->getIsVisible(), 'Preserve an explicit visibility override');
$recipe = json_decode($old->getConfiguration('extra'), true)['recipe'];
$recipe['allowed'][] = 'HOMECARE_WIZARD_V2';
try {
    $mapper->buildWrite($recipe, 'HOMECARE_WIZARD_V2', $standard);
    throw new RuntimeException('Legacy action must not send a capability as a mode');
} catch (InvalidArgumentException $expected) {}
cmd::$commands = array();
$extra = $standard;
$extra['/mode/0']['supportedModes'][] = 'OtherMode';
$apply($extra + $vendor);
checkClimate(count(cmd::$commands) === 4, 'Keep genuinely different choices');
cmd::$commands = array();
$equipment->type = 'ehs';
$apply($standard + $vendor);
checkClimate(count(cmd::$commands) === 4, 'Never merge EHS circuits');
cmd::$commands = array();
$equipment->type = 'airconditioner';
$metadata = new localthingsCmd();
$metadata->setLogicalId('previous-label-selector');
$metadata->setConfiguration('entityKey', 'wind_strength_vs_0_modesName_96a2d79c');
$metadata->setConfiguration('managedByLocalThings', 1);
$metadata->setType('action');
$metadata->setIsVisible(1);
$metadata->save();
$apply(array('/wind/strength/vs/0' => array('x.com.samsung.da.modes' => '0',
    'x.com.samsung.da.supportedModes' => array('0', '2'), 'x.com.samsung.da.modesName' => array('Auto', 'Mid')),
    '/temperature/desired/0' => array('temperature' => 23)));
checkClimate(!$metadata->getIsVisible() && isset(cmd::$commands['previous-label-selector']), 'Hide legacy metadata, preserve ID');
$fan = array_values(array_filter($equipment->getCmd('action'), function ($cmd) {
    return strpos($cmd->getConfiguration('entityKey'), 'wind_strength_vs_0_modes_') === 0;
}))[0];
$id = $fan->getId();
$fan->setName('Modes (2)');
$fan->setConfiguration('generatedName', 'Modes');
$fan->setConfiguration('listValue', '2|Ma vitesse;0|0');
$fan->setConfiguration('generatedListValue', '0|0;2|2');
$apply(array('/wind/strength/vs/0' => array('x.com.samsung.da.modes' => '0',
    'x.com.samsung.da.supportedModes' => array('0', '2'), 'x.com.samsung.da.modesName' => array('Auto', 'Mid')),
    '/temperature/desired/0' => array('temperature' => 23)));
checkClimate($fan->getName() === 'Ventilation (2)' && $fan->getId() === $id
    && $fan->getConfiguration('listValue') === '2|Ma vitesse;0|Automatique', 'Refresh generated fan names without losing custom labels or order');
echo "LocalThings climate mode synchronization: OK\n";
