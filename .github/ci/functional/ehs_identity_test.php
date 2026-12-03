<?php
function __($text, $file = null) { return $text; }
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsMapper.php';
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsWidget.php';
$mapper = new LocalThingsMapper();
$generic = array('device_types' => array('oic.d.airconditioner'));
$cases = array(
    array(array('/controller/0' => array('rt' => array('x.com.samsung.da.controllerstatus.ehs'))), $generic + array('model' => 'MIM-H04EN|260320'), 'airconditioner'),
    array(array(
        '/mode/dhw/vs/0' => array('x.com.samsung.da.modes' => 'eco'),
        '/temperatures/dhw/vs/0' => array('x.com.samsung.da.current' => 48),
    ), $generic + array('model' => 'MIM-H04EN|260320'), 'ehs'),
    array(array(), $generic + array('model' => 'SAC_EHS_MONO|synthetic'), 'ehs'),
    array(array('/information/vs/0' => array('x.com.samsung.da.modelNum' => 'SAC_EHS_MONO|synthetic')), $generic, 'ehs'),
    array(array('/controller/0' => array('rt' => array('x.com.samsung.da.controllerstatus.ehs'))), $generic, 'airconditioner'),
    array(array(), $generic + array('model' => 'ARTIK051_PRAC_20K|synthetic'), 'airconditioner'),
    array(array(), $generic + array('model' => 'ARTIK051_PRAC_20K|EHS'), 'airconditioner'),
    array(array(), $generic + array('model' => 'FRESH_MODEL'), 'airconditioner'),
);
foreach ($cases as list($resources, $identity, $expected)) {
    if ($mapper->deviceType($resources, $identity) !== $expected) { throw new RuntimeException('Wrong type: ' . $expected); }
}
if (LocalThingsWidget::profile('ehs')['label'] !== 'Pompe à chaleur EHS') { throw new RuntimeException('Wrong EHS widget'); }

$ehsResources = array(
    '/temperatures/outside/vs/0' => array(
        'x.com.samsung.da.current' => 7.9,
        'x.com.samsung.da.unit' => 'Celsius',
    ),
    '/energy/consumption/vs/0' => array(
        'x.com.samsung.da.instantaneousPower' => '1.034000',
        'x.com.samsung.da.instantaneousPowerUnit' => 'KW',
        'x.com.samsung.da.cumulativePower' => '16839.0',
        'x.com.samsung.da.cumulativeConsumption' => '16839.0',
        'x.com.samsung.da.cumulativeUnit' => 'Wh',
    ),
    '/energy/generation/vs/0' => array(
        'x.com.samsung.da.cumulativeGeneration' => 23294287.0,
        'x.com.samsung.da.cumulativeGenerationUnit' => 'Wh',
    ),
    '/controllerstatus/ehs/vs/0' => array(
        'x.com.samsung.da.ehs.boosterHeater' => false,
        'x.com.samsung.da.ehs.3wayValve' => 'Room',
    ),
);
$mapped = $mapper->map($ehsResources);
$byName = array();
foreach ($mapped['entities'] as $entity) { $byName[$entity['name']] = $entity; }
$expected = array(
    'Température extérieure' => array(7.9, '°C'),
    'Puissance instantanée' => array(1.034, 'kW'),
    'Consommation cumulée' => array(16.839, 'kWh'),
    'Chaleur produite' => array(23294.287, 'kWh'),
    'Appoint électrique' => array(0, ''),
    'Vanne trois voies' => array('Room', ''),
);
foreach ($expected as $name => list($value, $unit)) {
    if (!isset($byName[$name]) || $byName[$name]['value'] !== $value || $byName[$name]['unit'] !== $unit) {
        throw new RuntimeException('Wrong EHS mapping: ' . $name);
    }
}
$cumulative = array_filter($mapped['entities'], function ($entity) {
    return $entity['name'] === 'Consommation cumulée';
});
if (count($cumulative) !== 1) { throw new RuntimeException('Duplicate EHS cumulative energy'); }

