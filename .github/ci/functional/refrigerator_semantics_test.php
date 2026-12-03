<?php

if (!function_exists('__')) { function __($text, $file = null) { return $text; } }
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsMapper.php';

function assertRefrigeratorSemantics($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

function refrigeratorModeEntity($mapper, $representation)
{
    $mapped = $mapper->map(array('/mode/vs/0' => $representation));
    foreach ($mapped['entities'] as $entity) {
        if (strpos($entity['key'], 'mode_vs_0_modes_') === 0) { return $entity; }
    }
    throw new RuntimeException('Stable mode info missing');
}

$mapper = new LocalThingsMapper();
$field = 'x.com.samsung.da.modes';
$supported = 'x.com.samsung.da.supportedModes';
// Minimal reconstruction of the reported UI values, not a captured device batch.
$flags = array('HOMECARE_WIZARD_V2', 'ENERGY_REPORT_MODEL', '18K_REF_OUTDOOR_CONTROL_V2', 'RVACATION_OFF');
$representation = array($field => array('RVACATION_OFF'), $supported => $flags);
$mode = refrigeratorModeEntity($mapper, $representation);
assertRefrigeratorSemantics($mode['actions'] === array(), 'Feature declarations must not become HVAC select actions');
assertRefrigeratorSemantics($mode['options'] === array(), 'Feature declarations must not be selectable options');
assertRefrigeratorSemantics($mode['value'] === 'RVACATION_OFF', 'Keep the reported state without inventing vacation support');
assertRefrigeratorSemantics(strpos($mode['name'], 'chauffage') === false, 'Feature metadata must not be named HVAC');
assertRefrigeratorSemantics($mode['key'] === 'mode_vs_0_modes_d74ea6ac', 'Mode info key must remain stable');

// Installed recipes may still carry the old, unsafe allowed list after upgrade.
$oldRecipe = array('href' => '/mode/vs/0', 'field' => $field, 'encoding' => 'mode_list', 'allowed' => $flags);
foreach ($flags as $flag) {
    try {
        $mapper->buildWrite($oldRecipe, $flag, array('/mode/vs/0' => $representation));
        throw new RuntimeException('Persisted recipe accepted feature token: ' . $flag);
    } catch (InvalidArgumentException $expected) {
    }
}

// Bare openState matches the exact entity hashes in the reported commands.
$doorResources = array(
    '/door/cooler/0' => array('openState' => 'Open'),
    '/door/freezer/0' => array('openState' => 'Closed'),
);
$doors = $mapper->map($doorResources);
$byKey = array_column($doors['entities'], null, 'key');
$coolerKey = 'door_cooler_0_openState_5916d904';
$freezerKey = 'door_freezer_0_openState_1f3fcc5c';
assertRefrigeratorSemantics($byKey[$coolerKey]['name'] === 'Porte du réfrigérateur', 'Cooler needs a compartment-specific label');
assertRefrigeratorSemantics($byKey[$freezerKey]['name'] === 'Porte du congélateur', 'Freezer needs a compartment-specific label');
assertRefrigeratorSemantics($doors['states'][$coolerKey] === 'Ouvert' && $doors['states'][$freezerKey] === 'Fermé', 'Both real door fields must remain independent');
$doorResources['/door/freezer/0']['openState'] = 'Open';
$changed = $mapper->map($doorResources);
assertRefrigeratorSemantics($changed['states'][$freezerKey] === 'Ouvert', 'A supplied freezer change must update the existing key');
unset($doorResources['/door/freezer/0']['openState']);
$missing = $mapper->map($doorResources);
assertRefrigeratorSemantics(!array_key_exists($freezerKey, $missing['states']), 'An absent freezer state must not be invented as Closed');

// Actual upstream fixture excerpts (mbillow/localthings tests/fixtures/):
// refrigerator_artik051_ref_17k_device.json. WATERFILTER is status, while
// supportedModes includes feature declarations rather than a writable mode list.
$metadataRep = array(
    $supported => array('HOMECARE_WIZARD_V2', 'ENERGY_REPORT_MODEL', '18K_REF_OUTDOOR_CONTROL_V2', 'SUPPORT_SABBATH_CONTROL'),
    $field => array('WATERFILTER_ENABLE'),
);
$metadata = refrigeratorModeEntity($mapper, $metadataRep);
assertRefrigeratorSemantics($metadata['actions'] === array(), 'Actual REF_17K metadata must remain read-only');

// Existing AC/EHS fixtures: preserve their names, option order and write bodies.
foreach (array(
    array('Cool', array('Cool', 'Dry', 'Wind')),
    array('heat', array('auto', 'cool', 'heat')),
) as $fixture) {
    $rep = array($field => $fixture[0], $supported => $fixture[1]);
    $entity = refrigeratorModeEntity($mapper, $rep);
    assertRefrigeratorSemantics($entity['name'] === 'Mode chauffage/climatisation', 'AC/EHS generated names must not change');
    assertRefrigeratorSemantics(array_column($entity['actions'][0]['options'], 'value') === $fixture[1], 'AC/EHS options and order must remain intact');
    $write = $mapper->buildWrite($entity['actions'][0]['extra']['recipe'], $fixture[1][0], array('/mode/vs/0' => $rep));
    assertRefrigeratorSemantics($write['method'] === 'post' && $write['body'] === array($field => $fixture[1][0]), 'AC/EHS write contract must remain intact');
}

// Actual upstream refrigerator_device.json FLEX_ZONE excerpt: only the
// supportedOptions overlap is writable; all orthogonal status flags survive.
$flexRep = array(
    $field => array('CVN_FLEX_ZONE_18K', 'CV_TTYPE_RF9000A_FREEZE', 'WATERFILTER_DISABLE', 'DEFROST_BLOCK_OFF'),
    $supported => array('HOMECARE_WIZARD_V2', 'ENERGY_REPORT_MODEL', 'DEFROST_BLOCK_ON', 'DEFROST_BLOCK_OFF', '18K_REF_OUTDOOR_CONTROL_V2', 'SUPPORT_SABBATH_CONTROL'),
    'x.com.samsung.da.supportedOptions' => array('CV_TTYPE_RF9000A_FREEZE', 'CV_TTYPE_RF9000A_SOFTFREEZE', 'CV_TTYPE_RF9000A_MEAT_FISH', 'CV_TTYPE_RF9000A_FRUIT_VEGGIES', 'CV_TTYPE_RF9000A_BEVERAGE'),
);
$flex = refrigeratorModeEntity($mapper, $flexRep);
assertRefrigeratorSemantics(array_column($flex['actions'][0]['options'], 'value') === $flexRep['x.com.samsung.da.supportedOptions'], 'Feature flags must not pollute a genuine flex-zone select');
$flexWrite = $mapper->buildWrite($flex['actions'][0]['extra']['recipe'], 'CV_TTYPE_RF9000A_SOFTFREEZE', array('/mode/vs/0' => $flexRep));
assertRefrigeratorSemantics($flexWrite['body'][$field] === array('CVN_FLEX_ZONE_18K', 'CV_TTYPE_RF9000A_SOFTFREEZE', 'WATERFILTER_DISABLE', 'DEFROST_BLOCK_OFF'), 'Flex writes must preserve orthogonal flags');

// Actual upstream refrigerator_artik051_dongle_ref_cooler_device.json:
// preserve the existing recipe where activation is explicitly advertised.
// This is not hardware-write validation or proof about the user's model.
$vacationRep = array($field => array('RVACATION_OFF'), $supported => array('HOMECARE_WIZARD_V2', 'RVACATION_ON', 'RVACATION_OFF'));
$vacation = refrigeratorModeEntity($mapper, $vacationRep);
assertRefrigeratorSemantics(array_column($vacation['actions'][0]['options'], 'value') === array('RVACATION_ON', 'RVACATION_OFF'), 'Explicit vacation options must remain available');
$vacationWrite = $mapper->buildWrite($vacation['actions'][0]['extra']['recipe'], 'RVACATION_ON', array('/mode/vs/0' => $vacationRep));
assertRefrigeratorSemantics($vacationWrite['body'] === array($field => array('RVACATION_ON')), 'Preserve the existing explicit vacation write shape');

// Both documented door field spellings remain readable, with stable keys.
$vendorDoors = $mapper->map(array(
    '/door/cooler/0' => array('x.com.samsung.da.openState' => 'Open'),
    '/door/freezer/0' => array('x.com.samsung.da.openState' => 'Closed'),
));
$vendorByKey = array_column($vendorDoors['entities'], null, 'key');
assertRefrigeratorSemantics($vendorByKey['door_freezer_0_openState_e9deaee6']['name'] === 'Porte du congélateur', 'Vendor door label must identify the compartment');
assertRefrigeratorSemantics($vendorDoors['states']['door_freezer_0_openState_e9deaee6'] === 'Fermé', 'Vendor door state mapping must remain intact');

print "LocalThings refrigerator semantics: OK\n";
