<?php

/**
 * Describes the visual hierarchy of LocalThings equipment widgets.
 *
 * Rendering and command interactions deliberately remain delegated to Jeedom
 * through eqLogic::preToHtml(), cmd::toHtml(), getTemplate() and
 * template_replace(). This class only decides where an existing command is
 * displayed according to the semantic key discovered on the appliance.
 */
class LocalThingsWidget
{
    /**
     * Retourne le profil visuel et fonctionnel d'une famille d'appareils.
     *
     * @param string $deviceType Type d'appareil détecté.
     * @return array<string,mixed> Profil normalisé du widget.
     */
    public static function profile($deviceType)
    {
        $profiles = array(
            'washer' => array(
                'label' => __('Lave-linge', __FILE__),
                'icon' => 'fas fa-tshirt',
                'accent' => '#2f80ed',
                'settings_title' => __('Programme et options', __FILE__),
                'features' => array('washer_cycle', 'washer_', 'course_', 'watertemperature', 'spinlevel', 'rinsecycles', 'bubblesoak', 'prewash', 'addwash', 'intensivesetting', 'delay_'),
            ),
            'dryer' => array(
                'label' => __('Sèche-linge', __FILE__),
                'icon' => 'fas fa-wind',
                'accent' => '#7b61ff',
                'settings_title' => __('Programme et options', __FILE__),
                'features' => array('dryer_cycle', 'dryer_', 'course_', 'drylevel', 'dryingtime', 'wrinkle', 'sanitize', 'delay_'),
            ),
            'dishwasher' => array(
                'label' => __('Lave-vaisselle', __FILE__),
                'icon' => 'fas fa-utensils',
                'accent' => '#00a8a8',
                'settings_title' => __('Programme et options', __FILE__),
                'features' => array('dishwasher', 'course_', 'stormwash', 'sanitize', 'autodoor', 'dry', 'delay_'),
            ),
            'air_dresser' => array(
                'label' => __('Armoire de soin', __FILE__),
                'icon' => 'fas fa-tshirt',
                'accent' => '#7768ae',
                'settings_title' => __('Programme et options', __FILE__),
                'features' => array('course_', 'mode_', 'steam', 'dry', 'wrinkle', 'sanitize', 'delay_'),
            ),
            'refrigerator' => array(
                'label' => __('Réfrigérateur', __FILE__),
                'icon' => 'fas fa-snowflake',
                'accent' => '#2684ff',
                'settings_title' => __('Réglages', __FILE__),
                'features' => array('refriger', 'icemaker', 'rapidfridge', 'rapidfreez', 'autofill', 'sabbath', 'temperature_desired', 'mode_'),
            ),
            'airconditioner' => array(
                'label' => __('Climatiseur', __FILE__),
                'icon' => 'fas fa-temperature-low',
                'accent' => '#00a6fb',
                'settings_title' => __('Réglages', __FILE__),
                'features' => array('power_', 'mode_', 'temperature_desired', 'wind_strength', 'airflow', 'fanspeed', 'oscillation', 'humidity_desired'),
            ),
            'air_purifier' => array(
                'label' => __('Purificateur d’air', __FILE__),
                'icon' => 'fas fa-wind',
                'accent' => '#16a085',
                'settings_title' => __('Réglages', __FILE__),
                'features' => array('power_', 'mode_', 'wind_strength', 'airflow', 'fanspeed', 'ailevel'),
            ),
            'air_monitor' => array(
                'label' => __('Analyseur d’air', __FILE__),
                'icon' => 'fas fa-smog',
                'accent' => '#2a9d8f',
                'settings_title' => __('Qualité de l’air', __FILE__),
                'features' => array('dnd_', 'airquality', 'sensor', 'humidity', 'battery'),
            ),
            'dehumidifier' => array(
                'label' => __('Déshumidificateur', __FILE__),
                'icon' => 'fas fa-tint',
                'accent' => '#168aad',
                'settings_title' => __('Réglages', __FILE__),
                'features' => array('power_', 'mode_', 'fanspeed', 'humidity_desired', 'humidity_target'),
            ),
            'water_purifier' => array(
                'label' => __('Purificateur d’eau', __FILE__),
                'icon' => 'fas fa-tint',
                'accent' => '#0096c7',
                'settings_title' => __('Réglages', __FILE__),
                'features' => array('power_', 'mode_', 'water', 'temperature_desired', 'autofill'),
            ),
            'ehs' => array(
                'label' => __('Pompe à chaleur EHS', __FILE__),
                'icon' => 'fas fa-temperature-high',
                'accent' => '#2878b5',
                'settings_title' => __('Chauffage et eau chaude', __FILE__),
                'features' => array('power_', 'mode_', 'temperature', 'dhw', 'away', 'mute'),
            ),
            'oven' => array(
                'label' => __('Four', __FILE__),
                'icon' => 'fas fa-fire-alt',
                'accent' => '#e76f51',
                'settings_title' => __('Cuisson', __FILE__),
                'features' => array('oven_', 'course_', 'mode_', 'temperature_desired', 'timer', 'preheat', 'steam', 'cavity'),
            ),
            'range' => array(
                'label' => __('Cuisinière', __FILE__),
                'icon' => 'fas fa-fire-alt',
                'accent' => '#e76f51',
                'settings_title' => __('Cuisson', __FILE__),
                'features' => array('oven_', 'cooktop', 'course_', 'mode_', 'temperature_desired', 'timer', 'preheat', 'steam', 'cavity'),
            ),
            'microwave' => array(
                'label' => __('Four micro-ondes', __FILE__),
                'icon' => 'fas fa-wave-square',
                'accent' => '#f4a261',
                'settings_title' => __('Cuisson', __FILE__),
                'features' => array('microwave', 'course_', 'mode_', 'timer', 'powerlevel', 'temperature_desired'),
            ),
            'cooktop' => array(
                'label' => __('Table de cuisson', __FILE__),
                'icon' => 'fas fa-fire',
                'accent' => '#ef476f',
                'settings_title' => __('Cuisson', __FILE__),
                'features' => array('cooktop', 'mode_', 'specialzone', 'burner', 'powerlevel', 'temperature_desired'),
            ),
            'gas_cooktop' => array(
                'label' => __('Table de cuisson gaz', __FILE__),
                'icon' => 'fas fa-fire',
                'accent' => '#e85d04',
                'settings_title' => __('Cuisson', __FILE__),
                'features' => array('cooktop', 'mode_', 'burner', 'powerlevel', 'hot_surface', 'kidslock'),
            ),
            'induction_cooktop' => array(
                'label' => __('Table à induction', __FILE__),
                'icon' => 'fas fa-fire',
                'accent' => '#ef476f',
                'settings_title' => __('Cuisson', __FILE__),
                'features' => array('cooktop', 'mode_', 'specialzone', 'burner', 'powerlevel', 'temperature_desired'),
            ),
            'range_hood' => array(
                'label' => __('Hotte', __FILE__),
                'icon' => 'fas fa-fan',
                'accent' => '#6c757d',
                'settings_title' => __('Réglages', __FILE__),
                'features' => array('power_', 'hood_', 'fanspeed', 'upperlamp', 'sound'),
            ),
            'vacuum_station' => array(
                'label' => __('Station d’aspirateur', __FILE__),
                'icon' => 'fas fa-broom',
                'accent' => '#5f6f52',
                'settings_title' => __('Nettoyage', __FILE__),
                'features' => array('power_', 'mode_', 'clean', 'station', 'dust', 'empty'),
            ),
        );

        $deviceType = strtolower(trim((string) $deviceType));
        if (isset($profiles[$deviceType])) {
            return array_merge(array('type' => $deviceType), $profiles[$deviceType]);
        }
        return array(
            'type' => 'unknown',
            'label' => __('Appareil Samsung', __FILE__),
            'icon' => 'fas fa-microchip',
            'accent' => '#6c7a89',
            'settings_title' => __('Commandes', __FILE__),
            'features' => array('power_', 'mode_', 'temperature_desired', 'course_', 'cycle', 'delay_'),
        );
    }

