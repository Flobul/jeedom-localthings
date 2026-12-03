<?php
function __($message, $file = null) { return $message; }
require_once dirname(__DIR__, 3) . '/core/class/LocalThingsWidget.php';
function widgetFeedback($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
$generic = 'temperature_current_0_temperature_a1';
$fridge = 'temperatures_vs_0_temperatureItem_Fridge_current_a2';
$freezer = 'temperatures_vs_0_temperatureItem_Freezer_current_a3';
$duplicates = LocalThingsWidget::redundantRefrigeratorTemperatures('refrigerator', array($generic, $fridge, $freezer));
widgetFeedback(isset($duplicates[$generic]) && !isset($duplicates[$fridge]) && !isset($duplicates[$freezer]),
    'Prefer named compartment temperatures over unbound OCF duplicates');
widgetFeedback(LocalThingsWidget::redundantRefrigeratorTemperatures('refrigerator', array($generic, $fridge)) === array(),
    'Do not hide an unknown sensor when only one named compartment is available');
widgetFeedback(LocalThingsWidget::redundantRefrigeratorTemperatures('airconditioner', array($generic, $fridge, $freezer)) === array(),
    'Non-fridge widgets keep their existing temperature sources');
widgetFeedback(LocalThingsWidget::statusDeduplicationKey('refrigerator', $fridge)
    === LocalThingsWidget::statusDeduplicationKey('refrigerator', 'temperature_current_cooler_0_temperature_a4'),
    'Aliases of the same refrigerator compartment must share one display slot');
foreach (array('freezer' => 'Porte congélateur', 'cooler' => 'Porte réfrigérateur') as $part => $label) {
    widgetFeedback(LocalThingsWidget::presentation('refrigerator', 'door_' . $part . '_0_openState_x',
        'info', 'details', 'Renamed by user')['label'] === $label, 'Door details retain compartment labels');
}
widgetFeedback(LocalThingsWidget::hideRefrigeratorMode('refrigerator', 'mode_vs_0_modes_x',
    'HOMECARE_WIZARD_V2|HOMECARE_WIZARD_V2;RVACATION_OFF|RVACATION_OFF'), 'Hide installed capability pseudo-mode');
widgetFeedback(!LocalThingsWidget::hideRefrigeratorMode('refrigerator', 'mode_vs_0_modes_x',
    'RVACATION_ON|On;RVACATION_OFF|Off'), 'Preserve a legitimate paired refrigerator vacation control');
widgetFeedback(!LocalThingsWidget::hideRefrigeratorMode('refrigerator', 'mode_vs_0_modes_x',
    'HOMECARE_WIZARD_V2|Feature;RVACATION_ON|On;RVACATION_OFF|Off'),
    'Technical declarations must not hide a genuine paired vacation control');
widgetFeedback(!LocalThingsWidget::hideRefrigeratorMode('refrigerator', 'mode_vs_0_modes_x',
    'CVN_FLEX_ZONE_18K|Feature;CV_TTYPE_RF9000A_FREEZE|Freezer;HOMECARE_WIZARD_V2|Feature'),
    'Technical declarations must not hide a genuine flex-zone choice');
widgetFeedback(LocalThingsWidget::hideRefrigeratorMode('refrigerator', 'mode_vs_0_modes_x',
    'RVACATION_OFF|Off'), 'An OFF-only vacation list must not invent an activation control');
widgetFeedback(!LocalThingsWidget::hideRefrigeratorMode('ehs', 'mode_vs_0_modes_x', 'Heat|Heat;Auto|Auto'),
    'Preserve EHS modes');
$power = 'energy_consumption_vs_0_instantaneousPower_x';
$outside = 'temperatures_outside_vs_0_current_x';
foreach (array($power => 'instant_power', $outside => 'outdoor_temperature') as $key => $slot) {
    widgetFeedback(LocalThingsWidget::group('ehs', $key, 'info', 'numeric') === 'status', 'EHS primary measurements must be visible');
    widgetFeedback(LocalThingsWidget::statusSlot($key, '', 'ehs') === $slot, 'EHS measurements need distinct display slots');
}
widgetFeedback(LocalThingsWidget::group('washer', $power, 'info', 'numeric') === 'energy', 'Washer power stays on energy page');
widgetFeedback(LocalThingsWidget::statusLimit('ehs') === 5, 'EHS must retain room for existing statuses and two new measurements');
echo "LocalThings refrigerator semantics display and EHS primary measurements: OK\n";
