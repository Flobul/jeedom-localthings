<?php

/**
 * Converts OCF resource representations to Jeedom command metadata.
 *
 * The map deliberately keeps every non-sensitive resource readable. Writable
 * controls are only exposed for Samsung resource shapes whose POST contract
 * is known, so an unknown field never becomes a dangerous guessed action.
 * Exception explicite (revue P3) : les propriétés média OCF standard
 * (networkaudio volume/mode/playback) sont exposées writables via le contrat
 * POST OCF générique ; elles ne sont pas encore validées sur matériel réel
 * (upstream #867/#868). Les appareils legacy 8888 restent en lecture seule.
 */
class LocalThingsMapper
{
    private const SENSITIVE_PATTERN = '/(?:password|passwd|token|secret|credential|certificate|privatekey|accesskey)/i';

    /** @var array<int,string> Hrefs métier exposés mais non modélisés (diagnostic, upstream #867). */
    private $unboundHrefs = array();

    /**
     * Déduit la famille de l'appareil depuis OCF et les ressources Samsung.
     *
     * @param array<string,array<string,mixed>> $resources Ressources indexées par URI.
     * @param array<string,mixed> $identity Identité OCF facultative.
     * @return string Type d'appareil normalisé.
     */
    public function deviceType($resources, $identity = array())
    {
        // Les signatures combinent plusieurs ressources réellement exposées.
        // Elles passent avant les métadonnées, car certains appareils comme
        // le Qooker se déclarent génériquement comme four tout en exposant une
        // surface de commande de micro-ondes.
        $mode = $resources['/mode/vs/0'] ?? array();
        $modeOptions = is_array($mode['x.com.samsung.da.options'] ?? null)
            ? $mode['x.com.samsung.da.options']
            : array();
        $supportedModes = is_array($mode['x.com.samsung.da.supportedModes'] ?? null)
            ? $mode['x.com.samsung.da.supportedModes']
            : array();
        $hasBakeMode = false;
        foreach ($supportedModes as $supportedMode) {
            if (is_string($supportedMode) && stripos($supportedMode, 'Bake') !== false) {
                $hasBakeMode = true;
                break;
            }
        }
        $hasDeviceType = false;
        $operationStates = 0;
        foreach ($modeOptions as $option) {
            if (!is_string($option)) {
                continue;
            }
            $hasDeviceType = $hasDeviceType || strpos($option, 'DeviceType_') === 0;
            if (strpos($option, 'OperationState') === 0) {
                $operationStates++;
            }
        }
        if ($hasDeviceType && $operationStates >= 2) {
            return 'gas_cooktop';
        }
        if (isset($resources['/hood/fanspeed/vs/0'], $resources['/hood/lamp/vs/0'])) {
            return 'range_hood';
        }
        if (isset($resources['/oven/vs/0'])) {
            if (count(array_intersect(array('MicroWave', 'MicroWaveGrill', 'MicroWaveConvection'), $supportedModes)) > 0) {
                return 'microwave';
            }
            if (
                $hasBakeMode
                && (isset($resources['/cooktopmonitoring/vs/0']) || isset($resources['/cooktop/status/vs/0']))
            ) {
                return 'range';
            }
        }

        // Samsung déclare aussi ses EHS comme oic.d.airconditioner. Le kit Wi-Fi
        // MIM-H04EN n'est classé EHS que lorsque plusieurs surfaces métier PAC
        // concordent ; une seule ressource de diagnostic EHS ne suffit pas.
        $ehsSignatures = 0;
        foreach (array(
            '/mode/dhw/vs/0', '/power/dhw/vs/0', '/temperatures/dhw/vs/0',
            '/temperatures/zone2/indoor/vs/0', '/controllerstatus/ehs/vs/0',
        ) as $ehsHref) {
            if (isset($resources[$ehsHref])) { $ehsSignatures++; }
        }
        if ($ehsSignatures >= 2
            && (isset($resources['/mode/dhw/vs/0']) || isset($resources['/temperatures/dhw/vs/0']))) {
            return 'ehs';
        }
        $information = $resources['/information/vs/0'] ?? array();
        foreach (array($identity['model'] ?? '', $information['x.com.samsung.da.modelNum'] ?? '') as $candidateModel) {
            $modelFamily = strtoupper(explode('|', (string) $candidateModel, 2)[0]);
            if (in_array('EHS', preg_split('/[^A-Z0-9]+/', $modelFamily), true)) {
                return 'ehs';
            }
        }
        $types = (array) ($identity['device_types'] ?? array());
        $ocfTypes = array(
            'oic.d.airconditioner' => 'airconditioner',
            'oic.d.airpurifier' => 'air_purifier',
            'oic.d.dishwasher' => 'dishwasher',
            'oic.d.dryer' => 'dryer',
            'oic.d.oven' => 'oven',
            'oic.d.range' => 'range',
            'oic.d.refrigerator' => 'refrigerator',
            'oic.d.krefrigerator' => 'refrigerator',
            'oic.d.washer' => 'washer',
            // Média et petits appareils (upstream #868/#867/#891) : le peer PSK P1
            // débloque l'authentification ; ces types routent vers un profil dédié.
            'oic.d.tv' => 'tv',
            'oic.d.networkaudio' => 'soundbar',
            'x.com.st.d.networkaudio' => 'soundbar',
            'oic.d.monitor' => 'monitor',
            'oic.d.light' => 'light',
            'oic.d.switch' => 'switch',
            'oic.d.fan' => 'fan',
            'oic.d.thermostat' => 'thermostat',
            'oic.d.vacuum' => 'vacuum',
            'oic.d.robotcleaner' => 'vacuum',
            'x.com.st.d.airqualitysensor' => 'air_monitor',
            'x.com.st.d.dehumidifier' => 'dehumidifier',
            'x.com.st.d.hood' => 'range_hood',
            'x.com.st.d.stickcleaner' => 'vacuum_station',
            'x.com.st.d.steamcloset' => 'air_dresser',
            'x.com.st.d.winecellar' => 'refrigerator',
        );
        foreach ($types as $type) {
            if (isset($ocfTypes[$type])) {
                return $ocfTypes[$type];
            }
        }

        $information = $resources['/information/vs/0'] ?? array();
        $model = strtoupper((string) ($information['x.com.samsung.da.modelNum'] ?? ''));
        $description = strtoupper((string) ($information['x.com.samsung.da.description'] ?? ''));
        $tokens = preg_split('/[^A-Z0-9]+/', explode('|', $model, 2)[0] . ' ' . explode('/', $description, 2)[0]);
        $tokenMap = array(
            'REF' => 'refrigerator',
            'RAC' => 'airconditioner',
            'PRAC' => 'airconditioner',
            'KRAC' => 'airconditioner',
            'WAC' => 'airconditioner',
            'FAC' => 'airconditioner',
            'CAWW' => 'airconditioner',
            'CAC' => 'airconditioner',
            'ARA' => 'airconditioner',
            'DHM' => 'dehumidifier',
            'EHS' => 'ehs',
            'TVTL' => 'air_purifier',
            'VTWW' => 'air_purifier',
            'AVT' => 'air_purifier',
            'AIR' => 'air_purifier',
            'ASM' => 'air_monitor',
            'WATERPURIFIER' => 'water_purifier',
            'ADW' => 'dishwasher',
            'AHD' => 'range_hood',
            'RANGE' => 'range',
            'OVEN' => 'oven',
            'MICROWAVE' => 'microwave',
            'COOKTOP' => 'induction_cooktop',
            'CT' => 'gas_cooktop',
            'VSKR' => 'vacuum_station',
            'VSWW' => 'vacuum_station',
            'DF' => 'air_dresser',
        );
        if (in_array('REF', $tokens, true) && in_array('WATERPURIFIER', $tokens, true)) {
            return 'water_purifier';
        }
        foreach ($tokens as $token) {
            if (isset($tokenMap[$token])) {
                return $tokenMap[$token];
            }
        }
        if (
            isset($resources['/washer/vs/0'])
            && stripos($model . ' ' . $description, 'ONEBODY') !== false
        ) {
            return 'washer';
        }
        foreach (array_reverse(explode('_', explode('/', $description, 2)[0])) as $segment) {
            $prefix = substr($segment, 0, 2);
            if (in_array($prefix, array('WW', 'WD', 'WF', 'WV', 'WA'), true)) {
                return 'washer';
            }
            if ($prefix === 'DV') {
                return 'dryer';
            }
            if ($prefix === 'DW') {
                return 'dishwasher';
            }
        }
        if (isset($resources['/hood/fanspeed/vs/0'])) {
            return 'range_hood';
        }
        if (
            isset($resources['/oven/vs/0'])
            && (isset($resources['/cooktop/status/vs/0']) || isset($resources['/cooktopmonitoring/vs/0']))
        ) {
            return 'range';
        }
        if (isset($resources['/oven/vs/0'])) {
            return 'oven';
        }
        if (isset($resources['/dryer/vs/0'])) {
            return 'dryer';
        }
        if (isset($resources['/refrigeration/vs/0']) || isset($resources['/icemaker/vs/0'])) {
            return 'refrigerator';
        }
        if (isset($resources['/wind/strength/vs/0']) || isset($resources['/airflow/0'])) {
            // Plusieurs cartes Samsung ne publient que les deux ressources de température propriétaires.
            $modes = $resources['/mode/vs/0']['x.com.samsung.da.supportedModes'] ?? array();
            $vendorAc = isset($resources['/temperature/control/vs/0'], $resources['/temperatures/vs/0'])
                && is_array($modes) && in_array('Cool', $modes, true);
            return isset($resources['/temperature/desired/0']) || $vendorAc ? 'airconditioner' : 'air_purifier';
        }
        return 'unknown';
    }

    /**
     * Transforme les ressources locales en métadonnées et états de commandes.
     *
     * @param array<string,array<string,mixed>> $resources Ressources indexées par URI.
     * @return array{entities:array<int,array<string,mixed>>,states:array<string,mixed>}
     */
    public function map($resources)
    {
        $entities = array();
        $states = array();
        $this->unboundHrefs = array();
        foreach ($resources as $href => $representation) {
            if (!is_string($href) || !is_array($representation)) {
                continue;
            }
            $bound = false;
            foreach ($representation as $field => $rawValue) {
                if (!$this->includeField($href, $field) || $this->skipFallbackField($href, $field, $resources)) {
                    continue;
                }
                $bound = true;
                $key = $this->entityKey($href, $field);
                $value = $this->displayValue($href, $field, $rawValue, $representation);
                $actions = $this->actionsFor(
                    $href,
                    $field,
                    $rawValue,
                    $representation,
                    $resources
                );
                foreach ($actions as &$action) {
                    $action['target'] = $key;
                }
                unset($action);
                $subtype = $this->subtype($href, $field, $rawValue, $actions);
                $unit = $subtype === 'string' && $this->hasActionSubtype($actions, 'select')
                    ? ''
                    : $this->unit($href, $field, $representation, $rawValue);
                $entity = array(
                    'key' => $key,
                    'name' => $href === '/mode/vs/0' && $field === 'x.com.samsung.da.modes'
                        && count($actions) === 0
                        && count($this->readOnlyModeTokens($representation)) > 0
                        ? __('Mode', __FILE__)
                        : $this->humanName($href, $field),
                    'platform' => $this->platform($href, $field, $rawValue, $actions),
                    'type' => 'info',
                    'subtype' => $subtype,
                    'unit' => $unit,
                    'category' => $this->category($href, $field),
                    'value' => $value,
                    'options' => $this->optionsFor($field, $rawValue, $representation, $href),
                    'actions' => $actions,
                );
                if ($actions && (($href === '/airflow/vs/0' && $field === 'x.com.samsung.da.speedLevel')
                    || ($href === '/wind/strength/vs/0' && $field === 'x.com.samsung.da.modes'))
                    && $this->deviceType($resources) === 'airconditioner') {
                    $entity['name'] = __('Ventilation', __FILE__);
                    $entity['options'] = array_column($actions[0]['options'] ?? array(), 'value');
                }
                $entities[] = $entity;
                $states[$key] = $value;
            }
            if (!$bound && strpos($href, '/oic/') !== 0) {
                $this->unboundHrefs[] = $href;
            }
        }
        $this->appendOptionEntities($resources, $entities, $states);
        $this->appendAirConditionerOptionEntities($resources, $entities, $states);
        $this->appendCycleEntity($resources, $entities, $states);
        $this->appendOperationalEntities($resources, $entities, $states);
        $this->appendAirQualityEntities($resources, $entities, $states);
        $this->appendTemperatureEntities($resources, $entities, $states);
        $this->appendMaintenanceSummary($resources, $entities, $states);
        $this->ensureUniqueEntityNames($entities);
        return array('entities' => $entities, 'states' => $states, 'unbound_hrefs' => $this->unboundHrefs);
    }

    /**
     * Hrefs métier exposés par l'appareil mais non modélisés (diagnostic, upstream #867).
     * N'inclut pas les ressources structurelles /oic/* ; ne contient aucun secret.
     *
     * @return array<int,string>
     */
    public function unboundHrefs()
    {
        return $this->unboundHrefs;
    }