    /**
     * Détermine la page du widget qui doit recevoir une commande.
     *
     * @param string $deviceType Type d'appareil.
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $commandType Type Jeedom de la commande.
     * @param string $subType Sous-type Jeedom de la commande.
     * @param string $category Catégorie fournie par LocalThings.
     * @param string $name Nom visible de la commande.
     * @return string Identifiant de la page cible ou `hidden`.
     */
    public static function group($deviceType, $entityKey, $commandType, $subType = '', $category = '', $name = '')
    {
        $identity = self::commandIdentity($entityKey, $name);
        $commandType = strtolower((string) $commandType);
        $category = strtolower((string) $category);
        $profile = self::profile($deviceType);

        if ($entityKey === '__refresh' || strpos($identity, 'rafraîchir') !== false || strpos($identity, 'refresh') !== false) {
            return 'refresh';
        }
        if ($entityKey === '__connected') {
            return 'hidden';
        }
        if ($commandType !== 'action' && self::isTechnicalDetail($identity)) {
            return 'hidden';
        }
        $maintenanceRole = self::maintenanceRole($entityKey, $name);
        if (
            $maintenanceRole !== ''
            && (
                $profile['type'] !== 'washer'
                || in_array(
                    $maintenanceRole,
                    array('drum_clean_status', 'drum_clean_threshold', 'washing_count', 'alarm'),
                    true
                )
            )
        ) {
            return 'maintenance';
        }

        if ($commandType === 'action') {
            if (self::containsAny($identity, $profile['features'])) {
                return 'settings';
            }
            if (
                preg_match('/(?:operational_controls|(?:^|\s|_)power_|\brun\b|démarrer|\bpause\b|arrêter|\bstop\b)/', $identity)
                || $profile['type'] === 'unknown'
            ) {
                return 'controls';
            }
            return self::isRelevantDetail($profile['type'], $identity, $commandType, $category)
                ? 'details'
                : 'hidden';
        }
        if ($profile['type'] === 'ehs' && in_array(self::statusSlot($entityKey, $name, 'ehs'),
            array('instant_power', 'outdoor_temperature'), true)) {
            return 'status';
        }
        if (self::energyRole($entityKey, $name) !== '') {
            return 'energy';
        }
        if (self::statusSlot($entityKey, $name) !== '') {
            return 'status';
        }
        return self::isRelevantDetail($profile['type'], $identity, $commandType, $category)
            ? 'details'
            : 'hidden';
    }