$controlResources = array(
    '/power/0' => array('value' => true),
    '/power/vs/0' => array('x.com.samsung.da.power' => 'On'),
    '/mode/vs/0' => array(
        'x.com.samsung.da.modes' => 'heat',
        'x.com.samsung.da.supportedModes' => array('auto', 'cool', 'heat'),
    ),
    '/mode/dhw/vs/0' => array(
        'x.com.samsung.da.modes' => 'eco',
        'x.com.samsung.da.supportedModes' => array('eco', 'std', 'power', 'force'),
    ),
    '/power/dhw/vs/0' => array('x.com.samsung.da.power' => 'On'),
    '/temperatures/indoor/vs/0' => array(
        'x.com.samsung.da.current' => 31,
        'x.com.samsung.da.desired' => 35,
        'x.com.samsung.da.minimum' => -1000,
        'x.com.samsung.da.maximum' => -1000,
        'x.com.samsung.da.increment' => 1,
        'x.com.samsung.da.unit' => 'Celsius',
        'x.com.samsung.da.type' => 'WaterLaw',
        'x.com.samsung.da.displaycondition.button' => 'Disable',
    ),
    '/temperatures/zone2/indoor/vs/0' => array(
        'x.com.samsung.da.current' => 29,
        'x.com.samsung.da.desired' => 34,
        'x.com.samsung.da.minimum' => 20,
        'x.com.samsung.da.maximum' => 50,
        'x.com.samsung.da.increment' => 1,
        'x.com.samsung.da.unit' => 'Celsius',
    ),
    '/temperatures/dhw/vs/0' => array(
        'x.com.samsung.da.current' => 48,
        'x.com.samsung.da.desired' => 52,
        'x.com.samsung.da.minimum' => 35,
        'x.com.samsung.da.maximum' => 65,
        'x.com.samsung.da.increment' => 1,
        'x.com.samsung.da.unit' => 'Celsius',
    ),
);
$controls = $mapper->map($controlResources);
$controlsByName = array();
foreach ($controls['entities'] as $entity) { $controlsByName[$entity['name']] = $entity; }
$genericPower = null;
$vendorPower = null;
foreach ($controls['entities'] as $entity) {
    if (strpos((string) ($entity['key'] ?? ''), 'power_0_value_') === 0) { $genericPower = $entity; }
    if (strpos((string) ($entity['key'] ?? ''), 'power_vs_0_power_') === 0) { $vendorPower = $entity; }
}
if ($genericPower === null || count($genericPower['actions']) !== 0) {
    throw new RuntimeException('EHS generic /power/0 must be read-only when vendor power exists');
}
if ($vendorPower === null || count($vendorPower['actions']) === 0) {
    throw new RuntimeException('EHS commands must prefer writable /power/vs/0');
}
foreach (array(
    'Mode chauffage/climatisation', 'Mode ECS', 'Marche ECS',
    'Température Zone 1', 'Consigne Zone 1',
    'Température Zone 2', 'Consigne Zone 2',
    'Température ECS', 'Consigne ECS',
) as $name) {
    if (!isset($controlsByName[$name])) { throw new RuntimeException('Missing EHS control label: ' . $name); }
}
if (count($controlsByName['Consigne Zone 1']['actions']) !== 0) {
    throw new RuntimeException('Disabled EHS sentinel range must not create a slider');
}
if (count($controlsByName['Consigne Zone 2']['actions']) !== 1) {
    throw new RuntimeException('Writable EHS Zone 2 range must keep its slider');
}
$zone2Action = $controlsByName['Consigne Zone 2']['actions'][0];
foreach (array('numeric_string', 'integer', 'number', 'same') as $encoding) {
    foreach (array(INF, -INF, NAN, '1e9999', 'NaN', 'invalid', null, true, array()) as $invalid) {
        $rejected = false;
        try {
            $mapper->buildWrite(array('href' => '/temperatures/dhw/vs/0',
                'field' => 'x.com.samsung.da.desired', 'encoding' => $encoding), $invalid, array());
        } catch (InvalidArgumentException $exception) {
            $rejected = true;
        }
        if (!$rejected) {
            throw new RuntimeException('Invalid EHS temperature must be rejected before encoding: ' . $encoding);
        }
    }
}
// Regression from the MIM-H04EN trace: a numeric readback must not become text.
$mimWrite = $mapper->buildWrite(array('href' => '/temperatures/dhw/vs/0',
    'field' => 'x.com.samsung.da.desired', 'encoding' => 'numeric_string'), 51,
    array('/temperatures/dhw/vs/0' => array('x.com.samsung.da.desired' => 50,
        'x.com.samsung.da.minimum' => 40, 'x.com.samsung.da.maximum' => 63,
        'x.com.samsung.da.increment' => 1)));
if ($mimWrite['method'] !== 'post' || $mimWrite['body'] !== array('x.com.samsung.da.desired' => 51)) {
    throw new RuntimeException('MIM-H04EN numeric desired=50 must produce numeric POST desired=51, never text');
}
$zone2Write = $mapper->buildWrite($zone2Action['extra']['recipe'], 37, $controlResources);
if (($zone2Write['method'] ?? null) !== 'post') {
    throw new RuntimeException('EHS commands must match the reference CoAP POST contract');
}
if (($zone2Write['body']['x.com.samsung.da.desired'] ?? null) !== 37) {
    throw new RuntimeException('An EHS integer sample must produce an integer target');
}
foreach ($controls['entities'] as $entity) {
    if (preg_match('/^(Minimum|Maximum|Incrément|Unité|Type|Condition)/i', $entity['name'])) {
        throw new RuntimeException('EHS temperature metadata leaked as a user command: ' . $entity['name']);
    }
}
$dhwOptions = array();
foreach ($controlsByName['Mode ECS']['actions'][0]['options'] ?? array() as $option) {
    $dhwOptions[$option['value']] = $option['label'];
}
foreach (array('eco' => 'Éco', 'std' => 'Standard', 'power' => 'Puissance maximale', 'force' => 'Forcé') as $value => $label) {
    if (($dhwOptions[$value] ?? null) !== $label) {
        throw new RuntimeException('Wrong EHS DHW option label for ' . $value);
    }
}