    /**
     * Extrait les mesures lisibles des tableaux `/sensors/vs/0`.
     *
     * Cette forme est commune aux analyseurs d'air, purificateurs et hottes
     * Samsung. Le second élément de certaines valeurs est un indice de classe
     * propre au firmware et reste volontairement ignoré.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités complétées.
     * @param array<string,mixed> $states États complétés.
     * @return void
     */
    private function appendAirQualityEntities($resources, &$entities, &$states)
    {
        $items = $resources['/sensors/vs/0']['x.com.samsung.da.items'] ?? array();
        if (!is_array($items)) {
            return;
        }
        $definitions = array(
            'CleanLevel' => array(__('Qualité de l’air', __FILE__), ''),
            'Odor' => array(__('Niveau d’odeurs', __FILE__), ''),
            'Dust' => array(__('Particules PM10', __FILE__), 'µg/m³'),
            'FineDust' => array(__('Particules PM2,5', __FILE__), 'µg/m³'),
            'SuperFineDust' => array(__('Particules PM1', __FILE__), 'µg/m³'),
            'CO2' => array(__('CO₂', __FILE__), 'ppm'),
        );
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = (string) ($item['x.com.samsung.da.type'] ?? '');
            if (!isset($definitions[$type])) {
                continue;
            }
            $value = $item['x.com.samsung.da.value'] ?? null;
            if (is_array($value)) {
                $value = reset($value);
            }
            if (!is_numeric($value)) {
                continue;
            }
            $value = strpos((string) $value, '.') === false ? (int) $value : (float) $value;
            $key = $this->entityKey('/sensors/vs/0', 'sensorItem.' . $type);
            $entities[] = array(
                'key' => $key,
                'name' => $definitions[$type][0],
                'platform' => 'sensor',
                'type' => 'info',
                'subtype' => 'numeric',
                'unit' => $definitions[$type][1],
                'category' => 'air_quality',
                'value' => $value,
                'options' => array(),
                'actions' => array(),
            );
            $states[$key] = $value;
        }
    }

    /**
     * Extrait la température courante et la consigne du tableau Samsung.
     *
     * Les climatiseurs TP2X ne publient pas toujours les ressources OCF
     * `/temperature/current/0` et `/temperature/desired/0`. Leur unique source
     * est alors `/temperatures/vs/0`, dont chaque zone est décrite dans
     * `x.com.samsung.da.items`.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités complétées.
     * @param array<string,mixed> $states États complétés.
     * @return void
     */
    private function appendTemperatureEntities($resources, &$entities, &$states)
    {
        $href = '/temperatures/vs/0';
        $items = $resources[$href]['x.com.samsung.da.items'] ?? array();
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['x.com.samsung.da.id'] ?? $index);
            $description = trim((string) ($item['x.com.samsung.da.description'] ?? ''));
            $unit = $this->normalizeUnit($item['x.com.samsung.da.unit'] ?? 'Celsius') ?: '°C';
            $suffix = $description !== '' && strcasecmp($description, 'Temperature') !== 0
                ? ' - ' . $description
                : '';

            $current = $item['x.com.samsung.da.current'] ?? null;
            if (is_numeric($current)) {
                $current = $current + 0;
                $currentKey = $this->entityKey($href, 'temperatureItem.' . $id . '.current');
                $entities[] = array(
                    'key' => $currentKey,
                    'name' => __('Température actuelle', __FILE__) . $suffix,
                    'platform' => 'sensor',
                    'type' => 'info',
                    'subtype' => 'numeric',
                    'unit' => $unit,
                    'category' => '',
                    'value' => $current,
                    'options' => array(),
                    'actions' => array(),
                );
                $states[$currentKey] = $current;
            }

            $desired = $item['x.com.samsung.da.desired'] ?? null;
            $minimum = $item['x.com.samsung.da.minimum'] ?? null;
            $maximum = $item['x.com.samsung.da.maximum'] ?? null;
            if (!is_numeric($desired)) {
                continue;
            }
            $desired = $desired + 0;
            $desiredKey = $this->entityKey($href, 'temperatureItem.' . $id . '.desired');
            $actions = array();
            if (is_numeric($minimum) && is_numeric($maximum)) {
                $step = $item['x.com.samsung.da.increment'] ?? 1;
                $recipe = array(
                    'href' => $href,
                    'field' => 'x.com.samsung.da.items',
                    'encoding' => 'temperature_item',
                    'item_id' => $id,
                    'min' => $minimum + 0,
                    'max' => $maximum + 0,
                    'step' => is_numeric($step) ? $step + 0 : 1,
                );
                $action = $this->valueAction('set', __('Régler', __FILE__), 'slider', $recipe);
                $action['min'] = $minimum + 0;
                $action['max'] = $maximum + 0;
                $action['step'] = is_numeric($step) ? $step + 0 : 1;
                $action['unit'] = $unit;
                $actions[] = $action;
            }
            $entities[] = array(
                'key' => $desiredKey,
                'name' => __('Température de consigne', __FILE__) . $suffix,
                'platform' => count($actions) > 0 ? 'slider' : 'sensor',
                'type' => 'info',
                'subtype' => 'numeric',
                'unit' => $unit,
                'category' => '',
                'value' => $desired,
                'options' => array(),
                'actions' => $actions,
            );
            $states[$desiredKey] = $desired;
        }
    }

    /**
     * Construit le chemin et le corps CBOR correspondant à une action Jeedom.
     *
     * @param array<string,mixed> $recipe Recette d'écriture générée au mapping.
     * @param mixed $value Valeur demandée.
     * @param array<string,array<string,mixed>> $resources État courant des ressources.
     * @return array{path:string[],body:array<string,mixed>,method:string}
     */
    public function buildWrite($recipe, $value, $resources)
    {
        if (!is_array($recipe) || empty($recipe['href'])) {
            throw new InvalidArgumentException(__('Recette d’écriture LocalThings invalide', __FILE__));
        }
        $href = (string) $recipe['href'];
        $field = (string) ($recipe['field'] ?? '');
        $encoding = (string) ($recipe['encoding'] ?? 'same');
        $ehs = isset($resources['/mode/dhw/vs/0'])
            || isset($resources['/power/dhw/vs/0'])
            || isset($resources['/temperatures/dhw/vs/0']);
        // Compatibilité des commandes d'alimentation EHS déjà installées :
        // la ressource générique peut acquitter sans piloter la PAC.
        if ($href === '/power/0' && $field === 'value' && $encoding === 'bool'
            && $ehs
            && isset($resources['/power/vs/0']['x.com.samsung.da.power'])) {
            $href = '/power/vs/0';
            $field = 'x.com.samsung.da.power';
            $encoding = 'on_off';
        }
        $representation = $resources[$href] ?? array();
        if (self::isFanMetadata($href, $field)
            || ($href === '/mode/0' && $field === 'modes' && is_string($value) && strpos($value, 'HOMECARE_') === 0)) {
            throw new InvalidArgumentException(__('Valeur absente de la liste autorisée', __FILE__));
        }
        if ($href === '/mode/vs/0' && $field === 'x.com.samsung.da.modes') {
            // Les scénarios peuvent conserver une recette créée avant le filtrage.
            $modeRepresentation = $representation;
            $modeRepresentation[$field] = is_scalar($value) ? array((string) $value) : array();
            if (!is_scalar($value)
                || in_array((string) $value, $this->readOnlyModeTokens($modeRepresentation), true)) {
                throw new InvalidArgumentException(__('Valeur absente de la liste autorisée', __FILE__));
            }
        }
        if (isset($recipe['allowed'])) {
            $allowed = is_array($recipe['allowed'])
                ? array_map('strval', $recipe['allowed'])
                : array();
            if (!is_scalar($value) || !in_array((string) $value, $allowed, true)) {
                throw new InvalidArgumentException(__('Valeur absente de la liste autorisée', __FILE__));
            }
        }
        if (
            $href === '/mode/convenient/vs/0'
            && (string) $value === 'Nano'
            && isset($resources['/modeoption/windfree/vs/0'])
            && is_array($resources['/modeoption/windfree/vs/0'])
            && array_key_exists('x.com.samsung.da.windfree', $resources['/modeoption/windfree/vs/0'])
        ) {
            $href = '/modeoption/windfree/vs/0';
            $field = 'x.com.samsung.da.windfree';
            $encoding = 'on_off';
            $value = true;
        }

        // EHS : conserver le type annoncé par la ressource (mbillow #966).
        // Le MIM-H04EN attend un nombre ; les cartes TP1X renvoient du texte.
        // Valider avant toute conversion des anciennes recettes (integer, etc.).
        if ($field === 'x.com.samsung.da.desired'
            && (in_array($href, array('/temperatures/zone2/indoor/vs/0',
                '/temperatures/dhw/vs/0'), true)
                || ($href === '/temperatures/indoor/vs/0' && $ehs))) {
            $encoding = 'ehs_temperature';
        }
        switch ($encoding) {
            case 'airflow_level':
                if ($href !== '/airflow/vs/0' || $field !== 'x.com.samsung.da.speedLevel'
                    || (!is_string($value) && !is_int($value))
                    || !in_array((string) $value, $this->airflowLevels($resources), true)) {
                    throw new InvalidArgumentException(__('Valeur absente de la liste autorisée', __FILE__));
                }
                $bodyValue = (string) $value;
                break;
            case 'ehs_temperature':
                if (!is_numeric($value) || !is_finite((float) $value)) {
                    throw new InvalidArgumentException(__('Valeur numérique invalide', __FILE__));
                }
                $number = (float) $value;
                $sample = $representation[$field] ?? null;
                if (is_float($sample)) {
                    $bodyValue = $number;
                } elseif (is_int($sample)) {
                    $bodyValue = floor($number) === $number
                        && $number >= PHP_INT_MIN && $number < PHP_INT_MAX
                        ? (int) $number : $number;
                } else {
                    $bodyValue = json_encode($number, JSON_PRESERVE_ZERO_FRACTION);
                }
                break;
            case 'bool':
                $bodyValue = $this->toBoolean($value);
                break;
            case 'on_off':
                $bodyValue = $this->toBoolean($value) ? 'On' : 'Off';
                break;
            case 'enable_ready':
                $bodyValue = $this->toBoolean($value) ? 'Enable' : 'Ready';
                break;
            case 'lower_on_off':
                $bodyValue = $this->toBoolean($value) ? 'on' : 'off';
                break;
            case 'mode_list':
                $bodyValue = array($value);
                break;
            case 'mode_option':
                $modes = $representation['x.com.samsung.da.modes'] ?? array();
                $supported = $representation['x.com.samsung.da.supportedOptions'] ?? array();
                if (!is_array($modes) || !is_array($supported) || !in_array($value, $supported, true)) {
                    throw new InvalidArgumentException(__('Programme Samsung invalide', __FILE__));
                }
                $bodyValue = array();
                $replaced = false;
                foreach ($modes as $mode) {
                    if (in_array($mode, $supported, true)) {
                        if (!$replaced) {
                            $bodyValue[] = $value;
                            $replaced = true;
                        }
                        continue;
                    }
                    $bodyValue[] = $mode;
                }
                if (!$replaced) {
                    $bodyValue[] = $value;
                }
                break;
            case 'temperature_item':
                if (!is_numeric($value)) {
                    throw new InvalidArgumentException(__('Valeur numérique invalide', __FILE__));
                }
                $numericValue = (float) $value;
                $minimum = isset($recipe['min']) && is_numeric($recipe['min'])
                    ? (float) $recipe['min']
                    : null;
                $maximum = isset($recipe['max']) && is_numeric($recipe['max'])
                    ? (float) $recipe['max']
                    : null;
                if (($minimum !== null && $numericValue < $minimum) || ($maximum !== null && $numericValue > $maximum)) {
                    throw new InvalidArgumentException(__('Température de consigne hors limites', __FILE__));
                }
                $step = isset($recipe['step']) && is_numeric($recipe['step']) && (float) $recipe['step'] > 0
                    ? (float) $recipe['step']
                    : 1.0;
                $quantized = round(round($numericValue / $step) * $step, 2);
                $bodyValue = array(array(
                    'x.com.samsung.da.id' => (string) ($recipe['item_id'] ?? '0'),
                    'x.com.samsung.da.desired' => (string) ($quantized + 0),
                ));
                break;
            case 'integer':
                if (!is_numeric($value)) {
                    throw new InvalidArgumentException(__('Valeur numérique invalide', __FILE__));
                }
                $bodyValue = (int) $value;
                break;
            case 'number':
                if (!is_numeric($value)) {
                    throw new InvalidArgumentException(__('Valeur numérique invalide', __FILE__));
                }
                $bodyValue = $value + 0;
                break;
            case 'numeric_string':
                if (!is_numeric($value)) {
                    throw new InvalidArgumentException(__('Valeur numérique invalide', __FILE__));
                }
                $bodyValue = (string) $value;
                break;
            case 'boolean_string':
                $bodyValue = $this->toBoolean($value) ? 'true' : 'false';
                break;
            case 'delay_hours':
                if (!is_numeric($value)) {
                    throw new InvalidArgumentException(__('Durée invalide', __FILE__));
                }
                $numericValue = (float) $value;
                $minimum = isset($recipe['min']) && is_numeric($recipe['min']) ? (float) $recipe['min'] : 0.0;
                $maximum = isset($recipe['max']) && is_numeric($recipe['max']) ? (float) $recipe['max'] : 24.0;
                if ($numericValue < $minimum || $numericValue > $maximum) {
                    throw new InvalidArgumentException(__('Durée hors limites', __FILE__));
                }
                $minutes = (int) round($numericValue * 60);
                $bodyValue = sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
                if (array_key_exists('x.com.samsung.da.delayEndTime', $representation)) {
                    $field = 'x.com.samsung.da.delayEndTime';
                }
                break;
            case 'option_on_off':
                $bodyValue = array(
                    (string) ($recipe['prefix'] ?? '')
                    . '_'
                    . ($this->toBoolean($value) ? 'On' : 'Off')
                );
                break;
            case 'option_token':
                if (isset($recipe['allowed'])
                    && (!is_array($recipe['allowed']) || !in_array((string) $value, $recipe['allowed'], true))) {
                    throw new InvalidArgumentException(__('Option Samsung invalide', __FILE__));
                }
                if (isset($recipe['min'], $recipe['max'])) {
                    if (!is_numeric($value)
                        || (float) $value < (float) $recipe['min']
                        || (float) $value > (float) $recipe['max']) {
                        throw new InvalidArgumentException(__('Valeur Samsung hors limites', __FILE__));
                    }
                    $value = (string) (int) round((float) $value);
                }
                $bodyValue = array(
                    (string) ($recipe['prefix'] ?? '') . '_' . (string) $value
                );
                break;
            case 'fixed':
                $bodyValue = $recipe['fixed'] ?? null;
                break;
            case 'same':
            default:
                $bodyValue = $value;
                break;
        }
        if ($field === '') {
            throw new InvalidArgumentException(__('Champ d’écriture LocalThings absent', __FILE__));
        }
        return array(
            'path' => array_values(array_filter(explode('/', trim($href, '/')), 'strlen')),
            'body' => array($field => $bodyValue),
            // Malgré son nom _async_put, le client de référence émet POST.
            'method' => 'post',
        );
    }

    /**
     * Détermine si l'appareil autorise les commandes distantes.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @return bool
     */
    public function remoteControlEnabled($resources)
    {
        if (isset($resources['/remotectrl/0'])) {
            return $this->toBoolean($resources['/remotectrl/0']['value'] ?? false);
        }
        if (isset($resources['/remotectrl/vs/0'])) {
            return $this->toBoolean(
                $resources['/remotectrl/vs/0']['x.com.samsung.da.remoteControlEnabled'] ?? false
            );
        }
        return true;
    }

    /** Les libellés et capacités décrivent le sélecteur, pas des cibles d'écriture. */
    private static function isFanMetadata($href, $field)
    {
        return ($href === '/wind/strength/vs/0' && $field === 'x.com.samsung.da.modesName')
            || ($href === '/airflow/vs/0' && $field === 'x.com.samsung.da.supportedSpeedLevels');
    }

    /** Les cartes ARTIK utilisent speedLevel (texte), les plus récentes /wind/strength. */
    private function airflowLevels($resources)
    {
        $airflow = $resources['/airflow/vs/0'] ?? array();
        $current = $airflow['x.com.samsung.da.speedLevel'] ?? null;
        if ((!is_string($current) && !is_int($current)) || !preg_match('/^[0-4]$/D', (string) $current)
            || isset($resources['/wind/strength/vs/0']) || $this->deviceType($resources) !== 'airconditioner') {
            return array();
        }
        $levels = array('0', '1', '2', '3', '4');
        $field = 'x.com.samsung.da.supportedSpeedLevels';
        if (!array_key_exists($field, $airflow)) {
            // /information est filtré sur le trajet réel. Identifier la variante HVAC
            // par les deux représentations de vitesse et ses modes de fonctionnement.
            $modes = $resources['/mode/vs/0']['x.com.samsung.da.supportedModes']
                ?? ($resources['/mode/0']['supportedModes'] ?? array());
            $speed = $resources['/airflow/0']['speed'] ?? null;
            return is_scalar($speed) && (string) $speed === (string) $current && is_array($modes)
                && in_array('Wind', $modes, true) && in_array('Cool', $modes, true) ? $levels : array();
        }
        if (!is_array($airflow[$field])) { return array(); }
        $allowed = array();
        foreach ($airflow[$field] as $level) {
            if ((is_string($level) || is_int($level)) && in_array((string) $level, $levels, true)) {
                $allowed[] = (string) $level;
            }
        }
        return array_values(array_unique($allowed));
    }

    private function fanOptions($options, $representation)
    {
        $labels = array('auto', 'low', 'medium', 'high', 'Turbo');
        $names = $representation['x.com.samsung.da.modesName'] ?? array();
        $codes = $representation['x.com.samsung.da.supportedModes'] ?? array();
        $choices = $this->labelOptions('', $options);
        foreach ($choices as &$choice) {
            $code = $choice['value'];
            $index = is_array($codes) ? array_search($code, $codes, true) : false;
            $name = $index !== false && is_array($names) && isset($names[$index]) && is_string($names[$index])
                ? $names[$index] : ($labels[$code] ?? $code);
            $choice['label'] = $this->optionLabel('', strtolower($name) === 'mid' ? 'medium' : $name);
        }
        unset($choice);
        return $choices;
    }

    /**
     * Génère uniquement les actions dont le contrat d'écriture est connu.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param mixed $value Valeur actuelle.
     * @param array<string,mixed> $representation Représentation de la ressource.
     * @param array<string,array<string,mixed>> $resources Ensemble des ressources.
     * @return array<int,array<string,mixed>>
     */
    private function actionsFor($href, $field, $value, $representation, $resources)
    {
        $actions = array();
        $recipe = array('href' => $href, 'field' => $field);
        if ($href === '/airflow/vs/0' && $field === 'x.com.samsung.da.speedLevel'
            && $this->deviceType($resources) === 'airconditioner') {
            $levels = $this->airflowLevels($resources);
            $recipe['encoding'] = 'airflow_level';
            return !$levels ? array() : array($this->valueAction('set', __('Choisir', __FILE__), 'select',
                $recipe, $this->fanOptions($levels, $representation)));
        }
        $ehsVendorPower = isset($resources['/power/vs/0'])
            && (isset($resources['/mode/dhw/vs/0'])
                || isset($resources['/power/dhw/vs/0'])
                || isset($resources['/temperatures/dhw/vs/0']));

        if ($href === '/power/0' && $field === 'value') {
            if ($ehsVendorPower || !$this->modelAllowsPowerOnOff($resources)) {
                return array();
            }
            $recipe['encoding'] = 'bool';
            return $this->switchActions($recipe);
        }
        if (
            preg_match('#^/power(?:/[^/]+)?/vs/0$#', $href)
            && $field === 'x.com.samsung.da.power'
        ) {
            if (
                $href === '/power/vs/0'
                && ((isset($resources['/power/0']) && !$ehsVendorPower)
                    || !$this->modelAllowsPowerOnOff($resources))
            ) {
                return array();
            }
            $recipe['encoding'] = 'on_off';
            return $this->switchActions($recipe);
        }
        if ($href === '/dnd/vs/0' && $field === 'x.com.samsung.da.value') {
            $recipe['encoding'] = 'boolean_string';
            return $this->switchActions($recipe);
        }
        if ($href === '/kidslock/0' && $field === 'value') {
            $recipe['encoding'] = 'bool';
            return $this->switchActions($recipe);
        }
        if ($href === '/kidslock/vs/0' && $field === 'x.com.samsung.da.kidsLock') {
            if (isset($resources['/kidslock/0'])) {
                return array();
            }
            $recipe['encoding'] = 'enable_ready';
            return $this->switchActions($recipe);
        }

        $knownSwitches = array(
            'x.com.samsung.da.wrinklePrevent',
            'x.com.samsung.da.sanitize',
            'x.com.samsung.da.rapidFridge',
            'x.com.samsung.da.rapidFreezing',
            'x.com.samsung.da.autofill',
            'x.com.samsung.da.sabbathMode',
            'x.com.samsung.da.displayLight',
            'x.com.samsung.da.filterRemind',
            'x.com.samsung.da.remindBeep',
            'x.com.samsung.da.nightLight',
            'x.com.samsung.da.windfree',
            'x.com.samsung.da.windsleep',
            'x.com.samsung.da.away',
            'muteonce',
        );
        if (in_array($field, $knownSwitches, true)) {
            $recipe['encoding'] = 'on_off';
            return $this->switchActions($recipe);
        }

        $options = $this->optionsFor($field, $value, $representation, $href);
        if (count($options) > 0 && $this->isWritableOptionField($href, $field)) {
            if (
                is_array($value)
                && isset($representation['x.com.samsung.da.supportedOptions'])
                && is_array($representation['x.com.samsung.da.supportedOptions'])
            ) {
                $recipe['encoding'] = 'mode_option';
            } else {
                $recipe['encoding'] = is_array($value) && strpos($href, '/mode/') !== false
                    ? 'mode_list'
                    : 'same';
            }
            $actions[] = $this->valueAction(
                'set',
                __('Choisir', __FILE__),
                'select',
                $recipe,
                $href === '/wind/strength/vs/0' && $field === 'x.com.samsung.da.modes'
                    && $this->deviceType($resources) === 'airconditioner'
                    ? $this->fanOptions($options, $representation)
                    : $this->labelOptions($field, $options)
            );
            return $actions;
        }

        $range = $this->rangeFor($field, $representation);
        if ($range !== null && is_numeric($value) && $this->isWritableNumberField($href, $field)) {
            $ehsTargetTemperature = $field === 'x.com.samsung.da.desired'
                && preg_match('#^/temperatures/(?:indoor|zone2/indoor|dhw)/vs/0$#', $href);
            $recipe['encoding'] = ($ehsTargetTemperature || is_string($value))
                ? 'numeric_string'
                : (is_int($value) ? 'integer' : 'number');
            $action = $this->valueAction('set', __('Régler', __FILE__), 'slider', $recipe);
            $action['min'] = $range[0];
            $action['max'] = $range[1];
            $action['step'] = $range[2];
            $action['unit'] = $this->unit($href, $field, $representation, $value);
            $actions[] = $action;
        }
        return $actions;
    }

    /**
     * Vérifie si le modèle déclare la commande marche/arrêt comme disponible.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @return bool
     */
    private function modelAllowsPowerOnOff($resources)
    {
        $setInfo = $resources['/wm/setinfo/vs/0'] ?? null;
        if (!is_array($setInfo)) {
            return true;
        }
        $field = 'x.com.samsung.da.isModelSettingPowerOnOff';
        if (!array_key_exists($field, $setInfo)) {
            return true;
        }
        return strtolower(trim((string) $setInfo[$field])) !== 'false';
    }

    /**
     * Ajoute les commandes de cycle et la fin différée.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités enrichies par référence.
     * @param array<string,mixed> $states États enrichis par référence.
     * @return void
     */
    private function appendOperationalEntities($resources, &$entities, &$states)
    {
        $href = '/operational/state/vs/0';
        $rep = $resources[$href] ?? null;
        if (!is_array($rep)) {
            return;
        }
        $stateField = 'x.com.samsung.da.state';
        if (!array_key_exists($stateField, $rep)) {
            return;
        }
        $key = 'operational_controls_' . substr(sha1($href), 0, 8);
        $current = (string) $rep[$stateField];
        $currentDisplay = $this->operationalStateLabel($current);
        $actions = array();
        foreach (array(
            'Run' => __('Démarrer', __FILE__),
            'Pause' => __('Pause', __FILE__),
            'Ready' => __('Arrêter', __FILE__),
        ) as $fixed => $name) {
            $recipe = array(
                'href' => $href,
                'field' => $stateField,
                'encoding' => 'fixed',
                'fixed' => $fixed,
            );
            $actions[] = $this->fixedAction(strtolower($fixed), $name, $recipe);
        }
        $entities[] = array(
            'key' => $key,
            'name' => __('Commandes du cycle', __FILE__),
            'platform' => 'button',
            'type' => 'info',
            'subtype' => 'string',
            'unit' => '',
            'category' => '',
            'value' => $currentDisplay,
            'options' => array(),
            'actions' => $actions,
        );
        $states[$key] = $currentDisplay;

        $delayField = array_key_exists('x.com.samsung.da.delayEndTime', $rep)
            ? 'x.com.samsung.da.delayEndTime'
            : 'x.com.samsung.da.delayStartTime';
        if (array_key_exists($delayField, $rep)) {
            $delayKey = 'delay_start_hours_' . substr(sha1($href), 0, 8);
            $hours = $this->durationHours($rep[$delayField]);
            $recipe = array(
                'href' => $href,
                'field' => $delayField,
                'encoding' => 'delay_hours',
                'min' => 0,
                'max' => 24,
            );
            $action = $this->valueAction('set', __('Régler', __FILE__), 'slider', $recipe);
            $action['min'] = 0;
            $action['max'] = 24;
            $action['step'] = 1;
            $action['unit'] = 'h';
            $entities[] = array(
                'key' => $delayKey,
                'name' => __('Fin différée', __FILE__),
                'platform' => 'number',
                'type' => 'info',
                'subtype' => 'numeric',
                'unit' => 'h',
                'category' => '',
                'value' => $hours,
                'options' => array(),
                'actions' => array($action),
            );
            $states[$delayKey] = $hours;
        }
    }

    /**
     * Convertit les jetons Samsung `.options` en entités lisibles.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités enrichies par référence.
     * @param array<string,mixed> $states États enrichis par référence.
     * @return void
     */
    private function appendOptionEntities($resources, &$entities, &$states)
    {
        $writableSwitches = array(
            'UpperLamp',
            'Sound',
            'fastpreheat',
            'NaturalSteam',
            'EnergySaving',
            'BurnerOnAlert',
            'Spi',
            'Autoclean',
            'AirMonitoring',
            'StormWashZone',
            'AutoDoorRelease',
            'BubbleSoak',
            'AddWash',
            'PreWashSetting',
            'IntensiveSetting',
        );
        foreach ($resources as $href => $representation) {
            if (!is_array($representation)) {
                continue;
            }
            foreach ($representation as $field => $tokens) {
                if (!$this->endsWith((string) $field, '.options') || !is_array($tokens)) {
                    continue;
                }
                $seen = array();
                foreach ($tokens as $token) {
                    if (!is_string($token) || strpos($token, '_') === false) {
                        continue;
                    }
                    list($prefix, $value) = explode('_', $token, 2);
                    if ($prefix === '' || $value === '') {
                        continue;
                    }
                    if ($href === '/mode/vs/0'
                        && in_array($prefix, array('Sleep', 'Volume', 'FilterAlarmTime', 'FilterCleanAlarm'), true)) {
                        continue;
                    }
                    if ($prefix === 'Course') {
                        continue;
                    }
                    if (isset($seen[$prefix])) {
                        continue;
                    }
                    $seen[$prefix] = true;
                    $key = $this->entityKey($href, 'option:' . $prefix);
                    $actions = array();
                    if (
                        in_array($prefix, $writableSwitches, true)
                        && in_array($value, array('On', 'Off'), true)
                    ) {
                        $recipe = array(
                            'href' => $href,
                            'field' => $field,
                            'encoding' => 'option_on_off',
                            'prefix' => $prefix,
                        );
                        $actions = $this->switchActions($recipe);
                    }
                    $isReadOnlyAlarm = in_array(
                        strtolower($prefix),
                        array('detergentalarm', 'softeneralarm'),
                        true
                    ) && in_array($value, array('On', 'Off'), true);
                    $entities[] = array(
                        'key' => $key,
                        'name' => $this->optionName($prefix),
                        'platform' => count($actions) > 0 ? 'switch' : 'sensor',
                        'type' => 'info',
                        'subtype' => count($actions) > 0
                            ? 'binary'
                            : ($isReadOnlyAlarm ? 'string' : (is_numeric($value) ? 'numeric' : 'string')),
                        'unit' => $prefix === 'EnergyKW' ? 'Wh' : '',
                        'category' => '',
                        'value' => count($actions) > 0
                            ? ($value === 'On' ? 1 : 0)
                            : ($isReadOnlyAlarm
                                ? ($value === 'On' ? __('Active', __FILE__) : __('Inactive', __FILE__))
                                : $value),
                        'options' => array(),
                        'actions' => $actions,
                    );
                    $states[$key] = count($actions) > 0
                        ? ($value === 'On' ? 1 : 0)
                        : ($isReadOnlyAlarm
                            ? ($value === 'On' ? __('Active', __FILE__) : __('Inactive', __FILE__))
                            : $value);
                }
            }
        }
    }

    /**
     * Expose les réglages de climatiseur encodés dans les jetons options[].
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités complétées.
     * @param array<string,mixed> $states États complétés.
     * @return void
     */
    private function appendAirConditionerOptionEntities($resources, &$entities, &$states)
    {
        $href = '/mode/vs/0';
        $field = 'x.com.samsung.da.options';
        $tokens = $resources[$href][$field] ?? null;
        if (!is_array($tokens)) {
            return;
        }

        $sleep = $this->optionValue($tokens, 'Sleep');
        if ($sleep !== null && is_numeric($sleep)) {
            $key = $this->entityKey($href, 'option:Sleep');
            $recipe = array(
                'href' => $href,
                'field' => $field,
                'encoding' => 'option_token',
                'prefix' => 'Sleep',
                'min' => 0,
                'max' => 16,
            );
            $action = $this->valueAction('set', __('Régler', __FILE__), 'slider', $recipe);
            $action['min'] = 0;
            $action['max'] = 16;
            $action['step'] = 1;
            $entities[] = array(
                'key' => $key,
                'name' => __('Mode nuit tropicale', __FILE__),
                'platform' => 'number',
                'type' => 'info',
                'subtype' => 'numeric',
                'unit' => '',
                'category' => '',
                'value' => (int) $sleep,
                'options' => array(),
                'actions' => array($action),
            );
            $states[$key] = (int) $sleep;
        }

        $threshold = $this->optionValue($tokens, 'FilterAlarmTime');
        if ($threshold !== null) {
            $allowed = array('180', '300', '500', '700');
            $key = $this->entityKey($href, 'option:FilterAlarmTime');
            $recipe = array(
                'href' => $href,
                'field' => $field,
                'encoding' => 'option_token',
                'prefix' => 'FilterAlarmTime',
                'allowed' => $allowed,
            );
            $options = array();
            foreach ($allowed as $hours) {
                $options[] = array('value' => $hours, 'label' => $hours . ' h');
            }
            $entities[] = array(
                'key' => $key,
                'name' => __('Seuil d’alerte du filtre', __FILE__),
                'platform' => 'select',
                'type' => 'info',
                'subtype' => 'string',
                'unit' => 'h',
                'category' => 'maintenance',
                'value' => (string) $threshold,
                'options' => array(),
                'actions' => array($this->valueAction('set', __('Choisir', __FILE__), 'select', $recipe, $options)),
            );
            $states[$key] = (string) $threshold;
        }

        if ($this->optionValue($tokens, 'FilterTime') !== null) {
            $key = 'ac_filter_reset_' . substr(sha1($href), 0, 8);
            $recipe = array(
                'href' => $href,
                'field' => $field,
                'encoding' => 'fixed',
                'fixed' => array('FilterCleanAlarm_Clear'),
            );
            $entities[] = array(
                'key' => $key,
                'name' => __('Réinitialiser le filtre', __FILE__),
                'platform' => 'button',
                'type' => 'info',
                'subtype' => 'string',
                'unit' => '',
                'category' => 'maintenance',
                'value' => '',
                'options' => array(),
                'actions' => array($this->fixedAction('reset', __('Réinitialiser', __FILE__), $recipe)),
            );
            $states[$key] = '';
        }

        $volume = $this->optionValue($tokens, 'Volume');
        if ($volume !== null) {
            $key = $this->entityKey($href, 'option:Volume');
            $baseRecipe = array('href' => $href, 'field' => $field, 'encoding' => 'fixed');
            $entities[] = array(
                'key' => $key,
                'name' => __('Volume', __FILE__),
                'platform' => 'switch',
                'type' => 'info',
                'subtype' => 'binary',
                'unit' => '',
                'category' => '',
                'value' => $volume === 'Mute' ? 0 : 1,
                'options' => array(),
                'actions' => array(
                    $this->fixedAction('up', __('Volume +', __FILE__), array_merge($baseRecipe, array('fixed' => array('Volume_100')))),
                    $this->fixedAction('down', __('Volume −', __FILE__), array_merge($baseRecipe, array('fixed' => array('Volume_Mute')))),
                ),
            );
            $states[$key] = $volume === 'Mute' ? 0 : 1;
        }
    }

    /**
     * Ajoute un résumé humain de l'entretien du tambour lorsqu'il est calculable.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités enrichies par référence.
     * @param array<string,mixed> $states États enrichis par référence.
     * @return void
     */
    private function appendMaintenanceSummary($resources, &$entities, &$states)
    {
        $proposal = null;
        $washingTimes = null;
        foreach ($resources as $representation) {
            if (!is_array($representation)) {
                continue;
            }
            foreach ($representation as $field => $value) {
                if (!is_numeric($value)) {
                    continue;
                }
                $normalized = strtolower((string) $field);
                if (strpos($normalized, 'drumcleanproposal') !== false) {
                    $proposal = (int) $value;
                } elseif (strpos($normalized, 'washingtimes') !== false) {
                    $washingTimes = (int) $value;
                }
            }
        }
        if ($proposal === null || $washingTimes === null || $proposal <= 0) {
            return;
        }

        $key = 'maintenance_drum_clean_status';
        $value = $washingTimes >= $proposal
            ? __('Nettoyage recommandé', __FILE__)
            : __('Aucun nettoyage nécessaire', __FILE__);
        $entities[] = array(
            'key' => $key,
            'name' => __('Nettoyage du tambour', __FILE__),
            'platform' => 'sensor',
            'type' => 'info',
            'subtype' => 'string',
            'unit' => '',
            'category' => 'maintenance',
            'value' => $value,
            'options' => array(),
            'actions' => array(),
        );
        $states[$key] = $value;
    }

    /**
     * Ajoute le programme courant et ses choix réellement disponibles.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param array<int,array<string,mixed>> $entities Entités enrichies par référence.
     * @param array<string,mixed> $states États enrichis par référence.
     * @return void
     */
    private function appendCycleEntity($resources, &$entities, &$states)
    {
        $href = '/course/vs/0';
        $representation = $resources[$href] ?? null;
        if (!is_array($representation)) {
            return;
        }
        $field = 'x.com.samsung.da.options';
        $current = $this->optionValue($representation[$field] ?? array(), 'Course');
        if ($current === null || $current === '') {
            return;
        }
        $current = strtoupper($current);
        $codes = $this->cycleOptions($resources, $current);
        $selectable = count($codes) > 0;
        if (!in_array($current, $codes, true)) {
            $codes[] = $current;
        }
        $table = $this->courseTable($resources);
        $options = array();
        foreach ($codes as $code) {
            $options[] = array(
                'value' => $code,
                'label' => $this->courseLabel($table, $code),
            );
        }

        $cycleType = isset($resources['/st/dryercourse/vs/0']) ? 'dryer' : 'washer';
        $key = $cycleType . '_cycle_' . substr(sha1($href), 0, 8);
        $actions = array();
        if ($selectable) {
            $recipe = array(
                'href' => $href,
                'field' => $field,
                'encoding' => 'option_token',
                'prefix' => 'Course',
            );
            $actions[] = $this->valueAction(
                'set',
                __('Choisir', __FILE__),
                'select',
                $recipe,
                $options
            );
            $actions[0]['target'] = $key;
        }
        $entities[] = array(
            'key' => $key,
            'name' => __('Cycle', __FILE__),
            'platform' => 'select',
            'type' => 'info',
            'subtype' => 'string',
            'unit' => '',
            'category' => '',
            'value' => $current,
            'options' => $options,
            'actions' => $actions,
        );
        $states[$key] = $current;
    }

    /**
     * Décode la liste compacte des programmes acceptés par l'appareil.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @param string|null $current Code du programme courant.
     * @return string[]
     */
    private function cycleOptions($resources, $current)
    {
        $edit = $resources['/wm/editcourse/vs/0']['x.com.samsung.da.editCourseList'] ?? null;
        if (is_string($edit) && strpos($edit, '_') !== false) {
            $hex = strtoupper(explode('_', $edit, 2)[1]);
            if ($hex !== '' && strlen($hex) % 2 === 0 && ctype_xdigit($hex)) {
                return array_values(array_unique(str_split($hex, 2)));
            }
        }

        // `supportedOptions` n'est pas une liste de codes de programme : c'est
        // un descripteur binaire Samsung. Le découper en octets fabriquait des
        // valeurs comme `DA`, ensuite acquittées en CoAP mais ignorées par
        // l'appareil. Seule `editCourseList` constitue une liste modifiable.
        return array();
    }

    /**
     * Extrait la valeur d'un jeton d'option préfixé.
     *
     * @param mixed[] $options Jetons Samsung.
     * @param string $prefix Préfixe recherché.
     * @return string|null
     */
    private function optionValue($options, $prefix)
    {
        foreach ((array) $options as $option) {
            if (!is_string($option) || strpos($option, $prefix . '_') !== 0) {
                continue;
            }
            return explode('_', $option, 2)[1];
        }
        return null;
    }

    /**
     * Retourne l'identifiant de la table de programmes annoncée.
     *
     * @param array<string,array<string,mixed>> $resources Ressources courantes.
     * @return string
     */
    private function courseTable($resources)
    {
        foreach (array('/st/washercourse/vs/0', '/st/dryercourse/vs/0') as $href) {
            $table = $resources[$href]['x.com.samsung.da.st.courseTable'] ?? null;
            if (is_string($table) && $table !== '') {
                return $table;
            }
        }
        return '';
    }

    /**
     * Traduit un code de programme selon sa table Samsung.
     *
     * @param string $table Identifiant de table.
     * @param string $code Code du programme.
     * @return string
     */
    private function courseLabel($table, $code)
    {
        $tables = array(
            'Table_00' => array(
                'BA' => __('Vidange / essorage', __FILE__), 'D0' => __('Coton', __FILE__), 'D1' => __('eCoton', __FILE__),
                'D2' => __('Synthétiques', __FILE__), 'D3' => __('Délicat', __FILE__), 'D4' => __('Rinçage + essorage', __FILE__),
                'D5' => __('Nettoyage tambour', __FILE__), 'D6' => __('Draps', __FILE__), 'D7' => __('Imperméable', __FILE__),
                'D8' => __('Laine', __FILE__), 'D9' => __('Couleurs', __FILE__), 'DA' => __('Eco', __FILE__), 'DB' => __('Super rapide', __FILE__),
                'DC' => __('Express 15 min', __FILE__), '5B' => __('Coton', __FILE__), '5C' => __('Super rapide', __FILE__),
                '5D' => __('Eco', __FILE__), '5E' => __('Délicat', __FILE__), '5F' => __('Bébé coton', __FILE__),
                '60' => __('Imperméable', __FILE__), '61' => __('Couleurs', __FILE__), '63' => __('Nettoyage tambour', __FILE__),
                '64' => __('Rinçage + essorage', __FILE__), '65' => __('Laine', __FILE__), '66' => __('Draps', __FILE__),
                '67' => __('Synthétiques', __FILE__), '68' => __('eCoton', __FILE__), '6C' => __('Jeans', __FILE__),
            ),
            'Table_02' => array(
                '01' => __('Normal', __FILE__), '04' => __('Lavage rapide', __FILE__), '17' => __('Téléchargé', __FILE__),
                '1B' => __('Coton', __FILE__), '1C' => __('Eco 40-60', __FILE__), '1D' => __('Super rapide', __FILE__),
                '1E' => __('Express 15 min', __FILE__), '1F' => __('Intensif à froid', __FILE__),
                '20' => __('Anti-allergènes', __FILE__), '21' => __('Couleurs', __FILE__), '22' => __('Laine', __FILE__),
                '23' => __('Extérieur', __FILE__), '24' => __('Serviettes', __FILE__), '25' => __('Synthétiques', __FILE__),
                '26' => __('Délicat', __FILE__), '27' => __('Rinçage + essorage', __FILE__),
                '28' => __('Vidange / essorage', __FILE__), '29' => __('Nettoyage tambour+', __FILE__),
                '2A' => __('Jeans', __FILE__), '2B' => __('Lavage IA', __FILE__), '2D' => __('Lavage silencieux', __FILE__),
                '2E' => __('Bébé coton', __FILE__), '2F' => __('Sport', __FILE__), '30' => __('Journée nuageuse', __FILE__),
                '32' => __('Chemises', __FILE__), '33' => __('Draps', __FILE__), '34' => __('Mix', __FILE__),
                '36' => __('Lavage + séchage', __FILE__), '37' => __('Air Wash', __FILE__),
                '38' => __('Séchage coton', __FILE__), '39' => __('Séchage synthétiques', __FILE__),
                '3A' => __('Nettoyage tambour', __FILE__), '52' => __('Eco à froid', __FILE__),
                '53' => __('Intensif', __FILE__), '54' => __('Serviettes', __FILE__), '55' => __('Sport', __FILE__),
                '57' => __('Délicat', __FILE__), '5E' => __('Rinçage + essorage', __FILE__),
                '60' => __('Auto-nettoyage+', __FILE__), '65' => __('Couleurs', __FILE__), '66' => __('Jeans', __FILE__),
                '7C' => __('Blanc', __FILE__), '7D' => __('Draps / Imperméable', __FILE__),
                '7E' => __('Auto-nettoyage', __FILE__), '7F' => __('Laine / Délicat', __FILE__),
                '86' => __('Lavage en profondeur', __FILE__), '87' => __('Téléchargé', __FILE__),
                '8F' => __('Intensif à froid', __FILE__), '96' => __('Moins de microfibres', __FILE__),
            ),
            'Table_03' => array(
                '16' => __('Coton', __FILE__), '17' => __('Super rapide', __FILE__), '18' => __('Synthétiques', __FILE__),
                '19' => __('Délicat', __FILE__), '1A' => __('Laine', __FILE__), '1B' => __('Draps', __FILE__),
                '1C' => __('Chemises', __FILE__), '1D' => __('Serviettes', __FILE__), '1E' => __('Vêtements de sport', __FILE__),
                '1F' => __('Mix', __FILE__), '20' => __('Prêt à repasser', __FILE__), '21' => __('Anti-allergènes', __FILE__),
                '23' => __('Séchage rapide 35 min', __FILE__), '24' => __('Air froid', __FILE__),
                '25' => __('Air chaud', __FILE__), '26' => __('Air Wash', __FILE__), '27' => __('Minuterie', __FILE__),
            ),
        );
        $code = strtoupper((string) $code);
        return $tables[$table][$code] ?? $code;
    }

    /**
     * Crée la paire d'actions marche et arrêt d'un interrupteur.
     *
     * @param array<string,mixed> $recipe Recette commune.
     * @return array<int,array<string,mixed>>
     */
    private function switchActions($recipe)
    {
        return array(
            $this->fixedAction('on', __('Allumer', __FILE__), array_merge($recipe, array('fixed_input' => true)), true),
            $this->fixedAction('off', __('Éteindre', __FILE__), array_merge($recipe, array('fixed_input' => false)), false),
        );
    }

    /**
     * Construit la description d'une action à valeur fixe.
     *
     * @param string $key Suffixe logique de l'action.
     * @param string $name Nom visible.
     * @param array<string,mixed> $recipe Recette d'écriture.
     * @param mixed $value Valeur fixe.
     * @return array<string,mixed>
     */
    private function fixedAction($key, $name, $recipe, $value = null)
    {
        return array(
            'key' => $key,
            'name' => $name,
            'subtype' => 'other',
            'operation' => 'write',
            'kind' => '',
            'fixed_value' => array_key_exists('fixed_input', $recipe) ? $recipe['fixed_input'] : $value,
            'extra' => array('recipe' => $recipe),
        );
    }

    /**
     * Construit la description d'une action recevant une valeur.
     *
     * @param string $key Suffixe logique de l'action.
     * @param string $name Nom visible.
     * @param string $subtype Sous-type Jeedom.
     * @param array<string,mixed> $recipe Recette d'écriture.
     * @param array<int,mixed> $options Valeurs proposées.
     * @return array<string,mixed>
     */
    private function valueAction($key, $name, $subtype, $recipe, $options = array())
    {
        if ($subtype === 'select' && count($options) > 0) {
            $recipe['allowed'] = array_values(array_map('strval', array_column($options, 'value')));
        }
        return array(
            'key' => $key,
            'name' => $name,
            'subtype' => $subtype,
            'operation' => 'write',
            'kind' => '',
            'options' => array_values($options),
            'min' => null,
            'max' => null,
            'step' => null,
            'unit' => '',
            'extra' => array('recipe' => $recipe),
        );
    }

    /**
     * Recherche les valeurs prises en charge associées à un champ.
     *
     * @param string $field Champ courant.
     * @param mixed $value Valeur actuelle.
     * @param array<string,mixed> $representation Représentation de la ressource.
     * @return mixed[]
     */
    private function optionsFor($field, $value, $representation, $href = '')
    {
        $candidates = array();
        if (
            ($field === 'x.com.samsung.da.modes' || $field === 'modes')
            && is_array($value)
            && isset($representation['x.com.samsung.da.supportedOptions'])
        ) {
            $candidates[] = 'x.com.samsung.da.supportedOptions';
        }
        if ($this->endsWith($field, '.modes')) {
            $candidates[] = substr($field, 0, -6) . '.supportedModes';
        }
        if ($field === 'mode') {
            $candidates[] = 'supportedModes';
            $candidates[] = 'modes';
        }
        if ($field === 'speed') {
            $candidates[] = 'supportedSpeeds';
        }
        foreach ($representation as $candidate => $candidateValue) {
            if (
                stripos((string) $candidate, 'supported') !== false
                && is_array($candidateValue)
                && $this->similarField($field, $candidate)
            ) {
                $candidates[] = $candidate;
            }
        }
        foreach (array_unique($candidates) as $candidate) {
            $options = $representation[$candidate] ?? null;
            if (is_array($options)) {
                $options = array_values(array_filter($options, 'is_scalar'));
                $currentValues = is_array($value) ? $value : array($value);
                foreach ($currentValues as $currentValue) {
                    if (is_scalar($currentValue) && !in_array($currentValue, $options, true)) {
                        $options[] = $currentValue;
                    }
                }
                // Certains climatiseurs acceptent le preset dynamique Quiet sans
                // l'annoncer dans supportedModes (#327). Le limiter strictement à
                // la ressource convenient pour ne pas polluer le mode HVAC normal.
                if (strpos((string) $href, '/mode/convenient/') !== false
                    && preg_match('/(?:^|\.)modes$/i', (string) $field)
                    && !in_array('Quiet', $options, true)) {
                    $options[] = 'Quiet';
                }
                if ($href === '/mode/vs/0' && $field === 'x.com.samsung.da.modes') {
                    $options = array_values(array_diff($options, $this->readOnlyModeTokens($representation)));
                } elseif ($href === '/mode/0' && $field === 'modes') {
                    $options = array_values(array_filter($options, static function ($mode) {
                        return strpos((string) $mode, 'HOMECARE_') !== 0;
                    }));
                }
                return $options;
            }
        }
        return array();
    }

    /**
     * Identifie les déclarations de fonctions qui ne sont pas des modes à écrire.
     * RVACATION_OFF seul ne prouve pas que le firmware permet d'activer les vacances.
     *
     * @param array<string,mixed> $representation Représentation du mode Samsung.
     * @return string[] Jetons à conserver en lecture seule.
     */
    private function readOnlyModeTokens($representation)
    {
        $supported = array_merge(
            (array) ($representation['x.com.samsung.da.supportedModes'] ?? array()),
            (array) ($representation['x.com.samsung.da.supportedOptions'] ?? array())
        );
        $tokens = array_merge($supported, (array) ($representation['x.com.samsung.da.modes'] ?? array()));
        $readOnly = array();
        foreach ($tokens as $token) {
            if (!is_string($token)) { continue; }
            if (preg_match('/^(?:HOMECARE_|ENERGY_REPORT_|[0-9]+K_REF_|SUPPORT_|WATERFILTER_|DEFROST_BLOCK_|CVN_)/', $token)
                || (strpos($token, 'RVACATION_') === 0
                    && !in_array('RVACATION_ON', $supported, true))) {
                $readOnly[] = $token;
            }
        }
        return array_values(array_unique($readOnly));
    }

    /**
     * Associe chaque valeur d'une liste à son libellé utilisateur.
     *
     * @param string $field Champ Samsung.
     * @param mixed[] $options Valeurs brutes.
     * @return array<int,array{value:string,label:string}>
     */
    private function labelOptions($field, $options)
    {
        $result = array();
        foreach ($options as $option) {
            if (!is_scalar($option)) {
                continue;
            }
            $value = (string) $option;
            $result[] = array(
                'value' => $value,
                'label' => $this->optionLabel($field, $value),
            );
        }
        return $result;
    }

    /**
     * Formate une option Samsung pour l'affichage Jeedom.
     *
     * @param string $field Champ Samsung.
     * @param mixed $value Valeur brute.
     * @return string
     */
    private function optionLabel($field, $value)
    {
        $normalized = strtolower((string) $value);
        if (stripos($field, 'rinseCycles') !== false && ctype_digit((string) $value)) {
            $count = (int) $value;
            return $count . ' ' . ($count > 1
                ? __('rinçages', __FILE__)
                : __('rinçage', __FILE__));
        }
        if (stripos($field, 'spinLevel') !== false && is_numeric($value)) {
            return $value . ' tr/min';
        }
        if (stripos($field, 'waterTemperature') !== false && is_numeric($value)) {
            return $value . ' °C';
        }
        $labels = array(
            'none' => __('Aucun', __FILE__),
            'auto' => __('Automatique', __FILE__),
            'automatic' => __('Automatique', __FILE__),
            'std' => __('Standard', __FILE__),
            'force' => __('Forcé', __FILE__),
            'power' => __('Puissance maximale', __FILE__),
            'on' => __('Activé', __FILE__),
            'off' => __('Désactivé', __FILE__),
            'enabled' => __('Activé', __FILE__),
            'disabled' => __('Désactivé', __FILE__),
            'normal' => __('Normal', __FILE__),
            'eco' => __('Éco', __FILE__),
            'heat' => __('Chauffage', __FILE__),
            'fan' => __('Ventilation', __FILE__),
            'wind' => __('Ventilation seule', __FILE__),
            'dry' => __('Déshumidification', __FILE__),
            'quiet' => __('Silencieux', __FILE__),
            'nano' => __('WindFree', __FILE__),
            'nanosleep' => __('WindFree Sleep', __FILE__),
            'sleep' => __('Sommeil', __FILE__),
            'smart' => __('Intelligent', __FILE__),
            'speed' => __('Rapide', __FILE__),
            'motionindirect' => __('Flux indirect', __FILE__),
            'motiondirect' => __('Flux direct', __FILE__),
            'nospin' => __('Sans essorage', __FILE__),
            'rinsehold' => __('Arrêt cuve pleine', __FILE__),
            'extralow' => __('Très faible', __FILE__),
            'low' => __('Faible', __FILE__),
            'medium' => __('Moyen', __FILE__),
            'high' => __('Élevé', __FILE__),
            'extrahigh' => __('Très élevé', __FILE__),
            'delicate' => __('Délicat', __FILE__),
            'tapcold' => __('Eau froide', __FILE__),
            'cold' => __('Froid', __FILE__),
            'cool' => __('Frais', __FILE__),
            'mediumlow' => __('Froid à tiède', __FILE__),
            'semihot' => __('Tiède', __FILE__),
            'warm' => __('Chaud', __FILE__),
            'hot' => __('Très chaud', __FILE__),
            'extrahot' => __('Très chaud', __FILE__),
            'cv_fdr_wine' => __('Vin', __FILE__),
            'cv_fdr_deli' => __('Charcuterie', __FILE__),
            'cv_fdr_beverage' => __('Boissons', __FILE__),
            'cv_fdr_meat' => __('Viande', __FILE__),
            'cv_ttype_rf9000a_freeze' => __('Congélation', __FILE__),
            'cv_ttype_rf9000a_softfreeze' => __('Congélation douce', __FILE__),
            'cv_ttype_rf9000a_meat_fish' => __('Viandes et poissons', __FILE__),
            'cv_ttype_rf9000a_fruit_veggies' => __('Fruits et légumes', __FILE__),
            'cv_ttype_rf9000a_beverage' => __('Boissons', __FILE__),
            'sp_ttype_beer_drinks' => __('Bières et boissons', __FILE__),
            'sp_ttype_wine_dessert' => __('Vins et desserts', __FILE__),
            'fdr_wine' => __('Vin', __FILE__),
            'fdr_deli' => __('Charcuterie', __FILE__),
            'fdr_drinks' => __('Boissons', __FILE__),
        );
        return $labels[$normalized] ?? (string) $value;
    }

    /**
     * Recherche les bornes et le pas d'un champ numérique.
     *
     * @param string $field Champ Samsung.
     * @param array<string,mixed> $representation Représentation de la ressource.
     * @return array{0:int|float,1:int|float,2:int|float}|null
     */
    private function rangeFor($field, $representation)
    {
        foreach ($representation as $conditionField => $conditionValue) {
            if (stripos((string) $conditionField, 'displaycondition.button') !== false
                && in_array(strtolower(trim((string) $conditionValue)), array('disable', 'disabled', 'hide', 'hidden'), true)) {
                return null;
            }
        }
        foreach (array('range', $field . 'Range', 'x.com.samsung.da.range') as $rangeField) {
            $range = $representation[$rangeField] ?? null;
            if (is_array($range) && count($range) >= 2 && is_numeric($range[0]) && is_numeric($range[1])) {
                $step = 1;
                foreach (array('increment', 'step', 'x.com.samsung.da.increment') as $stepField) {
                    if (isset($representation[$stepField]) && is_numeric($representation[$stepField])) {
                        $step = $representation[$stepField] + 0;
                        break;
                    }
                }
                $minimum = $range[0] + 0;
                $maximum = $range[1] + 0;
                if ($minimum >= $maximum) { return null; }
                return array($minimum, $maximum, is_numeric($step) && $step > 0 ? $step : 1);
            }
        }
        $minimum = $representation['x.com.samsung.da.minimum'] ?? ($representation['minimum'] ?? null);
        $maximum = $representation['x.com.samsung.da.maximum'] ?? ($representation['maximum'] ?? null);
        if (is_numeric($minimum) && is_numeric($maximum)) {
            $minimum = $minimum + 0;
            $maximum = $maximum + 0;
            if ($minimum >= $maximum) { return null; }
            $step = $representation['x.com.samsung.da.increment'] ?? ($representation['increment'] ?? 1);
            return array(
                $minimum,
                $maximum,
                is_numeric($step) && $step > 0 ? $step + 0 : 1,
            );
        }
        return null;
    }

    /**
     * Indique si une option possède un contrat d'écriture connu.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @return bool
     */
    private function isWritableOptionField($href, $field)
    {
        if (
            $href === '/washer/vs/0'
            && in_array(
                $field,
                array(
                    'x.com.samsung.da.waterTemperature',
                    'x.com.samsung.da.spinLevel',
                    'x.com.samsung.da.rinseCycles',
                    'x.com.samsung.da.dryLevel',
                ),
                true
            )
        ) {
            return true;
        }
        if (strpos($href, '/specialzone/') !== false) {
            return $field === 'roomDesiredMode';
        }
        // Média : modes audio / lecture / source writables (upstream #867 networkaudio).
        if (strpos($href, '/sec/networkaudio/') !== false || strpos($href, '/capability/') !== false) {
            return preg_match('/(?:soundmode|mode|playback|mediaPlayback|inputSource|soundFrom)/i', $field) === 1;
        }
        return strpos($field, 'modes') !== false
            || in_array($field, array('mode', 'speed', 'aiLevel', 'roomDesiredMode'), true)
            || strpos($href, '/hood/fanspeed/') !== false;
    }

    /**
     * Indique si un nombre peut être exposé comme curseur d'action.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @return bool
     */
    private function isWritableNumberField($href, $field)
    {
        // Média : volume et réglages audio numériques (upstream #867 networkaudio).
        if (strpos($href, '/sec/networkaudio/') !== false
            && preg_match('/(?:volume|woofer|treble|bass|balance)/i', $field) === 1) {
            return true;
        }
        return strpos($href, '/temperature/desired/') !== false
            || preg_match('/(?:desired|target|setpoint|brightness|level|humidity)/i', $field) === 1;
    }

    /**
     * Filtre les métadonnées, listes techniques et champs sensibles.
     *
     * @param mixed $field Nom du champ.
     * @return bool
     */
    private function includeField($href, $field)
    {
        if (!is_string($field) || $field === '' || preg_match(self::SENSITIVE_PATTERN, $field)) {
            return false;
        }
        if (self::isFanMetadata($href, $field) || $this->endsWith($field, '.options') || stripos($field, 'supportedModes') !== false) {
            return false;
        }
        if (strpos((string) $href, '/temperatures/') === 0
            && preg_match('/(?:^|\.)(?:minimum|maximum|increment|unit|type|displaycondition(?:\.|$))/i', $field)) {
            return false;
        }
        return !in_array($field, array('href', 'rt', 'if', 'p', 'eps', 'range'), true);
    }

    /**
     * Évite les doublons lorsqu'une ressource prioritaire remplace un fallback.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param array<string,array<string,mixed>> $resources Ensemble des ressources.
     * @return bool
     */
    private function skipFallbackField($href, $field, $resources)
    {
        if ($href === '/energy/consumption/vs/0'
            && $field === 'x.com.samsung.da.cumulativePower'
            && array_key_exists('x.com.samsung.da.cumulativeConsumption', $resources[$href] ?? array())
            && (string) ($resources[$href]['x.com.samsung.da.cumulativeConsumption'] ?? '')
                === (string) ($resources[$href]['x.com.samsung.da.cumulativePower'] ?? '')) {
            return true;
        }
        if (
            $href === '/sensors/vs/0'
            && $field === 'x.com.samsung.da.cleanLevel'
            && !empty($resources[$href]['x.com.samsung.da.items'])
        ) {
            return true;
        }
        if ($href === '/operational/state/0' && isset($resources['/operational/state/vs/0'])) {
            $preferredFields = array(
                'state' => 'x.com.samsung.da.state',
                'remainingTime' => 'x.com.samsung.da.remainingTime',
                'progressPercentage' => 'x.com.samsung.da.progressPercentage',
            );
            $preferred = $resources['/operational/state/vs/0'];
            if (
                isset($preferredFields[$field])
                && is_array($preferred)
                && array_key_exists($preferredFields[$field], $preferred)
            ) {
                return true;
            }
        }
        $fallbacks = array(
            '/power/vs/0' => array('x.com.samsung.da.power', '/power/0'),
            '/kidslock/vs/0' => array('x.com.samsung.da.kidsLock', '/kidslock/0'),
            '/remotectrl/vs/0' => array('x.com.samsung.da.remoteControlEnabled', '/remotectrl/0'),
        );
        if (!isset($fallbacks[$href])) {
            return false;
        }
        if ($href === '/power/vs/0'
            && (isset($resources['/mode/dhw/vs/0'])
                || isset($resources['/power/dhw/vs/0'])
                || isset($resources['/temperatures/dhw/vs/0']))) {
            return false;
        }
        return $field === $fallbacks[$href][0] && isset($resources[$fallbacks[$href][1]]);
    }

    /**
     * Convertit une valeur brute en état lisible et cohérent pour Jeedom.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param mixed $value Valeur brute.
     * @param array<string,mixed> $representation Représentation complète.
     * @return mixed
     */
    private function displayValue($href, $field, $value, $representation = array())
    {
        if (
            preg_match('#/alarms?/(?:vs/)?\d+$#i', $href)
            && preg_match('/(?:^|\.)items$/i', $field)
        ) {
            return $this->formatAlarmSummary($value);
        }
        if (
            is_scalar($value)
            && strpos($href, '/operational/state/') !== false
            && preg_match('/(?:^|\.)state$/i', $field)
        ) {
            return $this->operationalStateLabel($value);
        }
        if (
            is_array($value)
            && ($field === 'x.com.samsung.da.modes' || $field === 'modes')
            && is_array($representation['x.com.samsung.da.supportedOptions'] ?? null)
        ) {
            foreach ($value as $mode) {
                if (in_array($mode, $representation['x.com.samsung.da.supportedOptions'], true)) {
                    return (string) $mode;
                }
            }
        }
        if (is_numeric($value) && preg_match('/cumulativeWater$/i', $field)) {
            return ((float) $value) / 1000;
        }
        if (is_numeric($value) && preg_match('/cumulative(?:Power|Consumption)$/i', $field)) {
            $sourceUnit = $this->explicitUnit($field, $representation);
            if ($sourceUnit === 'kWh') {
                return (float) $value;
            }
            if ($sourceUnit === 'MWh') {
                return round(((float) $value) * 1000, 3);
            }
            if ($sourceUnit === 'J') {
                return round(((float) $value) / 3600000, 3);
            }
            if ($sourceUnit === '' || $sourceUnit === 'Wh') {
                return round(((float) $value) / 1000, 3);
            }
            return (float) $value;
        }
        if (is_numeric($value) && preg_match('/cumulativeGeneration$/i', $field)) {
            $sourceUnit = $this->explicitUnit($field, $representation);
            if ($sourceUnit === 'kWh') { return (float) $value; }
            if ($sourceUnit === 'MWh') { return round(((float) $value) * 1000, 3); }
            if ($sourceUnit === 'J') { return round(((float) $value) / 3600000, 3); }
            if ($sourceUnit === '' || $sourceUnit === 'Wh') {
                return round(((float) $value) / 1000, 3);
            }
            return (float) $value;
        }
        if (is_numeric($value) && preg_match('/instantaneousPower$/i', $field)) {
            $power = (float) $value;
            // Certaines firmwares rapportent une puissance signée 16 bits lue comme
            // non signée : en veille, une valeur négative devient ~65278/65535 W
            // (upstream #625). Réinterpréter la plage haute comme un int16 négatif
            // puis borner à 0 ; les valeurs réelles (< 32768 W) restent intactes.
            if ($power >= 32768.0 && $power <= 65535.0) {
                $power -= 65536.0;
            }
            return max(0.0, $power);
        }
        if ($this->isBinaryField($href, $field, $value)) {
            return $this->toBoolean($value) ? 1 : 0;
        }
        if (is_array($value) && count($value) === 1 && ($field === 'modes' || $this->endsWith($field, '.modes'))) {
            return reset($value);
        }
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_string($value)) {
            return $this->translatedValue($value);
        }
        return $value;
    }

    /**
     * Samsung exposes /alarms/vs/0 on several appliance families. Rows kept
     * as Deleted and placeholder codes ending in _OFF are inactive; this is
     * the same cross-family rule used by mbillow/localthings common.ALARMS.
     *
     * @param mixed $items Collection ou JSON d'alarmes Samsung.
     * @return string Résumé traduit des alarmes actives.
     */
    public function formatAlarmSummary($items)
    {
        if (is_string($items)) {
            $raw = trim($items);
            if ($raw !== '' && !in_array($raw[0], array('[', '{', '"'), true)) {
                return $raw;
            }
        }
        $items = $this->decodedAlarmItems($items);
        if ($items === null) {
            return __('Alarme non interprétable', __FILE__);
        }
        $active = array();
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $code = trim((string) (
                $item['x.com.samsung.da.code']
                ?? $item['code']
                ?? ''
            ));
            $state = strtolower(trim((string) (
                $item['x.com.samsung.da.state']
                ?? $item['state']
                ?? ''
            )));
            if (
                $code === ''
                || $state === 'deleted'
                || preg_match('/_off$/i', $code)
            ) {
                continue;
            }
            $summary = $this->alarmCodeLabel($code);
            $triggeredAt = trim((string) (
                $item['x.com.samsung.da.triggeredTime']
                ?? $item['triggeredTime']
                ?? ''
            ));
            $triggeredAt = $this->alarmTimeLabel($triggeredAt);
            if ($triggeredAt !== '') {
                $summary = sprintf(
                    __('%1$s — déclenchée le %2$s', __FILE__),
                    $summary,
                    $triggeredAt
                );
            }
            $active[strtolower($code)] = $summary;
        }
        return count($active) > 0
            ? implode(' ; ', array_values($active))
            : __('Aucune alarme active', __FILE__);
    }

    /**
     * Décode les différentes enveloppes JSON utilisées pour les alarmes.
     *
     * @param mixed $items Valeur brute.
     * @return array<int,array<string,mixed>>|null
     */
    private function decodedAlarmItems($items)
    {
        if (is_string($items)) {
            $raw = trim($items);
            if ($raw === '') {
                return array();
            }
            for ($depth = 0; $depth < 2 && is_string($items); $depth++) {
                $items = json_decode($items, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    return null;
                }
            }
        }
        if (!is_array($items)) {
            return $items === null ? array() : null;
        }
        if (isset($items['items']) && is_array($items['items'])) {
            $items = $items['items'];
        }
        if (
            isset($items['x.com.samsung.da.code'])
            || isset($items['code'])
        ) {
            return array($items);
        }
        return array_values($items);
    }

    /**
     * Formate l'horodatage Samsung d'une alarme.
     *
     * @param mixed $value Horodatage brut.
     * @return string Date lisible, ou chaîne vide.
     */
    private function alarmTimeLabel($value)
    {
        if (
            preg_match(
                '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/',
                (string) $value,
                $matches
            )
        ) {
            return sprintf(
                __('%1$s à %2$s', __FILE__),
                $matches[3] . '/' . $matches[2] . '/' . $matches[1],
                $matches[4] . ':' . $matches[5]
            );
        }
        return '';
    }

    /**
     * Traduit un code d'alarme en message utilisateur.
     *
     * @param string $code Code Samsung.
     * @return string
     */
    private function alarmCodeLabel($code)
    {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $code));
        $rules = array(
            '/(?:hotwarning|overheat|hightemp|temperaturehigh)/' => __('Température élevée', __FILE__),
            '/(?:door.*open|open.*door)/' => __('Porte ouverte', __FILE__),
            '/filter/' => __('Filtre à entretenir', __FILE__),
            '/(?:watersupply|waterinlet|inletwater|nowater)/' => __('Problème d’arrivée d’eau', __FILE__),
            '/(?:drain|waterout)/' => __('Problème de vidange', __FILE__),
            '/(?:gasleak|leakgas)/' => __('Fuite de gaz détectée', __FILE__),
            '/(?:waterleak|leakage|leak)/' => __('Fuite détectée', __FILE__),
            '/(?:overflow|overfill)/' => __('Débordement détecté', __FILE__),
            '/motor/' => __('Problème moteur', __FILE__),
            '/(?:voltage|powersupply|powererror)/' => __('Problème d’alimentation', __FILE__),
            '/(?:communication|network|offline)/' => __('Problème de communication', __FILE__),
            '/detergent/' => __('Vérifiez la lessive', __FILE__),
            '/softener/' => __('Vérifiez l’adoucissant', __FILE__),
            '/(?:tankempty|emptytank|reservoirempty)/' => __('Réservoir vide', __FILE__),
            '/sensor/' => __('Défaut de capteur', __FILE__),
            '/fan/' => __('Problème de ventilation', __FILE__),
            '/compressor/' => __('Problème du compresseur', __FILE__),
            '/defrost/' => __('Problème de dégivrage', __FILE__),
            '/(?:smoke|fire)/' => __('Fumée détectée', __FILE__),
            '/errorcode/' => __('Erreur de l’appareil', __FILE__),
        );
        foreach ($rules as $pattern => $label) {
            if (preg_match($pattern, $normalized)) {
                return $label;
            }
        }
        return __('Alerte', __FILE__) . ' (' . (string) $code . ')';
    }

    /**
     * Traduit les états textuels génériques connus.
     *
     * @param mixed $value Valeur brute.
     * @return mixed Valeur traduite ou valeur originale.
     */
    private function translatedValue($value)
    {
        $labels = array(
            'allowed' => __('Autorisé', __FILE__),
            'notallowed' => __('Non autorisé', __FILE__),
            'supported' => __('Pris en charge', __FILE__),
            'notsupported' => __('Non pris en charge', __FILE__),
            'enable' => __('Activé', __FILE__),
            'enabled' => __('Activé', __FILE__),
            'disable' => __('Désactivé', __FILE__),
            'disabled' => __('Désactivé', __FILE__),
            'open' => __('Ouvert', __FILE__),
            'opened' => __('Ouvert', __FILE__),
            'close' => __('Fermé', __FILE__),
            'closed' => __('Fermé', __FILE__),
            'lock' => __('Verrouillé', __FILE__),
            'locked' => __('Verrouillé', __FILE__),
            'unlock' => __('Déverrouillé', __FILE__),
            'unlocked' => __('Déverrouillé', __FILE__),
            'ok' => __('OK', __FILE__),
        );
        $key = strtolower(preg_replace('/[^a-z0-9]/i', '', trim((string) $value)));
        return $labels[$key] ?? $value;
    }

    /**
     * Traduit l'état opérationnel d'un cycle.
     *
     * @param mixed $value État Samsung.
     * @return string
     */
    private function operationalStateLabel($value)
    {
        $labels = array(
            'run' => __('En cours', __FILE__),
            'pause' => __('En pause', __FILE__),
            'ready' => __('Prêt', __FILE__),
            'stop' => __('Arrêté', __FILE__),
            'finished' => __('Terminé', __FILE__),
            'complete' => __('Terminé', __FILE__),
        );
        $normalized = strtolower(trim((string) $value));
        return $labels[$normalized] ?? (string) $value;
    }

    /**
     * Génère une clé d'entité courte, lisible et stable.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @return string
     */
    private function entityKey($href, $field)
    {
        $base = trim(str_replace(array('x.com.samsung.da.', '/', '.', '-', ':'), '_', $href . '_' . $field), '_');
        $base = preg_replace('/_+/', '_', preg_replace('/[^A-Za-z0-9_]/', '_', $base));
        return substr($base, 0, 80) . '_' . substr(sha1($href . "\0" . $field), 0, 8);
    }

    /**
     * Produit le nom utilisateur d'une ressource et de son champ.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @return string
     */
    private function humanName($href, $field)
    {
        if (in_array($field, array('openState', 'x.com.samsung.da.openState'), true)) {
            if ($href === '/door/cooler/0') { return __('Porte du réfrigérateur', __FILE__); }
            if ($href === '/door/freezer/0') { return __('Porte du congélateur', __FILE__); }
        }
        $known = array(
            '/power/0|value' => __('Alimentation', __FILE__),
            '/power/vs/0|x.com.samsung.da.power' => __('Alimentation', __FILE__),
            '/kidslock/0|value' => __('Sécurité enfants', __FILE__),
            '/kidslock/vs/0|x.com.samsung.da.kidsLock' => __('Sécurité enfants', __FILE__),
            '/remotectrl/0|value' => __('Contrôle à distance', __FILE__),
            '/remotectrl/vs/0|x.com.samsung.da.remoteControlEnabled' => __('Contrôle à distance', __FILE__),
            '/dnd/vs/0|x.com.samsung.da.value' => __('Ne pas déranger', __FILE__),
            '/dnd/vs/0|x.com.samsung.da.startTime' => __('Début du mode Ne pas déranger', __FILE__),
            '/dnd/vs/0|x.com.samsung.da.endTime' => __('Fin du mode Ne pas déranger', __FILE__),
            '/mode/vs/0|x.com.samsung.da.modes' => __('Mode chauffage/climatisation', __FILE__),
            '/mode/convenient/vs/0|x.com.samsung.da.modes' => __('Mode de confort', __FILE__),
            '/modeoption/windfree/vs/0|x.com.samsung.da.windfree' => __('WindFree', __FILE__),
            '/modeoption/windsleep/vs/0|x.com.samsung.da.windsleep' => __('WindFree Sleep', __FILE__),
            '/mode/dhw/vs/0|x.com.samsung.da.modes' => __('Mode ECS', __FILE__),
            '/water/consumption/vs/0|x.com.samsung.da.cumulativeWater' => __('Quantité d’eau consommée', __FILE__),
            '/specialzone/one/vs/0|roomDesiredMode' => __('Programme de la zone boissons', __FILE__),
            '/power/dhw/vs/0|x.com.samsung.da.power' => __('Marche ECS', __FILE__),
            '/temperatures/indoor/vs/0|x.com.samsung.da.current' => __('Température Zone 1', __FILE__),
            '/temperatures/indoor/vs/0|x.com.samsung.da.desired' => __('Consigne Zone 1', __FILE__),
            '/temperatures/indoor/vs/0|x.com.samsung.da.offset' => __('Décalage loi d’eau Zone 1', __FILE__),
            '/temperatures/zone2/indoor/vs/0|x.com.samsung.da.current' => __('Température Zone 2', __FILE__),
            '/temperatures/zone2/indoor/vs/0|x.com.samsung.da.desired' => __('Consigne Zone 2', __FILE__),
            '/temperatures/zone2/indoor/vs/0|x.com.samsung.da.offset' => __('Décalage loi d’eau Zone 2', __FILE__),
            '/temperatures/dhw/vs/0|x.com.samsung.da.current' => __('Température ECS', __FILE__),
            '/temperatures/dhw/vs/0|x.com.samsung.da.desired' => __('Consigne ECS', __FILE__),
            '/temperatures/outside/vs/0|x.com.samsung.da.current' => __('Température extérieure', __FILE__),
            '/energy/consumption/vs/0|x.com.samsung.da.instantaneousPower' => __('Puissance instantanée', __FILE__),
            '/energy/consumption/vs/0|x.com.samsung.da.cumulativeConsumption' => __('Consommation cumulée', __FILE__),
            '/energy/consumption/vs/0|x.com.samsung.da.cumulativePower' => __('Consommation cumulée', __FILE__),
            '/energy/generation/vs/0|x.com.samsung.da.cumulativeGeneration' => __('Chaleur produite', __FILE__),
            '/controllerstatus/ehs/vs/0|x.com.samsung.da.ehs.boosterHeater' => __('Appoint électrique', __FILE__),
            '/controllerstatus/ehs/vs/0|x.com.samsung.da.ehs.3wayValve' => __('Vanne trois voies', __FILE__),
            '/option/outgoing/vs/0|x.com.samsung.da.away' => __('Mode absence', __FILE__),
            '/option/muteonce/vs/0|muteonce' => __('Son', __FILE__),
            '/washer/vs/0|x.com.samsung.da.waterTemperature' => __('Température de lavage', __FILE__),
            '/washer/vs/0|x.com.samsung.da.spinLevel' => __('Vitesse d’essorage', __FILE__),
            '/washer/vs/0|x.com.samsung.da.rinseCycles' => __('Nombre de rinçages', __FILE__),
            '/washer/vs/0|x.com.samsung.da.supportedWaterTemperature' => __('Températures de lavage disponibles', __FILE__),
            '/washer/vs/0|x.com.samsung.da.supportedSpinLevel' => __('Vitesses d’essorage disponibles', __FILE__),
            '/washer/vs/0|x.com.samsung.da.supportedRinseCycles' => __('Nombres de rinçages disponibles', __FILE__),
            '/operational/state/vs/0|x.com.samsung.da.state' => __('État', __FILE__),
            '/operational/state/vs/0|x.com.samsung.da.remainingTime' => __('Temps restant', __FILE__),
            '/operational/state/vs/0|x.com.samsung.da.progressPercentage' => __('Progression', __FILE__),
            '/operational/state/0|state' => __('État', __FILE__),
            '/operational/state/0|remainingTime' => __('Temps restant', __FILE__),
            '/operational/state/0|progressPercentage' => __('Progression', __FILE__),
            '/energyconsumption/0|instantaneousPower' => __('Puissance instantanée', __FILE__),
            '/energyconsumption/0|cumulativePower' => __('Consommation cumulée', __FILE__),
            '/energyconsumption/0|cumulativeUnit' => __('Unité de consommation', __FILE__),
            '/energyconsumption/0|cumulativeDate' => __('Date du relevé', __FILE__),
            '/energyconsumption/0|cumulativeDateUTC' => __('Date UTC du relevé', __FILE__),
            '/alarms/vs/0|x.com.samsung.da.items' => __('Alarmes', __FILE__),
        );
        $knownKey = $href . '|' . $field;
        if (isset($known[$knownKey])) {
            return $known[$knownKey];
        }
        if (
            preg_match('#/alarms?/(?:vs/)?\d+$#i', $href)
            && preg_match('/(?:^|\.)items$/i', $field)
        ) {
            return __('Alarmes', __FILE__);
        }
        if (preg_match('/drumCleanProposal/i', $field)) {
            return __('Alerte après', __FILE__);
        }
        if (preg_match('/washingTimes/i', $field)) {
            return __('Lavages depuis le dernier nettoyage', __FILE__);
        }
        if (preg_match('/drumCleanLog/i', $field)) {
            return __('Historique des nettoyages tambour', __FILE__);
        }
        $fieldLabel = $this->translatedIdentifier($field);
        $resource = trim(preg_replace('#/(?:vs/)?\d+$#', '', $href), '/');
        $resourceLabel = $this->translatedIdentifier($resource);
        if ($fieldLabel === $resourceLabel) {
            return $fieldLabel;
        }
        if (in_array($fieldLabel, array(__('Valeur', __FILE__), __('État', __FILE__), __('Mode', __FILE__)), true)) {
            return trim($resourceLabel . ' - ' . $fieldLabel, ' -');
        }
        return $fieldLabel !== '' ? $fieldLabel : $resourceLabel;
    }

    /**
     * Rend les noms d'entités uniques sans modifier leurs clés stables.
     *
     * @param array<int,array<string,mixed>> $entities Entités modifiées par référence.
     * @return void
     */
    private function ensureUniqueEntityNames(&$entities)
    {
        $used = array();
        foreach ($entities as &$entity) {
            $base = trim((string) ($entity['name'] ?? ''));
            if ($base === '') {
                $base = trim((string) ($entity['key'] ?? __('Information', __FILE__))) ?: __('Information', __FILE__);
            }
            $name = $base;
            $suffix = 2;
            while (isset($used[$this->nameKey($name)])) {
                $name = $base . ' (' . $suffix++ . ')';
            }
            $entity['name'] = $name;
            $used[$this->nameKey($name)] = true;
        }
        unset($entity);
    }

    /**
     * Normalise un nom pour les comparaisons d'unicité.
     *
     * @param string $name Nom visible.
     * @return string
     */
    private function nameKey($name)
    {
        $name = trim((string) $name);
        return function_exists('mb_strtolower')
            ? mb_strtolower($name, 'UTF-8')
            : strtolower($name);
    }

    /**
     * Transforme un identifiant technique en libellé français.
     *
     * @param string $identifier Identifiant Samsung ou chemin de ressource.
     * @return string
     */
    private function translatedIdentifier($identifier)
    {
        $identifier = preg_replace('/^x\.com\.samsung\.(?:da|networkaudio)\./i', '', (string) $identifier);
        $compact = strtolower(preg_replace('/[^a-z0-9]/i', '', $identifier));
        $phrases = array(
            'information' => __('Informations de l’appareil', __FILE__),
            'washer' => __('Lave-linge', __FILE__),
            'dryer' => __('Sèche-linge', __FILE__),
            'dishwasher' => __('Lave-vaisselle', __FILE__),
            'refrigeration' => __('Réfrigérateur', __FILE__),
            'operationalstate' => __('Fonctionnement', __FILE__),
            'energyconsumption' => __('Consommation électrique', __FILE__),
            'wmstatistics' => __('Entretien', __FILE__),
            'wmsetinfo' => __('Configuration du lave-linge', __FILE__),
            'course' => __('Programme', __FILE__),
            'stwashercourse' => __('Catalogue des programmes du lave-linge', __FILE__),
            'stdryercourse' => __('Catalogue des programmes du sèche-linge', __FILE__),
            'value' => __('Valeur', __FILE__),
            'state' => __('État', __FILE__),
            'mode' => __('Mode', __FILE__),
            'volume' => __('Volume', __FILE__),
            'channelvolume' => __('Volume du canal', __FILE__),
            'soundmode' => __('Mode sonore', __FILE__),
            'woofer' => __('Caisson de basses', __FILE__),
            'treble' => __('Aigus', __FILE__),
            'bass' => __('Basses', __FILE__),
            'playback' => __('Lecture', __FILE__),
            'mediaplayback' => __('Lecture média', __FILE__),
            'mediatrackcontrol' => __('Contrôle de piste', __FILE__),
            'audiotrackdata' => __('Piste audio', __FILE__),
            'picturemode' => __('Mode d’image', __FILE__),
            'channel' => __('Chaîne', __FILE__),
            'btconntype' => __('Type de connexion Bluetooth', __FILE__),
            'wmstatus' => __('État du lave-linge', __FILE__),
            'wmconfig' => __('Configuration du lave-linge', __FILE__),
            'devicetype' => __('Type d’appareil', __FILE__),
            'updateallow' => __('Mise à jour autorisée', __FILE__),
            'laundryouttime' => __('Heure de fin du linge', __FILE__),
            'seamlesscontrol' => __('Contrôle continu', __FILE__),
            'kidslockbypass' => __('Contournement de la sécurité enfants', __FILE__),
            'detergentonce' => __('Dose unique de lessive', __FILE__),
            'detergentleft' => __('Lessive restante', __FILE__),
            'detergentbase' => __('Dose de base de lessive', __FILE__),
            'detergentalarm' => __('Alerte de lessive', __FILE__),
            'detergenttype' => __('Type de lessive', __FILE__),
            'detergenttotal' => __('Quantité totale de lessive', __FILE__),
            'softenerleft' => __('Adoucissant restant', __FILE__),
            'softeneralarm' => __('Alerte d’adoucissant', __FILE__),
            'specialfunction' => __('Fonction spéciale', __FILE__),
            'laundryplannerusersettime' => __('Heure planifiée', __FILE__),
            'energylevelset' => __('Niveau d’énergie', __FILE__),
            'mostused' => __('Programme le plus utilisé', __FILE__),
            'usagesdb' => __('Base des utilisations', __FILE__),
            'timesync' => __('Synchronisation de l’heure', __FILE__),
            'drumcleanproposal' => __('Alerte après', __FILE__),
            'washingtimes' => __('Lavages depuis le dernier nettoyage', __FILE__),
            'drumcleanlog' => __('Historique des nettoyages tambour', __FILE__),
            'watertemperature' => __('Température de lavage', __FILE__),
            'supportedwatertemperature' => __('Températures de lavage disponibles', __FILE__),
            'spinlevel' => __('Vitesse d’essorage', __FILE__),
            'supportedspinlevel' => __('Vitesses d’essorage disponibles', __FILE__),
            'rinsecycles' => __('Nombre de rinçages', __FILE__),
            'supportedrinsecycles' => __('Nombres de rinçages disponibles', __FILE__),
            'drylevel' => __('Niveau de séchage', __FILE__),
            'remainingtime' => __('Temps restant', __FILE__),
            'progresstime' => __('Durée de progression', __FILE__),
            'progresspercentage' => __('Progression', __FILE__),
            'instantaneouspower' => __('Puissance instantanée', __FILE__),
            'instantaneouspowerunit' => __('Unité de puissance', __FILE__),
            'cumulativepower' => __('Consommation cumulée', __FILE__),
            'cumulativeunit' => __('Unité de consommation', __FILE__),
            'cumulativedate' => __('Date du relevé', __FILE__),
            'cumulativedateutc' => __('Date UTC du relevé', __FILE__),
            'coursetable' => __('Table des programmes', __FILE__),
            'supportedoptions' => __('Options disponibles', __FILE__),
            'ismodelsettingpoweronoff' => __('Commande marche/arrêt autorisée', __FILE__),
            'remotecontrolenabled' => __('Contrôle à distance', __FILE__),
            'kidslock' => __('Sécurité enfants', __FILE__),
            'power' => __('Alimentation', __FILE__),
            'filterlife' => __('Durée de vie du filtre', __FILE__),
            'filterstatus' => __('État du filtre', __FILE__),
            'filterremind' => __('Rappel du filtre', __FILE__),
            'voltage' => __('Tension', __FILE__),
            'electriccurrent' => __('Intensité', __FILE__),
            'frequency' => __('Fréquence', __FILE__),
            'pressure' => __('Pression', __FILE__),
            'battery' => __('Batterie', __FILE__),
            'brightness' => __('Luminosité', __FILE__),
            'humidity' => __('Humidité', __FILE__),
            'temperature' => __('Température', __FILE__),
            'flowrate' => __('Débit', __FILE__),
            'waterconsumption' => __('Consommation d’eau', __FILE__),
            'weight' => __('Poids', __FILE__),
            'co2' => __('CO₂', __FILE__),
            'voc' => __('COV', __FILE__),
        );
        if (isset($phrases[$compact])) {
            return $phrases[$compact];
        }

        $words = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $identifier);
        $words = preg_split('/[^\pL\pN]+/u', $words, -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array(
            'air' => __('air', __FILE__), 'alarm' => __('alerte', __FILE__), 'allow' => __('autorisation', __FILE__),
            'available' => __('disponible', __FILE__), 'base' => __('base', __FILE__), 'child' => __('enfants', __FILE__),
            'clean' => __('nettoyage', __FILE__), 'control' => __('contrôle', __FILE__), 'cooktop' => __('table de cuisson', __FILE__),
            'count' => __('nombre', __FILE__), 'cumulative' => __('cumulée', __FILE__), 'current' => __('actuelle', __FILE__),
            'cycle' => __('programme', __FILE__), 'date' => __('date', __FILE__), 'delay' => __('délai', __FILE__),
            'desired' => __('souhaitée', __FILE__), 'detergent' => __('lessive', __FILE__), 'device' => __('appareil', __FILE__),
            'dishwasher' => __('lave-vaisselle', __FILE__), 'door' => __('porte', __FILE__), 'dryer' => __('sèche-linge', __FILE__),
            'enabled' => __('activé', __FILE__), 'energy' => __('énergie', __FILE__), 'error' => __('erreur', __FILE__),
            'fan' => __('ventilation', __FILE__), 'filter' => __('filtre', __FILE__), 'fridge' => __('réfrigérateur', __FILE__),
            'hood' => __('hotte', __FILE__), 'kids' => __('enfants', __FILE__),
            'level' => __('niveau', __FILE__), 'lock' => __('verrouillage', __FILE__), 'log' => __('historique', __FILE__),
            'mode' => __('mode', __FILE__), 'open' => __('ouverture', __FILE__), 'option' => __('option', __FILE__),
            'oven' => __('four', __FILE__), 'power' => __('puissance', __FILE__), 'quality' => __('qualité', __FILE__),
            'refrigerator' => __('réfrigérateur', __FILE__), 'remaining' => __('restant', __FILE__),
            'remote' => __('distance', __FILE__), 'rinse' => __('rinçage', __FILE__), 'set' => __('réglage', __FILE__),
            'softener' => __('adoucissant', __FILE__), 'speed' => __('vitesse', __FILE__), 'spin' => __('essorage', __FILE__),
            'state' => __('état', __FILE__), 'status' => __('état', __FILE__), 'supported' => __('disponible', __FILE__),
            'target' => __('cible', __FILE__), 'temperature' => __('température', __FILE__), 'time' => __('temps', __FILE__),
            'total' => __('total', __FILE__),
            'type' => __('type', __FILE__), 'unit' => __('unité', __FILE__), 'update' => __('mise à jour', __FILE__),
            'usage' => __('utilisation', __FILE__), 'value' => __('valeur', __FILE__), 'washer' => __('lave-linge', __FILE__),
            'washing' => __('lavage', __FILE__), 'water' => __('eau', __FILE__),
        );
        $translated = array();
        foreach ($words as $word) {
            $key = strtolower($word);
            if (in_array($key, array('x', 'com', 'samsung', 'da', 'vs', 'st'), true) || ctype_digit($key)) {
                continue;
            }
            $translated[] = $tokens[$key] ?? $word;
        }
        return ucfirst(trim(implode(' ', $translated)));
    }

    /**
     * Retourne le nom humain d'un préfixe d'option Samsung.
     *
     * @param string $prefix Préfixe d'option.
     * @return string
     */
    private function optionName($prefix)
    {
        $names = array(
            'upperlamp' => __('Éclairage supérieur', __FILE__),
            'sound' => __('Son', __FILE__),
            'fastpreheat' => __('Préchauffage rapide', __FILE__),
            'naturalsteam' => __('Vapeur naturelle', __FILE__),
            'energysaving' => __('Économie d’énergie', __FILE__),
            'burneronalert' => __('Alerte foyer allumé', __FILE__),
            'spi' => __('Ionisation (SPI)', __FILE__),
            'autoclean' => __('Nettoyage automatique', __FILE__),
            'airmonitoring' => __('Surveillance de l’air', __FILE__),
            'stormwashzone' => __('Zone de lavage intensif', __FILE__),
            'autodoorrelease' => __('Ouverture automatique de la porte', __FILE__),
            'bubblesoak' => __('Bubble Soak', __FILE__),
            'addwash' => __('Add Wash', __FILE__),
            'prewashsetting' => __('Prélavage', __FILE__),
            'intensivesetting' => __('Lavage intensif', __FILE__),
            'energykw' => __('Consommation du cycle', __FILE__),
        );
        $key = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $prefix));
        return $names[$key] ?? $this->translatedIdentifier($prefix);
    }

    /**
     * Détermine le sous-type Jeedom d'une information.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param mixed $value Valeur courante.
     * @param array<int,array<string,mixed>> $actions Actions associées.
     * @return string `binary`, `numeric` ou `string`.
     */
    private function subtype($href, $field, $value, $actions = array())
    {
        if ($this->isBinaryField($href, $field, $value) || is_bool($value)) {
            return 'binary';
        }
        foreach ($actions as $action) {
            if (($action['subtype'] ?? '') === 'select') {
                return 'string';
            }
            if (
                ($action['key'] ?? '') === 'on'
                || ($action['key'] ?? '') === 'off'
            ) {
                return 'binary';
            }
        }
        return is_numeric($value) ? 'numeric' : 'string';
    }

    private function hasActionSubtype($actions, $subtype)
    {
        foreach ((array) $actions as $action) {
            if (($action['subtype'] ?? '') === $subtype) { return true; }
        }
        return false;
    }

    /**
     * Déduit la famille visuelle de la commande.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param mixed $value Valeur courante.
     * @param array<int,array<string,mixed>> $actions Actions associées.
     * @return string
     */
    private function platform($href, $field, $value, $actions)
    {
        if (count($actions) > 0) {
            return (string) ($actions[0]['subtype'] ?? 'switch');
        }
        if (strpos($field, 'temperature') !== false) {
            return 'sensor';
        }
        return 'raw';
    }

    /**
     * Détermine et normalise l'unité Jeedom d'une valeur numérique.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param array<string,mixed> $representation Représentation complète.
     * @param mixed $value Valeur courante.
     * @return string
     */
    private function unit($href, $field, $representation = array(), $value = null)
    {
        if (preg_match('/unit$/i', (string) $field)) {
            return '';
        }
        if (preg_match('/cumulativeDate(?:UTC)?$/i', (string) $field)) {
            return '';
        }
        if ($value !== null && !is_numeric($value)) {
            return '';
        }
        if (preg_match('/cumulativeWater$/i', $field)) {
            return 'L';
        }
        $explicit = $this->explicitUnit($field, $representation);
        if (preg_match('/cumulative(?:Power|Consumption|Generation)/i', $field)) {
            return in_array($explicit, array('Wh', 'kWh', 'MWh', 'J', ''), true) ? 'kWh' : $explicit;
        }
        if ($explicit !== '') {
            return $explicit;
        }
        if (stripos($field, 'supported') === false && preg_match('/temperature/i', $field)) {
            return '°C';
        }
        if (preg_match('/(?:humidity|percentage|percent|battery|position|brightness|dimmer)/i', $field)) {
            return '%';
        }
        if (preg_match('/voltage/i', $field)) {
            return 'V';
        }
        if (preg_match('/(?:electricCurrent|amperage)/i', $field)) {
            return 'A';
        }
        if (preg_match('/frequency/i', $field)) {
            return 'Hz';
        }
        if (preg_match('/pressure/i', $field)) {
            return 'hPa';
        }
        if (preg_match('/(?:pm1|pm2(?:\.5)?|pm10|dust)/i', $field)) {
            return 'µg/m³';
        }
        if (preg_match('/co2/i', $field)) {
            return 'ppm';
        }
        if (preg_match('/(?:voc|tvoc)/i', $field)) {
            return 'ppb';
        }
        if (preg_match('/(?:noise|soundLevel)/i', $field)) {
            return 'dB';
        }
        if (
            preg_match('/power$/i', $field)
            && strpos($href, '/power/') === false
            && $field !== 'x.com.samsung.da.power'
        ) {
            return 'W';
        }
        if (stripos($field, 'supported') === false && preg_match('/spinLevel/i', $field)) {
            return 'tr/min';
        }
        if (preg_match('/(?:rpm|rotationSpeed)/i', $field)) {
            return 'tr/min';
        }
        if (preg_match('/(?:drumCleanProposal|washingTimes)/i', $field)) {
            return __('lavages', __FILE__);
        }
        if (preg_match('/openTime$/i', $field)) {
            return 'ms';
        }
        if (preg_match('/(?:duration|remainingTime|elapsedTime)$/i', $field)) {
            return preg_match('/(?:milli|msec|Ms$)/i', $field) ? 'ms' : 's';
        }
        if (preg_match('/(?:waterConsumption|waterVolume|volume)$/i', $field)) {
            return 'L';
        }
        if (preg_match('/(?:flow|flowRate)$/i', $field)) {
            return 'L/min';
        }
        if (preg_match('/(?:weight|mass)$/i', $field)) {
            return 'kg';
        }
        return '';
    }

    /**
     * Recherche l'unité explicitement annoncée à côté d'un champ.
     *
     * @param string $field Champ Samsung.
     * @param mixed $representation Représentation complète.
     * @return string
     */
    private function explicitUnit($field, $representation)
    {
        if (!is_array($representation)) {
            return '';
        }
        $fieldKey = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $field));
        $fieldKey = preg_replace('/^xcomsamsungda/', '', $fieldKey);
        $candidateKeys = array('unit');
        if (strpos($fieldKey, 'instantaneouspower') !== false) {
            $candidateKeys[] = 'instantaneouspowerunit';
            $candidateKeys[] = 'powerunit';
        }
        if (strpos($fieldKey, 'cumulative') !== false) {
            $candidateKeys[] = 'cumulativeunit';
            $candidateKeys[] = 'cumulativepowerunit';
            $candidateKeys[] = 'cumulativegenerationunit';
        }
        if (strpos($fieldKey, 'temperature') !== false) {
            $candidateKeys[] = 'temperatureunit';
        }
        $candidateKeys[] = $fieldKey . 'unit';
        foreach ($representation as $candidate => $unit) {
            if (!is_scalar($unit)) {
                continue;
            }
            $candidateKey = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $candidate));
            $candidateKey = preg_replace('/^xcomsamsungda/', '', $candidateKey);
            if (in_array($candidateKey, $candidateKeys, true)) {
                return $this->normalizeUnit($unit);
            }
        }
        return '';
    }

    /**
     * Canonicalise les variantes d'unités vers les symboles Jeedom usuels.
     *
     * @param mixed $unit Unité annoncée par l'appareil.
     * @return string Unité sûre, ou chaîne vide.
     */
    private function normalizeUnit($unit)
    {
        $raw = trim((string) $unit);
        $key = strtolower(str_replace(array(' ', '_', '-', '°'), '', $raw));
        $units = array(
            'c' => '°C', 'celsius' => '°C', 'degc' => '°C',
            'f' => '°F', 'fahrenheit' => '°F', 'degf' => '°F',
            'percent' => '%', 'percentage' => '%', '%' => '%',
            'w' => 'W', 'watt' => 'W', 'watts' => 'W',
            'kw' => 'kW', 'kilowatt' => 'kW', 'kilowatts' => 'kW',
            'wh' => 'Wh', 'watthour' => 'Wh', 'watthours' => 'Wh',
            'kwh' => 'kWh', 'kilowatthour' => 'kWh', 'kilowatthours' => 'kWh',
            'mwh' => 'MWh', 'megawatthour' => 'MWh',
            'v' => 'V', 'volt' => 'V', 'volts' => 'V',
            'mv' => 'mV',
            'a' => 'A', 'amp' => 'A', 'amps' => 'A', 'ampere' => 'A',
            'ma' => 'mA', 'va' => 'VA', 'var' => 'VAr',
            'hz' => 'Hz', 'hertz' => 'Hz',
            'pa' => 'Pa', 'hpa' => 'hPa', 'bar' => 'bar',
            's' => 's', 'sec' => 's', 'second' => 's', 'seconds' => 's',
            'ms' => 'ms', 'millisecond' => 'ms', 'milliseconds' => 'ms',
            'min' => 'min', 'minute' => 'min', 'minutes' => 'min',
            'h' => 'h', 'hour' => 'h', 'hours' => 'h',
            'rpm' => 'tr/min', 'l' => 'L', 'liter' => 'L', 'litre' => 'L',
            'l/min' => 'L/min', 'kg' => 'kg', 'db' => 'dB',
            'dbm' => 'dBm', 'ppm' => 'ppm', 'ppb' => 'ppb',
            'j' => 'J', 'joule' => 'J', 'lux' => 'lux',
            'm3' => 'm³', 'm3/h' => 'm³/h',
            'ug/m3' => 'µg/m³', 'µg/m³' => 'µg/m³',
        );
        if (isset($units[$key])) {
            return $units[$key];
        }
        return preg_match('/^[\pL\d°%µμ\/³²·._-]{1,16}$/u', $raw) ? $raw : '';
    }

    /**
     * Détermine si un champ représente réellement un état binaire.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @param mixed $value Valeur courante.
     * @return bool
     */
    private function isBinaryField($href, $field, $value)
    {
        $known = array(
            '/power/0|value',
            '/power/vs/0|x.com.samsung.da.power',
            '/kidslock/0|value',
            '/kidslock/vs/0|x.com.samsung.da.kidsLock',
            '/remotectrl/0|value',
            '/remotectrl/vs/0|x.com.samsung.da.remoteControlEnabled',
        );
        if (in_array($href . '|' . $field, $known, true) || is_bool($value)) {
            return true;
        }
        if (!is_scalar($value)) {
            return false;
        }
        $token = strtolower(trim((string) $value));
        if (!in_array($token, array('on', 'off', 'true', 'false', 'enable', 'enabled', 'disable', 'disabled'), true)) {
            return false;
        }
        return preg_match('/(?:power|lock|enabled|indicator|alarm|allow|control|bypass|proposal)$/i', $field) === 1;
    }

    /**
     * Affecte une catégorie interne aux informations de diagnostic.
     *
     * @param string $href URI de la ressource.
     * @param string $field Champ Samsung.
     * @return string
     */
    private function category($href, $field)
    {
        return preg_match('/(?:diagnostic|error|alarm|firmware|version|serial|model)/i', $href . ' ' . $field)
            ? 'diagnostic'
            : '';
    }

    /**
     * Compare deux noms de champs après retrait des qualificatifs usuels.
     *
     * @param string $field Champ principal.
     * @param string $candidate Champ candidat.
     * @return bool
     */
    private function similarField($field, $candidate)
    {
        $normalize = function ($value) {
            return strtolower(preg_replace('/(?:supported|available|desired|current|modes?|values?)/i', '', (string) $value));
        };
        $left = $normalize($field);
        $right = $normalize($candidate);
        return $left === ''
            || $right === ''
            || strpos($left, $right) !== false
            || strpos($right, $left) !== false;
    }

    /**
     * Convertit une durée `HH:MM:SS` en heures décimales.
     *
     * @param mixed $value Durée Samsung.
     * @return float|int
     */
    private function durationHours($value)
    {
        $parts = array_map('intval', explode(':', (string) $value));
        if (count($parts) === 3) {
            return $parts[0] + ($parts[1] / 60) + ($parts[2] / 3600);
        }
        if (count($parts) === 2) {
            return ($parts[0] / 60) + ($parts[1] / 3600);
        }
        return 0;
    }

    /**
     * Interprète les représentations booléennes rencontrées dans le protocole.
     *
     * @param mixed $value Valeur brute.
     * @return bool
     */
    private function toBoolean($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (float) $value !== 0.0;
        }
        return in_array(strtolower(trim((string) $value)), array('1', 'true', 'on', 'enable', 'enabled', 'yes'), true);
    }

    /**
     * Vérifie la fin d'une chaîne sans dépendre des fonctions PHP récentes.
     *
     * @param string $value Chaîne complète.
     * @param string $suffix Suffixe recherché.
     * @return bool
     */
    private function endsWith($value, $suffix)
    {
        $suffixLength = strlen($suffix);
        return $suffixLength === 0 || substr($value, -$suffixLength) === $suffix;
    }

}
