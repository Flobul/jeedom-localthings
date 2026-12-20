<?php

if (!function_exists('__')) {
    function __($message, $file = null) { return $message; }
}
class eqLogic {}
class jeedom {
    public static $testRuntime;
    public static function getTmpFolder($plugin) {
        if (!self::$testRuntime) { throw new RuntimeException('An explicit test runtime is required'); }
        return self::$testRuntime;
    }
}
class cmd {
    private $testSubtype = '';
    private $testId = 0;
    private $testValueCommand;
    public function configureTestCommand($subtype, $id, $valueCommand) {
        $this->testSubtype = $subtype;
        $this->testId = $id;
        $this->testValueCommand = $valueCommand;
    }
    public function getSubType() { return $this->testSubtype; }
    public function getId() { return $this->testId; }
    public function getCmdValue() { return $this->testValueCommand; }
    public $routingEquipment;
    public $testConfiguration = array();
    public function getType() { return 'action'; }
    public function getEqLogic() { return $this->routingEquipment; }
    public function getConfiguration($key, $default = '') { return $this->testConfiguration[$key] ?? $default; }
}
class event {
    public static $events = array();
    public static function add($name, $payload) { self::$events[] = array($name, $payload); }
}

$repositoryRoot = dirname(__DIR__, 3);
$sandbox = sys_get_temp_dir() . '/localthings-ac-commands-' . bin2hex(random_bytes(6));
$pluginClassPath = $sandbox . '/plugins/localthings/core/class';
$corePhpPath = $sandbox . '/core/php';