// Persisted EHS recipes must follow the live sample's type, not the old encoding.
foreach (array('/temperatures/dhw/vs/0', '/temperatures/zone2/indoor/vs/0',
    '/temperatures/indoor/vs/0') as $href) {
    foreach (array('numeric_string', 'integer', 'number', 'same') as $encoding) {
        $write = $mapper->buildWrite(array('href' => $href,
            'field' => 'x.com.samsung.da.desired', 'encoding' => $encoding), 51, $controlResources);
        if ($write['body'] !== array('x.com.samsung.da.desired' => 51)) {
            throw new RuntimeException('Existing EHS recipe lost integer temperature format: ' . $href);
        }
        $write = $mapper->buildWrite(array('href' => $href,
            'field' => 'x.com.samsung.da.desired', 'encoding' => $encoding), '51.25', $controlResources);
        if ($write['body'] !== array('x.com.samsung.da.desired' => 51.25)) {
            throw new RuntimeException('An old EHS encoding truncated a fractional target: ' . $encoding);
        }
    }
    $write = $mapper->buildWrite(array('href' => $href,
        'field' => 'x.com.samsung.da.desired', 'encoding' => 'numeric_string'), '51.5', $controlResources);
    if ($write['body'] !== array('x.com.samsung.da.desired' => 51.5)) {
        throw new RuntimeException('EHS half-degree target was rounded');
    }
    foreach (array(
        array(50.0, 51.0, 51.5),
        array('50.0', '51.0', '51.5'),
        array(null, '51.0', '51.5'),
        array(true, '51.0', '51.5'),
    ) as $case) {
        $typedResources = $controlResources;
        $typedResources[$href]['x.com.samsung.da.desired'] = $case[0];
        foreach (array('numeric_string', 'integer', 'number', 'same') as $encoding) {
            foreach (array(array(51, $case[1]), array(51.5, $case[2])) as $target) {
                $write = $mapper->buildWrite(array('href' => $href,
                    'field' => 'x.com.samsung.da.desired', 'encoding' => $encoding), $target[0], $typedResources);
                if ($write['body'] !== array('x.com.samsung.da.desired' => $target[1])) {
                    throw new RuntimeException('EHS write must preserve the sample type and fractional target: ' . $href);
                }
            }
        }
    }
}
$classic = $mapper->buildWrite(array('href' => '/temperatures/indoor/vs/0',
    'field' => 'x.com.samsung.da.desired', 'encoding' => 'numeric_string'), 24,
    array('/temperatures/indoor/vs/0' => array('x.com.samsung.da.desired' => '24')));
if ($classic['method'] !== 'post' || $classic['body'] !== array('x.com.samsung.da.desired' => '24')) {
    throw new RuntimeException('Classic AC temperature contract must remain unchanged');
}

// Old generic power commands must remain useful without changing their IDs.
$legacyPower = array('href' => '/power/0', 'field' => 'value', 'encoding' => 'bool');
foreach (array(0 => 'Off', 1 => 'On') as $value => $expected) {
    $write = $mapper->buildWrite($legacyPower, $value, $controlResources);
    if ($write['path'] !== array('power', 'vs', '0') || $write['method'] !== 'post'
        || $write['body'] !== array('x.com.samsung.da.power' => $expected)) {
        throw new RuntimeException('Legacy EHS power command must target the writable vendor resource');
    }
    $nonEhs = array('/power/0' => array('value' => true),
        '/power/vs/0' => array('x.com.samsung.da.power' => 'On'));
    $write = $mapper->buildWrite($legacyPower, $value, $nonEhs);
    if ($write['path'] !== array('power', '0') || $write['method'] !== 'post'
        || $write['body'] !== array('value' => (bool) $value)) {
        throw new RuntimeException('Legacy non-EHS power command contract must not change');
    }
    $withoutVendor = $controlResources;
    unset($withoutVendor['/power/vs/0']);
    $write = $mapper->buildWrite($legacyPower, $value, $withoutVendor);
    if ($write['path'] !== array('power', '0') || $write['method'] !== 'post') {
        throw new RuntimeException('Do not invent a vendor resource absent from the device');
    }
}
echo "OK: EHS identity, widget and MIM-H04EN measurements mapped\n";