    /**
     * Keeps the Information page intentional: it contains useful secondary
     * states, not every raw field exposed by the appliance firmware.
     *
     * @param string $deviceType Type d'appareil.
     * @param string $identity Identité normalisée de la commande.
     * @param string $commandType Type Jeedom de la commande.
     * @param string $category Catégorie LocalThings.
     * @return bool Vrai lorsque l'information mérite d'être affichée.
     */
    public static function isRelevantDetail($deviceType, $identity, $commandType = 'info', $category = '')
    {
        $deviceType = self::profile($deviceType)['type'];
        $identity = strtolower((string) $identity);
        $commandType = strtolower((string) $commandType);

        if (self::isTechnicalDetail($identity)) {
            return false;
        }
        $role = self::detailRole($identity);
        if ($commandType === 'action') {
            return in_array($role, array('child_lock', 'remote_control', 'filter'), true);
        }
        return $role !== '' && ($role !== 'tank' || $deviceType !== 'washer');
    }

    /**
     * Identifie le rôle d'une commande affichable dans les informations utiles.
     *
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return string Rôle reconnu, ou chaîne vide.
     */
    public static function detailRole($entityKey, $name = '')
    {
        $identity = self::commandIdentity($entityKey, $name);
        if (preg_match('/(?:kids?lock|child[ _-]?lock)/', $identity)) {
            return strpos($identity, 'bypass') === false ? 'child_lock' : '';
        }
        if (preg_match('/remote(?:ctrl|control)/', $identity)) {
            return 'remote_control';
        }
        if (preg_match('/filter.*(?:life|status|usage|remind)/', $identity)) {
            return 'filter';
        }
        if (preg_match('/detergent.*alarm/', $identity)) {
            return 'detergent_alert';
        }
        if (preg_match('/softener.*alarm/', $identity)) {
            return 'softener_alert';
        }
        if (preg_match('/detergent.*(?:left|level)/', $identity)) {
            return 'detergent';
        }
        if (preg_match('/softener.*(?:left|level)/', $identity)) {
            return 'softener';
        }
        if (preg_match('/(?:error|fault|warning|leak)/', $identity)) {
            return 'alert';
        }
        if (preg_match('/(?:tank|reservoir|réservoir).*(?:level|status|empty|full)/', $identity)) {
            return 'tank';
        }
        if (preg_match('/(?:battery|batterie)/', $identity)) {
            return 'battery';
        }
        return '';
    }

    /**
     * Indique si une unité représente un pourcentage.
     *
     * @param string $unit Unité à analyser.
     * @return bool
     */
    public static function isPercentageUnit($unit)
    {
        $unit = strtolower(trim((string) $unit));
        return in_array($unit, array('%', 'percent', 'percentage', 'pourcentage'), true);
    }