function assertAcCommand($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

if (!mkdir($pluginClassPath, 0700, true) || !mkdir($corePhpPath, 0700, true)) {
    throw new RuntimeException('Unable to create AC command test sandbox');
}

try {
    foreach (glob($repositoryRoot . '/core/class/*.php') ?: array() as $source) {
        if (!copy($source, $pluginClassPath . '/' . basename($source))) {
            throw new RuntimeException('Unable to copy ' . basename($source));
        }
    }
    file_put_contents($corePhpPath . '/core.inc.php', "<?php\n");
    jeedom::$testRuntime = $sandbox . '/runtime';
    require_once $pluginClassPath . '/localthings.class.php';

    $ipcEquipment = new class extends localthings {
        public $connected = 1;
        public $configuration = array('last_refresh' => 123, 'offline_retry_failures' => 2);
        public function getConfiguration($key, $default = '') { return $this->configuration[$key] ?? $default; }
        public function setConfiguration($key, $value) { $this->configuration[$key] = $value; }
        public function checkAndUpdateCmd($logicalId, $value) {
            if ($logicalId === 'connected') { $this->connected = $value; }
        }
        public function save($direct = false) {}
        public function getId() { return 73; }
    };
    $ipcEquipment->recordCommunicationFailure(new LocalThingsDaemonTimeoutException());
    assertAcCommand($ipcEquipment->connected === 1,
        'An IPC timeout must not mark a working appliance offline');
    assertAcCommand($ipcEquipment->configuration['offline_retry_failures'] === 2
        && $ipcEquipment->configuration['last_refresh'] === 123,
        'IPC incidents must not alter appliance retry counters or polling schedule');
    foreach (array(
        new LocalThingsDaemonUnavailableException('Synthetic lost IPC response'),
        new LocalThingsDaemonRemoteException('Synthetic queue expiry', 'DEADLINE_EXCEEDED', true, 'ipc'),
        new LocalThingsDaemonRemoteException('Synthetic discovery lease', 'DISCOVERY_BUSY', true, 'discovery'),
        new LocalThingsDaemonRemoteException('Synthetic invalid command', 'COMMAND_NOT_FOUND', false, 'validation'),
        new LocalThingsOperationDeadlineExceeded('Synthetic active deadline'),
        new LocalThingsDiscoveryCancelled('Synthetic cancellation'),
    ) as $incident) {
        $ipcEquipment->recordCommunicationFailure($incident);
        assertAcCommand($ipcEquipment->connected === 1
            && $ipcEquipment->configuration['offline_retry_failures'] === 2
            && $ipcEquipment->configuration['last_refresh'] === 123,
            'Local control-flow incidents must preserve device availability and retry scheduling');
        assertAcCommand($ipcEquipment->configuration['last_error'] === $incident->getMessage(),
            'The IPC incident must remain visible, not be converted into success');
    }
    try { $ipcEquipment->refresh(); } catch (LocalThingsDaemonUnavailableException $expected) {}
    assertAcCommand($ipcEquipment->connected === 1, 'Real refresh IPC failure must preserve its exception type');
    $ipcCommand = new localthingsCmd();
    $ipcCommand->routingEquipment = $ipcEquipment;
    try { $ipcCommand->execute(); } catch (LocalThingsDaemonUnavailableException $expected) {}
    assertAcCommand($ipcEquipment->connected === 1, 'Real action IPC failure must preserve its exception type');
    $ipcEquipment->recordCommunicationFailure(new RuntimeException('Synthetic genuine DTLS connection failure'));
    assertAcCommand($ipcEquipment->connected === 0 && $ipcEquipment->configuration['offline_retry_failures'] === 3,
        'Genuine appliance communication failures must still mark offline and arm retry backoff');

    // Replay an already-installed action whose old generated recipe lacks UUID.
    $captureClient = new class extends LocalThingsDeviceClient {
        public $lastRecipe;
        public function __construct() {}
        public function execute($host, $port, $recipe, $value, $bypassRemoteControl = false) {
            $this->lastRecipe = $recipe;
            return array('success' => true);
        }
    };
    $daemonClient = new ReflectionProperty('localthings', 'daemonDeviceClient');
    if (PHP_VERSION_ID < 80100) { $daemonClient->setAccessible(true); }
    $daemonClient->setValue(null, $captureClient);
    $uuid = '01234567-89ab-cdef-0123-456789abcdef';
    $equipment = new class($uuid) {
        public $uuid;
        public $applied = false;
        public function __construct($uuid) { $this->uuid = $uuid; }
        public function getConfiguration($key, $default = '') {
            $values = array('subdevice_uuid' => $this->uuid, 'device_type' => 'ehs',
                'host' => '127.0.0.1', 'port' => 5684);
            return $values[$key] ?? $default;
        }
        public function getCmd($type, $id = '') {
            if ($id === 'connected') { return new class { public function execCmd() { return 1; } }; }
            return array();
        }
        public function applyCommandResult($result) { $this->applied = true; }
    };
    $existingAction = new localthingsCmd();
    $existingAction->configureTestCommand('select', 42, null);
    $existingAction->routingEquipment = $equipment;
    $existingAction->testConfiguration = array('extra' => json_encode(array('recipe' => array(
        'href' => '/mode/dhw/vs/0', 'field' => 'x.com.samsung.da.modes', 'encoding' => 'same',
    ))), 'listValue' => 'eco|Éco;std|Standard');
    $existingAction->executeDirect(array('select' => 'eco'));
    assertAcCommand(($captureClient->lastRecipe['subdevice_uuid'] ?? '') === $uuid,
        'Existing actions must inherit their equipment UUID without recreation');
    assertAcCommand($equipment->applied, 'Successful action results must still be applied');
    $equipment->uuid = '';
    $existingAction->testConfiguration['extra'] = json_encode(array('recipe' => array(
        'href' => '/mode/vs/0', 'field' => 'x.com.samsung.da.modes', 'encoding' => 'same',
        'subdevice_uuid' => $uuid,
    )));
    $existingAction->executeDirect(array('select' => 'eco'));
    assertAcCommand(($captureClient->lastRecipe['subdevice_uuid'] ?? 'missing') === '',
        'A parent equipment must never inherit a stale UUID from its recipe');
    $daemonClient->setValue(null, null);

    $merge = new ReflectionMethod('localthings', 'mergeListValueOrder');
    $merged = $merge->invoke(null,
        'Cool|Frais;Quiet|Silencieux;CustomMode|Mon mode',
        'Cool|Frais;Dry|Déshumidification;Quiet|Quiet',
        ''
    );
    assertAcCommand(
        $merged === 'Cool|Frais;Quiet|Silencieux;CustomMode|Mon mode;Dry|Déshumidification',
        'First synchronization must preserve custom values, labels and ordering'
    );
    $merged = $merge->invoke(null,
        'Cool|Frais;Quiet|Silencieux;CustomMode|Mon mode',
        'Cool|Frais;Dry|Déshumidification',
        'Cool|Frais;Quiet|Quiet'
    );
    assertAcCommand(
        $merged === 'Cool|Frais;CustomMode|Mon mode;Dry|Déshumidification',
        'Removed generated values must be pruned while custom values remain'
    );

    $allowedValues = new ReflectionMethod('localthings', 'commandAllowedValues');
    $recipe = array('encoding' => 'option_token', 'allowed' => array('Off', 'Quiet'));
    assertAcCommand(
        $allowedValues->invoke(null, $recipe, 'Off|Désactivé;Quiet|Silencieux;Custom|Mon mode') === array('Off', 'Quiet', 'Custom'),
        'Custom values kept in the action list must remain executable'
    );
    assertAcCommand(
        $allowedValues->invoke(null, $recipe, '') === array('Off', 'Quiet'),
        'The generated allow-list must still apply without custom values'
    );
    assertAcCommand(
        $allowedValues->invoke(null, array('encoding' => 'option_token', 'allowed' => array('180', '300')), 'x|y|z') === array('180', '300'),
        'Malformed custom list entries must be ignored'
    );

    $preserveValue = new ReflectionMethod('localthings', 'preserveGeneratedValue');
    assertAcCommand(
        $preserveValue->invoke(null, 'Mon libellé', 'Nouveau libellé', 'Ancien libellé') === 'Mon libellé',
        'User-customized command metadata must survive synchronization'
    );
    assertAcCommand(
        $preserveValue->invoke(null, 'Ancien libellé', 'Nouveau libellé', 'Ancien libellé') === 'Nouveau libellé',
        'Untouched generated command metadata must follow mapper updates'
    );
    $shouldRemove = new ReflectionMethod('localthings', 'shouldRemoveManagedAction');
    assertAcCommand(
        $shouldRemove->invoke(null, 'washer_cycle_x', 'action_x',
            array('washer_cycle_x' => true), array(), array()) === false,
        'A partial poll without announced actions must preserve existing action IDs'
    );
    assertAcCommand(
        $shouldRemove->invoke(null, 'washer_cycle_x', 'action_x',
            array('washer_cycle_x' => true), array('washer_cycle_x' => true), array()) === true,
        'A complete action-bearing entity may remove an action no longer announced'
    );
    $cycleGuard = new ReflectionMethod('localthingsCmd', 'isCycleSettingBlocked');
    assertAcCommand($cycleGuard->invoke(null, 'washer', 'same', 'active') === true,
        'Select-like settings must be blocked while a cycle is active');
    assertAcCommand($cycleGuard->invoke(null, 'dryer', 'delay_hours', 'pause') === true,
        'Settings must be blocked while a cycle is paused');
    assertAcCommand($cycleGuard->invoke(null, 'washer', 'fixed', 'active') === false,
        'Start, pause and stop fixed actions must remain available');
    assertAcCommand($cycleGuard->invoke(null, 'washer', 'bool', 'pause') === false,
        'Boolean safety controls must remain available');
    assertAcCommand($cycleGuard->invoke(null, 'washer', 'same', 'ready') === false,
        'Settings must remain available outside a cycle');
    assertAcCommand($cycleGuard->invoke(null, 'dishwasher', 'same', 'active') === false,
        'Cycle guards must not alter other appliance profiles');
    $machineStateCommand = new class {
        public function getConfiguration($key, $default = '') {
            return $key === 'entityKey' ? 'operational_state_0_currentMachineState_abcd' : $default;
        }
        public function execCmd() { return 'Active'; }
    };
    $machine = new class($machineStateCommand) {
        private $command;
        public function __construct($command) { $this->command = $command; }
        public function getCmd($type) { return $type === 'info' ? array($this->command) : array(); }
    };
    $currentState = new ReflectionMethod('localthingsCmd', 'currentMachineState');
    assertAcCommand($currentState->invoke(null, $machine) === 'active',
        'Cycle guard must read the stable currentMachineState entity rather than a visible name');

    $preserveUnit = new ReflectionMethod('localthings', 'preserveGeneratedUnit');
    assertAcCommand(
        $preserveUnit->invoke(null, '°C', '', '', 'string', 'washer_temperature') === '',
        'Legacy generated temperature units must be cleared when the info becomes text'
    );
    assertAcCommand(
        $preserveUnit->invoke(null, 'mon unité', '', '', 'string', 'washer_temperature') === 'mon unité',
        'Custom units must remain untouched during the text migration'
    );

    $linkedInfo = new class {
        public function execCmd() { return 'None'; }
        public function getUnite() { return ''; }
    };
    $actionCommand = new localthingsCmd();
    $actionCommand->configureTestCommand('select', 321, $linkedInfo);
    $restore = new ReflectionMethod('localthingsCmd', 'restoreCurrentActionValue');
    $restore->invoke($actionCommand);
    assertAcCommand(
        event::$events === array(array('cmd::update', array(
            'cmd_id' => 321,
            'value' => 'None',
            'display_value' => 'None',
            'unit' => '',
        ))),
        'A rejected select must push its linked info value back to the action widget'
    );

    $resources = array(
        '/mode/convenient/vs/0' => array(
            'x.com.samsung.da.modes' => 'Off',
            // Real devices can accept the dynamic Quiet preset while omitting it
            // from supportedModes (#327). It must remain selectable even when it
            // is not the current value.
            'x.com.samsung.da.supportedModes' => array('Off', 'Nano', 'NanoSleep'),
        ),
        '/mode/vs/0' => array(
            'x.com.samsung.da.modes' => array('Cool'),
            'x.com.samsung.da.supportedModes' => array('Cool', 'Dry', 'Wind'),
            'x.com.samsung.da.options' => array(
                'Sleep_6',
                'Volume_Mute',
                'FilterTime_4510',
                'FilterAlarmTime_500',
            ),
        ),
        '/modeoption/windfree/vs/0' => array('x.com.samsung.da.windfree' => 'Off'),
        '/modeoption/windsleep/vs/0' => array('x.com.samsung.da.windsleep' => 'On'),
    );
    $mapped = (new LocalThingsMapper())->map($resources);
    $entities = array();
    foreach ($mapped['entities'] as $entity) { $entities[$entity['name']] = $entity; }

    $selectCommand = $entities['Mode de confort']['actions'][0] ?? array();
    $remoteWrites = 0;
    $lastRecipe = null;
    $deviceClient = new class($remoteWrites, $lastRecipe) extends LocalThingsDeviceClient {
        public $writes;
        public $recipe;
        public function __construct(&$writes, &$recipe) {
            $this->writes =& $writes;
            $this->recipe =& $recipe;
        }
        public function execute($host, $port, $recipe, $value, $bypassRemoteControl = false) {
            $this->writes++;
            $this->recipe = $recipe;
            return array('resources' => array(), 'matched' => false);
        }
    };
    $connected = new class { public function execCmd() { return 1; } };
    $selectEquipment = new class($connected) {
        private $connected;
        private $client;
        public function __construct($connected) { $this->connected = $connected; }
        public function setClient($client) { $this->client = $client; }
        public function deviceClient() { return $this->client; }
        public function getConfiguration($key, $default = null) {
            if ($key === 'auth_mode') { return 'certificate'; }
            if ($key === 'device_type') { return 'airconditioner'; }
            return $default;
        }
        public function getCmd($type, $logicalId = null) {
            return $type === 'info' && $logicalId === 'connected' ? $this->connected : null;
        }
        public function recordCommunicationFailure($message) {}
        public function applyCommandResult($result) {}
    };
    $selectAction = new class($selectEquipment, $selectCommand, $connected) extends localthingsCmd {
        private $testEquipment;
        private $testRecipe;
        private $testListValue;
        public function __construct($equipment, $action, $connected) {
            $this->testEquipment = $equipment;
            $this->testRecipe = $action['extra']['recipe'] ?? array();
            $this->configureTestCommand('select', 0, $connected);
            $this->testListValue = 'CustomAir|Mode personnalisé';
        }
        public function getEqLogic() { return $this->testEquipment; }
        public function getConfiguration($key, $default = null) {
            if ($key === 'operation') { return 'write'; }
            if ($key === 'extra') { return json_encode(array('recipe' => $this->testRecipe)); }
            if ($key === 'listValue') { return $this->testListValue; }
            return $default;
        }
        public function getType() { return 'action'; }
        public function getSubType() { return 'select'; }
    };
    $clientProperty = new ReflectionProperty('localthings', 'daemonDeviceClient');
    $clientProperty->setValue(null, $deviceClient);
    $selectAction->executeDirect(array('select' => 'CustomAir'));
    assertAcCommand($remoteWrites === 1, 'A custom list value must be sent to the device');
    assertAcCommand(
        in_array('CustomAir', $lastRecipe['allowed'] ?? array(), true),
        'Custom list values must be merged into the write allow-list'
    );
    $clientProperty->setValue(null, null);

    assertAcCommand(isset($entities['Mode de confort']), 'Convenient AC modes need a dedicated name');
    $labels = array();
    foreach ($entities['Mode de confort']['actions'][0]['options'] ?? array() as $option) {
        $labels[$option['value']] = $option['label'];
    }
    assertAcCommand(($labels['Quiet'] ?? '') === 'Silencieux', 'Quiet needs a French label');
    assertAcCommand(($labels['Nano'] ?? '') === 'WindFree', 'Nano must be exposed as WindFree');
    assertAcCommand(($labels['NanoSleep'] ?? '') === 'WindFree Sleep', 'NanoSleep must be exposed as WindFree Sleep');

    $comfortRecipe = $entities['Mode de confort']['actions'][0]['extra']['recipe'] ?? array();
    $nanoWrite = (new LocalThingsMapper())->buildWrite($comfortRecipe, 'Nano', $resources);
    assertAcCommand(
        $nanoWrite['path'] === array('modeoption', 'windfree', 'vs', '0')
        && $nanoWrite['body'] === array('x.com.samsung.da.windfree' => 'On'),
        'Nano must use the dedicated WindFree resource when the device exposes it'
    );
    $nanoSleepWrite = (new LocalThingsMapper())->buildWrite($comfortRecipe, 'NanoSleep', $resources);
    assertAcCommand(
        $nanoSleepWrite['path'] === array('mode', 'convenient', 'vs', '0')
        && $nanoSleepWrite['body'] === array('x.com.samsung.da.modes' => 'NanoSleep'),
        'NanoSleep must keep the confirmed convenient-mode write path'
    );

    foreach (array(
        'Mode nuit tropicale',
        'Seuil d’alerte du filtre',
        'Réinitialiser le filtre',
        'Volume',
        'WindFree',
        'WindFree Sleep',
    ) as $name) {
        assertAcCommand(isset($entities[$name]), 'Missing AC control: ' . $name);
    }
    assertAcCommand(count($entities['WindFree']['actions']) === 2, 'WindFree must be writable');
    assertAcCommand(count($entities['WindFree Sleep']['actions']) === 2, 'WindFree Sleep must be writable');
    foreach (array(
        'Mode nuit tropicale' => 'mode_vs_0_option_Sleep_',
        'Seuil d’alerte du filtre' => 'mode_vs_0_option_FilterAlarmTime_',
        'Volume' => 'mode_vs_0_option_Volume_',
    ) as $name => $legacyPrefix) {
        assertAcCommand(
            strpos($entities[$name]['key'], $legacyPrefix) === 0,
            $name . ' must reuse the previously generated info command ID'
        );
    }
    $volumeActions = array_column($entities['Volume']['actions'], 'name');
    assertAcCommand($volumeActions === array('Volume +', 'Volume −'), 'Volume actions are incomplete');

    $mapper = new LocalThingsMapper();
    $volumeWrite = $mapper->buildWrite(
        $entities['Volume']['actions'][0]['extra']['recipe'],
        null,
        $resources
    );
    assertAcCommand(
        $volumeWrite['body']['x.com.samsung.da.options'] === array('Volume_100'),
        'Volume + must write the confirmed Volume_100 token'
    );
    $nightWrite = $mapper->buildWrite(
        $entities['Mode nuit tropicale']['actions'][0]['extra']['recipe'],
        16,
        $resources
    );
    assertAcCommand(
        $nightWrite['body']['x.com.samsung.da.options'] === array('Sleep_16'),
        'Tropical night mode must use the Sleep token'
    );
    try {
        $mapper->buildWrite($entities['Mode nuit tropicale']['actions'][0]['extra']['recipe'], 17, $resources);
        throw new RuntimeException('Out-of-range tropical night value accepted');
    } catch (InvalidArgumentException $expected) {
    }

    $sleepStub = $mapper->map(array(
        '/mode/vs/0' => array(
            'x.com.samsung.da.modes' => array('Cool'),
            'x.com.samsung.da.options' => array('Sleep_0'),
        ),
    ));
    $sleepStubNames = array_column($sleepStub['entities'], 'name');
    assertAcCommand(
        in_array('Mode nuit tropicale', $sleepStubNames, true),
        'The tropical-night command must remain present when Sleep returns to zero'
    );

    // ARTIK051: airflow speed and the HVAC mode "Wind" are separate controls.
    $speed = 'x.com.samsung.da.speedLevel';
    $supportedSpeeds = 'x.com.samsung.da.supportedSpeedLevels';
    $legacy = array(
        '/airflow/0' => array('speed' => 3, 'direction' => 'Fix'),
        '/airflow/vs/0' => array($speed => '3', 'x.com.samsung.da.direction' => 'Fix'),
        '/temperature/desired/0' => array('temperature' => 22),
        '/mode/0' => array('modes' => array('Cool'), 'supportedModes' => array('Auto', 'Cool', 'Wind', 'Heat')),
    );
    $fanActions = function ($resources) use ($mapper) {
        $found = array();
        foreach ($mapper->map($resources)['entities'] as $entity) {
            if (preg_match('/^(airflow_|wind_strength_)/', $entity['key']) && $entity['actions']) {
                $found[] = $entity;
            }
        }
        return $found;
    };
    $fans = $fanActions($legacy);
    assertAcCommand(count($fans) === 1 && $fans[0]['name'] === 'Ventilation', 'Missing ARTIK fan selector');
    $fan = $fans[0]['actions'][0];
    assertAcCommand($fan['subtype'] === 'select' && $fans[0]['value'] === '3'
        && array_column($fan['options'], 'label') === array('Automatique', 'Faible', 'Moyen', 'Élevé', 'Turbo')
        && LocalThingsWidget::group('airconditioner', $fan['target'], 'action', 'select') === 'settings',
        'Use AC fan labels and keep the current speed selected');
    $fanRecipe = $fan['extra']['recipe'];
    $write = $mapper->buildWrite($fanRecipe, '0', $legacy);
    assertAcCommand($write['path'] === array('airflow', 'vs', '0') && $write['body'] === array($speed => '0')
        && $write['method'] === 'post', 'Fan writes must use the vendor string code without changing swing');
    $limited = $legacy;
    $limited['/airflow/vs/0'][$supportedSpeeds] = array('0', '1', '3');
    assertAcCommand($fanActions($limited)[0]['actions'][0]['extra']['recipe']['allowed'] === array('0', '1', '3'),
        'Do not offer unsupported levels');
    try {
        $mapper->buildWrite($fanRecipe, '4', $limited);
        throw new RuntimeException('Stale command accepted a speed no longer advertised');
    } catch (InvalidArgumentException $expected) {}
    $limited['/airflow/vs/0'][$supportedSpeeds] = array('unknown');
    assertAcCommand(!$fanActions($limited), 'Unknown speed list must not select the default scale');
    assertAcCommand(!$fanActions(array('/airflow/vs/0' => array($speed => '3'))), 'No guessed scale on an unknown device');
    $modern = $legacy + array('/wind/strength/vs/0' => array(
        'x.com.samsung.da.modes' => '1', 'x.com.samsung.da.supportedModes' => array('0', '1', '3'),
    ));
    $modern['/wind/strength/vs/0']['x.com.samsung.da.modesName'] = array('Auto', 'Low', 'High');
    $fans = $fanActions($modern);
    assertAcCommand(count($fans) === 1 && $fans[0]['name'] === 'Ventilation'
        && $fans[0]['actions'][0]['extra']['recipe']['href'] === '/wind/strength/vs/0'
        && array_column($fans[0]['actions'][0]['options'], 'label') === array('Automatique', 'Faible', 'Élevé'),
        'Prefer the dedicated wind resource and preserve the existing command');

    try {
        $mapper->buildWrite(array('href' => '/wind/strength/vs/0', 'field' => 'x.com.samsung.da.modesName',
            'encoding' => 'same'), 'High', $modern);
        throw new RuntimeException('An installed metadata command must not write a label');
    } catch (InvalidArgumentException $expected) {}

    $numbered = array(
        '/temperature/control/vs/0' => array(), '/temperatures/vs/0' => array(),
        '/mode/vs/0' => array('x.com.samsung.da.supportedModes' => array('Cool', 'Dry', 'Wind', 'Auto')),
        '/wind/strength/vs/0' => array('x.com.samsung.da.modes' => '32',
            'x.com.samsung.da.supportedModes' => array('0', '31', '32', '33', '34', '35'),
            'x.com.samsung.da.modesName' => array('Auto', '1', '2', '3', '4', 'MAX')),
    );
    $fans = $fanActions($numbered);
    assertAcCommand($mapper->deviceType($numbered) === 'airconditioner' && count($fans) === 1
        && $fans[0]['name'] === 'Ventilation' && $fans[0]['value'] === '32'
        && array_column($fans[0]['actions'][0]['options'], 'label')[2] === '2', 'AC with vendor-only temperature controls');
    $numberedRecipe = $fans[0]['actions'][0]['extra']['recipe'];
    $write = $mapper->buildWrite($numberedRecipe, '33', $numbered);
    assertAcCommand($write['body'] === array('x.com.samsung.da.modes' => '33'), 'Use speed codes, not their labels');
    assertAcCommand($mapper->deviceType(array('/wind/strength/vs/0' => $numbered['/wind/strength/vs/0'])) === 'air_purifier',
        'A wind selector alone is not evidence of an AC');
    echo "LocalThings AC custom and advanced commands: OK\n";
} finally {
    if (is_dir($sandbox)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sandbox, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $path) {
            $path->isDir() ? @rmdir($path->getPathname()) : @unlink($path->getPathname());
        }
        @rmdir($sandbox);
    }
}