    /**
     * Normalise une valeur de pourcentage dans l'intervalle 0 à 100.
     *
     * @param mixed $value Valeur brute.
     * @return float
     */
    public static function percentageValue($value)
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (!is_numeric($value)) {
            return 0.0;
        }
        return max(0.0, min(100.0, (float) $value));
    }

    /**
     * Détermine si un libellé d'état correspond à un appareil en fonctionnement.
     *
     * @param mixed $value État brut ou traduit.
     * @return bool
     */
    public static function isOperatingState($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return false;
        }
        $value = function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);
        $value = strtr($value, array(
            'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ç' => 'c', 'é' => 'e',
            'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i',
            'ö' => 'o', 'ô' => 'o', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        ));
        if (preg_match('/(?:^|\b)(?:ready|pret|idle|pause|paused|stop|stopped|arrete|finished|termine|complete|completed|off)(?:\b|$)/', $value)) {
            return false;
        }
        return preg_match(
            '/(?:^|\b)(?:run|running|en cours|en curso|lauft|working|washing|lavage|rinse|rincage|spin|essorage|drying|sechage|heating|chauffage|cooking|cuisson|cleaning|nettoyage|cooling|refroidissement|purifying|dehumidifying|operation)(?:\b|$)/',
            $value
        ) === 1;
    }

    /**
     * Détecte les métadonnées techniques qui ne doivent pas encombrer le widget.
     *
     * @param string $identity Identité normalisée de la commande.
     * @return bool
     */
    private static function isTechnicalDetail($identity)
    {
        return preg_match(
            '/(?:supported|available|edit[ _-]?course|course.*table|washercourse|dryercourse|modelnum|serialnum|description|firmware|softwareversion|manufacturer|increment|dateutc|timestamp|device[ _-]?type|update.*allow|laundry.*out.*time|seamless.*control|usages.*db|most.*used|energy.*level.*set|special.*function|detergent.*(?:once|base|type)|drum.*clean.*log|time.*sync|battery.*resolution|(?:power|consumption|temperature|humidity).*(?:units?|date)|rawvalue)/',
            (string) $identity
        ) === 1;
    }

    /**
     * Identifie le rôle d'une information d'entretien.
     *
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return string Rôle reconnu, ou chaîne vide.
     */
    public static function maintenanceRole($entityKey, $name = '')
    {
        $identity = self::commandIdentity($entityKey, $name);
        if (strpos($identity, 'maintenance_drum_clean_status') !== false) {
            return 'drum_clean_status';
        }
        if (preg_match('/(?:drumclean|drum[ _-]clean).*proposal/', $identity)) {
            return 'drum_clean_threshold';
        }
        if (preg_match('/washingtimes|washing[ _-]times|lavages depuis/', $identity)) {
            return 'washing_count';
        }
        if (preg_match('/filter.*(?:life|status|remind|usage)/', $identity)) {
            return 'filter';
        }
        if (preg_match('/detergent.*(?:left|level)/', $identity)) {
            return 'detergent';
        }
        if (preg_match('/softener.*(?:left|level)/', $identity)) {
            return 'softener';
        }
        if (preg_match('/(?:^|[_\s\/-])alarms?(?:[_\s\/-]|$)/', $identity)) {
            return 'alarm';
        }
        if (preg_match('/(?:descal|selfclean|autoclean|tubclean)/', $identity)) {
            return 'cleaning';
        }
        return '';
    }

    /**
     * Identifie la mesure énergétique portée par une commande.
     *
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return string Rôle énergétique reconnu, ou chaîne vide.
     */
    public static function energyRole($entityKey, $name = '')
    {
        $identity = self::commandIdentity($entityKey, $name);
        if (preg_match('/(?:power|consumption).*(?:unit|date|utc|timestamp)/', $identity)) {
            return '';
        }
        if (strpos($identity, 'instantaneouspower') !== false) {
            return 'current_power';
        }
        if (strpos($identity, 'cumulativepower') !== false || strpos($identity, 'cumulativeconsumption') !== false) {
            return 'total_energy';
        }
        if (strpos($identity, 'energykw') !== false) {
            return 'cycle_energy';
        }
        return '';
    }

    /** Masque uniquement les anciennes listes de capacités prises pour des modes. */
    public static function hideRefrigeratorMode($deviceType, $entityKey, $listValue)
    {
        if ($deviceType !== 'refrigerator'
            || preg_match('/^mode_(?:vs_)?\d+_modes_/', (string) $entityKey) !== 1) { return false; }
        $values = array();
        foreach (explode(';', (string) $listValue) as $entry) {
            $value = trim(explode('|', $entry, 2)[0]);
            if ($value !== '') { $values[] = $value; }
        }
        if (!$values) { return false; }
        foreach ($values as $value) {
            if (preg_match('/^(?:HOMECARE_|ENERGY_REPORT_|[0-9]+K_REF_|SUPPORT_|WATERFILTER_|DEFROST_BLOCK_|CVN_)/', $value)) {
                continue;
            }
            if (strpos($value, 'RVACATION_') === 0 && !in_array('RVACATION_ON', $values, true)) { continue; }
            return false;
        }
        return true;
    }

    /** Les mesures génériques restent en Informations si les deux compartiments sont identifiés. */
    public static function redundantRefrigeratorTemperatures($deviceType, array $visibleInfoKeys)
    {
        if ($deviceType !== 'refrigerator') { return array(); }
        $compartments = array();
        $generic = array();
        foreach ($visibleInfoKeys as $key) {
            if (self::statusSlot($key) !== 'temperature') { continue; }
            $slot = self::statusDeduplicationKey($deviceType, $key);
            if (in_array($slot, array('temperature:fridge', 'temperature:freezer'), true)) {
                $compartments[$slot] = true;
            } else {
                $generic[$key] = true;
            }
        }
        return count($compartments) === 2 ? $generic : array();
    }

    /** Prefer Samsung's working mode resource when both representations are exposed. */
    public static function redundantClimateModes($type, array $visibleActionKeys)
    {
        if ($type !== 'airconditioner') { return array(); }
        $vendor = array(); $hidden = array();
        foreach ($visibleActionKeys as $key) {
            if (preg_match('/^mode_vs_(\d+)_modes_/', $key, $match)) { $vendor[$match[1]] = true; }
        }
        foreach ($visibleActionKeys as $key) {
            if (preg_match('/^mode_(\d+)_modes_/', $key, $match) && isset($vendor[$match[1]])) { $hidden[$key] = true; }
        }
        return $hidden;
    }

    /**
     * Retourne le libellé et l'icône adaptés à une commande du widget.
     *
     * @param string $deviceType Type d'appareil.
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $commandType Type Jeedom de la commande.
     * @param string $group Page du widget.
     * @param string $name Nom visible de la commande.
     * @return array{label:string,icon:string,asset:string}
     */
    public static function presentation($deviceType, $entityKey, $commandType, $group, $name = '')
    {
        $deviceType = self::profile($deviceType)['type'];
        $identity = self::commandIdentity($entityKey, $name);
        $presentation = array('label' => '', 'icon' => '', 'asset' => '');
        if ($deviceType === 'airconditioner') {
            if (preg_match('/^mode_(?:vs_)?\d+_modes_/', $entityKey)) {
                return array('label' => __('Mode de fonctionnement', __FILE__), 'icon' => 'fas fa-cog', 'asset' => '');
            }
            if (stripos($entityKey, '_option_Spi_') !== false) {
                return array('label' => __('Ionisation (SPI)', __FILE__), 'icon' => 'fas fa-wind', 'asset' => '');
            }
            if (stripos($entityKey, '_option_AirMonitoring_') !== false) {
                return array('label' => __('Surveillance de l’air (Samsung)', __FILE__), 'icon' => 'fas fa-eye', 'asset' => '');
            }
        }


        if (strpos($identity, 'washer_cycle') !== false) {
            return array('label' => __('Programme', __FILE__), 'icon' => '', 'asset' => 'washerCycle.svg');
        }
        if (strpos($identity, 'dryer_cycle') !== false) {
            return array('label' => __('Programme', __FILE__), 'icon' => '', 'asset' => 'dryerCycle.svg');
        }
        if (
            strpos($identity, 'course_') !== false
            && $group === 'settings'
            && preg_match('/(?:option_course|\bcycle\b|\bprogramme\b)/', $identity)
        ) {
            if (in_array($deviceType, array('oven', 'range', 'microwave'), true)) {
                return array('label' => __('Programme', __FILE__), 'icon' => '', 'asset' => 'ovenMode.svg');
            }
            $icon = $deviceType === 'dishwasher' ? 'fas fa-utensils' : 'fas fa-tshirt';
            return array('label' => __('Programme', __FILE__), 'icon' => $icon, 'asset' => '');
        }
        if (strpos($identity, 'watertemperature') !== false) {
            return array('label' => __('Température', __FILE__), 'icon' => '', 'asset' => 'temperature.svg');
        }
        if (strpos($identity, 'rinsecycles') !== false) {
            return array('label' => __('Rinçages', __FILE__), 'icon' => '', 'asset' => 'rinseCycles.svg');
        }
        if (strpos($identity, 'spinlevel') !== false) {
            return array('label' => __('Essorage', __FILE__), 'icon' => '', 'asset' => 'spinLevel.svg');
        }
        if (strpos($identity, 'bubblesoak') !== false) {
            return array('label' => __('Bubble Soak', __FILE__), 'icon' => '', 'asset' => 'washerBubbleSoak.svg');
        }
        if (strpos($identity, 'addwash') !== false) {
            return array('label' => __('Add Wash', __FILE__), 'icon' => 'fas fa-plus-circle', 'asset' => '');
        }
        if (strpos($identity, 'delay_') !== false) {
            return array('label' => __('Fin différée', __FILE__), 'icon' => 'fas fa-clock', 'asset' => '');
        }
        if (preg_match('/(?:temperature_desired|temperatureitem.*desired|setpoint)/', $identity)) {
            if ($deviceType === 'refrigerator') {
                $label = preg_match('/(?:freezer|cong[eé]lateur)/u', $identity)
                    ? __('Consigne congélateur', __FILE__)
                    : (preg_match('/(?:fridge|cooler|r[eé]frig[eé]rateur)/u', $identity)
                        ? __('Consigne réfrigérateur', __FILE__) : __('Consigne', __FILE__));
                return array('label' => $label, 'icon' => 'fas fa-bullseye', 'asset' => '');
            }
            return array('label' => __('Consigne', __FILE__), 'icon' => '', 'asset' => 'temperature.svg');
        }
        if (strpos($identity, 'drylevel') !== false) {
            return array('label' => __('Niveau de séchage', __FILE__), 'icon' => 'fas fa-layer-group', 'asset' => '');
        }
        if (preg_match('/(?:fanspeed|wind_strength|airflow)/', $identity)) {
            return array('label' => __('Ventilation', __FILE__), 'icon' => '', 'asset' => 'fanMode.svg');
        }
        if (preg_match('/(?:humidity_desired|humidity_target)/', $identity)) {
            return array('label' => __('Humidité souhaitée', __FILE__), 'icon' => 'fas fa-tint', 'asset' => '');
        }
        if (preg_match('/(?:dryingtime|timer)/', $identity)) {
            return array('label' => __('Durée', __FILE__), 'icon' => 'fas fa-clock', 'asset' => '');
        }
        if (strpos($identity, 'mode_') !== false && $group === 'settings') {
            if (in_array($deviceType, array('airconditioner', 'ehs'), true) && trim((string) $name) !== '') {
                return array('label' => $name, 'icon' => 'fas fa-cog', 'asset' => '');
            }
            if (in_array($deviceType, array('oven', 'range', 'microwave'), true)) {
                return array('label' => __('Mode', __FILE__), 'icon' => '', 'asset' => 'ovenMode.svg');
            }
            return array('label' => __('Mode', __FILE__), 'icon' => 'fas fa-cog', 'asset' => '');
        }
        if (strpos($identity, 'icemaker') !== false) {
            return array('label' => __('Glaçons', __FILE__), 'icon' => 'fas fa-cube', 'asset' => '');
        }
        if (strpos($identity, 'rapidfreez') !== false) {
            return array('label' => __('Congélation rapide', __FILE__), 'icon' => 'fas fa-snowflake', 'asset' => '');
        }
        if (strpos($identity, 'rapidfridge') !== false) {
            return array('label' => __('Refroidissement rapide', __FILE__), 'icon' => 'fas fa-temperature-low', 'asset' => '');
        }
        if (preg_match('/(?:upperlamp|displaylight)/', $identity)) {
            return array('label' => __('Éclairage', __FILE__), 'icon' => 'fas fa-lightbulb', 'asset' => '');
        }
        if (preg_match('/(?:specialzone|burner|powerlevel)/', $identity)) {
            return array('label' => __('Puissance', __FILE__), 'icon' => 'fas fa-fire', 'asset' => '');
        }

        $statusSlot = self::statusSlot($entityKey, $name, $deviceType);
        $statusPresentations = array(
            'state' => array('label' => __('État', __FILE__), 'icon' => 'fas fa-info-circle', 'asset' => ''),
            'remaining' => array('label' => __('Temps restant', __FILE__), 'icon' => 'fas fa-hourglass-half', 'asset' => ''),
            'progress' => array('label' => __('Progression', __FILE__), 'icon' => 'fas fas kiko-reload-arrow', 'asset' => ''),
            'power' => array('label' => __('Alimentation', __FILE__), 'icon' => 'fas fa-power-off', 'asset' => ''),
            'temperature' => array('label' => __('Température', __FILE__), 'icon' => 'fas fa-thermometer-half', 'asset' => ''),
            'door' => array('label' => __('Porte', __FILE__), 'icon' => 'fas fa-door-open', 'asset' => ''),
            'humidity' => array('label' => __('Humidité', __FILE__), 'icon' => 'fas fa-tint', 'asset' => ''),
            'quality' => array('label' => __('Qualité de l’air', __FILE__), 'icon' => 'fas fa-wind', 'asset' => ''),
            'level' => array('label' => __('Niveau', __FILE__), 'icon' => 'fas fa-water', 'asset' => ''),
            'battery' => array('label' => __('Batterie', __FILE__), 'icon' => 'fas fa-battery-half', 'asset' => ''),
            'instant_power' => array('label' => __('Puissance instantanée', __FILE__), 'icon' => 'fas fa-bolt', 'asset' => ''),
            'outdoor_temperature' => array('label' => __('Température extérieure', __FILE__), 'icon' => 'fas fa-temperature-low', 'asset' => ''),
        );
        if (($group === 'status' || ($deviceType === 'refrigerator' && $group === 'details'))
            && isset($statusPresentations[$statusSlot])) {
            if ($deviceType === 'refrigerator' && in_array($statusSlot, array('door', 'temperature'), true)) {
                $isFreezer = preg_match('/(?:freezer|cong[eé]lateur)/u', $identity);
                $isFridge = preg_match('/(?:fridge|cooler|r[eé]frig[eé]rateur)/u', $identity);
                if ($statusSlot === 'door' && $isFreezer) {
                    return array('label' => __('Porte congélateur', __FILE__), 'icon' => 'fas fa-door-open', 'asset' => '');
                }
                if ($statusSlot === 'door' && $isFridge) {
                    return array('label' => __('Porte réfrigérateur', __FILE__), 'icon' => 'fas fa-door-open', 'asset' => '');
                }
                if ($statusSlot === 'temperature' && $isFreezer) {
                    return array('label' => __('Température congélateur', __FILE__), 'icon' => 'fas fa-temperature-low', 'asset' => '');
                }
                if ($statusSlot === 'temperature' && $isFridge) {
                    return array('label' => __('Température réfrigérateur', __FILE__), 'icon' => 'fas fa-temperature-low', 'asset' => '');
                }
            }
            return $statusPresentations[$statusSlot];
        }

        $maintenancePresentations = array(
            'drum_clean_status' => array('label' => __('Nettoyage du tambour', __FILE__), 'icon' => 'fas fa-bell', 'asset' => ''),
            'drum_clean_threshold' => array('label' => __('Alerte après', __FILE__), 'icon' => 'fas fa-bullseye', 'asset' => ''),
            'washing_count' => array('label' => __('Depuis le dernier nettoyage', __FILE__), 'icon' => 'fas fa-redo', 'asset' => ''),
            'filter' => array('label' => __('État du filtre', __FILE__), 'icon' => 'fas fa-filter', 'asset' => ''),
            'detergent' => array('label' => __('Lessive', __FILE__), 'icon' => 'fas fa-soap', 'asset' => ''),
            'softener' => array('label' => __('Adoucissant', __FILE__), 'icon' => 'fas fa-tint', 'asset' => ''),
            'alarm' => array('label' => __('Alarmes actives', __FILE__), 'icon' => 'fas fa-exclamation-triangle', 'asset' => ''),
            'cleaning' => array('label' => __('Nettoyage', __FILE__), 'icon' => 'fas fa-magic', 'asset' => ''),
        );
        $maintenanceRole = self::maintenanceRole($entityKey, $name);
        if ($group === 'maintenance' && isset($maintenancePresentations[$maintenanceRole])) {
            return $maintenancePresentations[$maintenanceRole];
        }

        $energyPresentations = array(
            'current_power' => array('label' => __('Puissance actuelle', __FILE__), 'icon' => 'fas fa-bolt', 'asset' => ''),
            'total_energy' => array('label' => __('Consommation totale', __FILE__), 'icon' => 'fas fa-chart-line', 'asset' => ''),
            'cycle_energy' => array('label' => __('Consommation du cycle', __FILE__), 'icon' => 'fas fa-leaf', 'asset' => ''),
        );
        $energyRole = self::energyRole($entityKey, $name);
        if ($group === 'energy' && isset($energyPresentations[$energyRole])) {
            return $energyPresentations[$energyRole];
        }

        if ($group === 'details') {
            $detailPresentations = array(
                'child_lock' => array('label' => __('Sécurité enfants', __FILE__), 'icon' => 'fas fa-lock', 'asset' => ''),
                'remote_control' => array('label' => __('Contrôle à distance', __FILE__), 'icon' => 'fas fa-wifi', 'asset' => ''),
                'filter' => array('label' => __('État du filtre', __FILE__), 'icon' => 'fas fa-filter', 'asset' => ''),
                'detergent' => array('label' => __('Lessive restante', __FILE__), 'icon' => 'fas fa-soap', 'asset' => ''),
                'softener' => array('label' => __('Adoucissant restant', __FILE__), 'icon' => 'fas fa-tint', 'asset' => ''),
                'detergent_alert' => array('label' => __('Alerte de lessive', __FILE__), 'icon' => 'fas fa-bell', 'asset' => ''),
                'softener_alert' => array('label' => __('Alerte d’adoucissant', __FILE__), 'icon' => 'fas fa-bell', 'asset' => ''),
                'alert' => array('label' => __('Alerte', __FILE__), 'icon' => 'fas fa-exclamation-triangle', 'asset' => ''),
                'tank' => array('label' => __('Réservoir', __FILE__), 'icon' => 'fas fa-water', 'asset' => ''),
                'battery' => array('label' => __('Batterie', __FILE__), 'icon' => 'fas fa-battery-half', 'asset' => ''),
            );
            $detailRole = self::detailRole($entityKey, $name);
            if (isset($detailPresentations[$detailRole])) {
                return $detailPresentations[$detailRole];
            }
        }

        if ($group === 'settings') {
            $presentation['label'] = trim((string) preg_replace('/\s+-\s+(?:Choisir|Régler|Allumer|Éteindre)$/u', '', $name));
            $presentation['icon'] = 'fas fa-sliders-h';
        } elseif ($group === 'controls') {
            if (preg_match('/démarrer|\brun\b/', $identity)) {
                $presentation['icon'] = 'fas fa-play';
            } elseif (strpos($identity, 'pause') !== false) {
                $presentation['icon'] = 'fas fa-pause';
            } elseif (preg_match('/arrêter|\bstop\b|\bready\b/', $identity)) {
                $presentation['icon'] = 'fas fa-stop';
            } elseif (strpos($identity, 'power_') !== false) {
                $presentation['icon'] = 'fas fa-power-off';
            }
        }
        return $presentation;
    }

    /**
     * Returns a stable slot used to keep only one useful value of each kind
     * on the main page. Other values remain available on the information page.
     *
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return string Emplacement reconnu, ou chaîne vide.
     */
    public static function statusSlot($entityKey, $name = '', $deviceType = '')
    {
        $identity = self::commandIdentity($entityKey, $name);
        if (self::isTechnicalDetail($identity) || strpos($identity, 'airqualitystandard') !== false) {
            return '';
        }
        if ($deviceType === 'ehs') {
            if (self::energyRole($entityKey, $name) === 'current_power') {
                return 'instant_power';
            }
            if (preg_match('/^temperatures?_(?:outside|outdoor)_(?:vs_)?\d+_current_/', $identity)) {
                return 'outdoor_temperature';
            }
        }
        if (preg_match('/(?:remainingtime|remaining[ _-]time|temps restant|completiontime)/', $identity)) {
            return 'remaining';
        }
        if (preg_match('/(?:progresspercentage|progress[ _-]percentage|progression)/', $identity)) {
            return 'progress';
        }
        if (preg_match('/(?:operational_controls|operational.*state|machine.*state|job.*state|cavitystatus)/', $identity)) {
            return 'state';
        }
        if (preg_match('/(?:^|\s|_)power_(?:0_value|vs_0_power)|\balimentation\b/', $identity)) {
            return 'power';
        }
        if (preg_match('/(?:door.*state|contact.*state|état.*porte)/', $identity)) {
            return 'door';
        }
        if (preg_match('/(?:temperature_current|temperatureitem.*current|current.*temperature|roomtemperature|température actuelle)/', $identity)) {
            return 'temperature';
        }
        if (preg_match('/(?:humidity_current|current.*humidity|humidity_vs_\d+_humidity|humidité actuelle)/', $identity)) {
            return 'humidity';
        }
        if (preg_match('/(?:airquality|air[ _-]quality|pm1|pm2|pm10|dustlevel|cleanlevel)/', $identity)) {
            return 'quality';
        }
        if (preg_match('/(?:energy_battery_vs_\d+_battery_|\bbatterie\b)/', $identity)) {
            return 'battery';
        }
        if (preg_match('/(?:water.*level|tank.*level|niveau.*(?:eau|réservoir))/', $identity)) {
            return 'level';
        }
        return '';
    }

    /**
     * Retourne la clé utilisée pour dédupliquer les états principaux du widget.
     * Les réfrigérateurs conservent chaque capteur de porte car plusieurs
     * compartiments peuvent exposer simultanément leur propre état.
     *
     * @param string $deviceType Type d'appareil.
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return string
     */
    public static function statusDeduplicationKey($deviceType, $entityKey, $name = '')
    {
        $slot = self::statusSlot($entityKey, $name, $deviceType);
        if (
            self::profile($deviceType)['type'] !== 'refrigerator'
            || !in_array($slot, array('door', 'temperature'), true)
        ) {
            return $slot;
        }
        if ($slot === 'temperature') {
            $identity = self::commandIdentity($entityKey, $name);
            if (preg_match('/(?:freezer|cong[eé]lateur)/u', $identity)) { return 'temperature:freezer'; }
            if (preg_match('/(?:fridge|cooler|r[eé]frig[eé]rateur)/u', $identity)) { return 'temperature:fridge'; }
        }
        $identity = trim((string) $entityKey);
        if ($identity === '') {
            $identity = trim((string) $name);
        }
        return $slot . ':' . strtolower($identity);
    }

    /** Nombre maximal d'états principaux selon le profil d'appareil. */
    public static function statusLimit($deviceType)
    {
        return self::profile($deviceType)['type'] === 'refrigerator' ? 4 : ($deviceType === 'ehs' ? 5 : 3);
    }

    /**
     * Calcule l'ordre d'affichage d'un état principal.
     *
     * @param string $deviceType Type d'appareil.
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return int Priorité croissante.
     */
    public static function statusPriority($deviceType, $entityKey, $name = '')
    {
        $slot = self::statusSlot($entityKey, $name, $deviceType);
        $deviceType = self::profile($deviceType)['type'];
        $identity = self::commandIdentity($entityKey, $name);
        $priorities = array(
            'state' => 10,
            'remaining' => 20,
            'progress' => 30,
            'power' => 35,
            'temperature' => 40,
            'outdoor_temperature' => 42,
            'instant_power' => 45,
            'door' => 50,
            'humidity' => 60,
            'quality' => 70,
            'level' => 80,
            'battery' => 90,
        );
        if ($deviceType === 'refrigerator') {
            $priorities['temperature'] = 10;
            $priorities['door'] = 20;
            $priorities['power'] = 30;
            $priorities['state'] = 40;
        } elseif (in_array($deviceType, array('airconditioner', 'dehumidifier'), true)) {
            $priorities['temperature'] = 10;
            $priorities['humidity'] = 20;
            $priorities['power'] = 30;
            $priorities['state'] = 40;
        } elseif (in_array($deviceType, array('air_purifier', 'air_monitor'), true)) {
            $priorities['quality'] = 10;
            $priorities['humidity'] = 20;
            $priorities['battery'] = 30;
            $priorities['power'] = 35;
            $priorities['state'] = 40;
        }
        $priority = $priorities[$slot] ?? 100;
        if (in_array($deviceType, array('washer', 'dryer'), true)
            && strpos($identity, 'currentmachinestate') !== false) {
            $priority -= 4;
        } elseif (strpos($identity, 'operational_state_vs_0') !== false) {
            $priority -= 2;
        } elseif (strpos($identity, 'progress_time_set') !== false) {
            $priority += 5;
        }
        return $priority;
    }

    /**
     * Liste les familles d'appareils disposant d'un profil dédié.
     *
     * @return string[]
     */
    public static function supportedTypes()
    {
        return array(
            'washer', 'dryer', 'dishwasher', 'air_dresser', 'refrigerator',
            'airconditioner', 'air_purifier', 'air_monitor', 'dehumidifier', 'water_purifier', 'ehs',
            'oven', 'range', 'microwave', 'cooktop', 'gas_cooktop', 'induction_cooktop',
            'range_hood', 'vacuum_station',
        );
    }

    /**
     * Calcule l'ordre général d'une commande dans sa page.
     *
     * @param string $deviceType Type d'appareil.
     * @param string $entityKey Clé sémantique de l'entité.
     * @param string $name Nom visible de la commande.
     * @return int Priorité croissante.
     */
    public static function priority($deviceType, $entityKey, $name = '')
    {
        $identity = self::commandIdentity($entityKey, $name);
        $priorities = array(
            4 => array('alarms_vs', 'alarme'),
            5 => array('maintenance_drum_clean_status'),
            6 => array('drumcleanproposal', 'drum_clean_proposal'),
            7 => array('washingtimes', 'washing_times'),
            8 => array('instantaneouspower'),
            9 => array('cumulativepower'),
            10 => array('washer_cycle', 'dryer_cycle', 'mode_'),
            20 => array('watertemperature', 'temperature_desired', 'drylevel'),
            30 => array('rinsecycles', 'fanspeed', 'wind_strength', 'airflow'),
            40 => array('spinlevel', 'humidity_desired', 'powerlevel'),
            50 => array('addwash', 'bubblesoak', 'prewash', 'wrinkle', 'sanitize'),
            70 => array('operational_controls', 'run', 'démarrer'),
            71 => array('pause'),
            72 => array('ready', 'arrêter'),
            80 => array('delay_'),
            90 => array('power_'),
        );
        foreach ($priorities as $priority => $patterns) {
            if (self::containsAny($identity, $patterns)) {
                return $priority;
            }
        }
        $profile = self::profile($deviceType);
        return self::containsAny($identity, $profile['features']) ? 60 : 100;
    }

    /**
     * Recherche au moins un motif textuel dans une identité normalisée.
     *
     * @param string $identity Texte à analyser.
     * @param string[] $patterns Motifs recherchés.
     * @return bool
     */
    private static function containsAny($identity, $patterns)
    {
        foreach ((array) $patterns as $pattern) {
            if ($pattern !== '' && strpos($identity, strtolower($pattern)) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Utilise l'identifiant sémantique stable d'une commande pour le widget.
     * Le nom visible, modifiable par l'utilisateur, ne sert que de compatibilité
     * pour les anciennes commandes qui ne possèdent pas encore d'entityKey.
     *
     * @param string $entityKey Clé sémantique générée par LocalThings.
     * @param string $name Nom visible de la commande.
     * @return string
     */
    private static function commandIdentity($entityKey, $name = '')
    {
        $identity = trim((string) $entityKey);
        if ($identity === '') {
            $identity = trim((string) $name);
        }
        return function_exists('mb_strtolower')
            ? mb_strtolower($identity, 'UTF-8')
            : strtolower($identity);
    }

}
