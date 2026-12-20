<?php

/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

require_once __DIR__ . '/../../../../core/php/core.inc.php';
require_once __DIR__ . '/LocalThingsProtocol.php';
require_once __DIR__ . '/LocalThingsTransport.php';
require_once __DIR__ . '/LocalThingsMapper.php';
require_once __DIR__ . '/LocalThingsWidget.php';
require_once __DIR__ . '/LocalThingsClient.php';
require_once __DIR__ . '/LocalThingsCertificateDiagnostic.php';
require_once __DIR__ . '/LocalThingsDaemonClient.php';
require_once __DIR__ . '/LocalThingsDaemon.php';
require_once __DIR__ . '/LocalThingsOfflineBackoff.php';
require_once __DIR__ . '/LocalThingsOwnerPskImporter.php';
require_once __DIR__ . '/LocalThingsLegacyProbe.php';
require_once __DIR__ . '/LocalThingsLegacyClient.php';
require_once __DIR__ . '/LocalThingsLegacyToken.php';
require_once __DIR__ . '/LocalThingsLegacySecret.php';

/**
 * Représente un équipement LocalThings et son intégration au cycle de vie Jeedom.
 */
class localthings extends eqLogic
{
    public static $_pluginVersion = '0.11.0';
    public static $_widgetPossibility = array('custom' => true, 'custom::layout' => true);
    private static $daemonDeviceClient = null;
    private static $discoveryLease = null;

    /**
     * Return privacy-safe aggregate diagnostics for a Community support post.
     */
    public static function getConfigForCommunity($_separator = '<br>')
    {
        if (!is_string($_separator) || !in_array($_separator, array('<br>', '<br/>', '<br />', "\n"), true)) {
            $_separator = '<br>';
        }
        $unknown = __('Inconnu', __FILE__);
        $isTrue = static function ($value) { return in_array($value, array(true, 1, '1'), true); };
        $isFalse = static function ($value) { return in_array($value, array(false, 0, '0'), true); };
        $integer = static function ($value, $min, $max) {
            if ((!is_int($value) && !is_string($value)) || preg_match('/^[0-9]{1,10}$/D', (string) $value) !== 1) {
                return null;
            }
            $number = (int) $value;
            return $number >= $min && $number <= $max ? $number : null;
        };
        $present = static function ($value) { return is_string($value) && trim($value) !== ''; };
        $format = static function ($value, $kind, $args = array()) use ($unknown) {
            switch ($kind) {
                case 'enum':
                    if (!is_string($value) && !is_int($value)) { return $unknown; }
                    $value = (string) $value;
                    return in_array($value, $args, true) ? $value : $unknown;
            }
            return $unknown;
        };
        $equipments = eqLogic::byType(__CLASS__);
        $equipments = is_array($equipments) ? $equipments : array();
        $lines = array('<!-- JEEDOM_PLUGIN_DIAGNOSTICS_START -->', __('Équipements configurés', __FILE__) . ' : ' . count($equipments));
        $total = 0;
        $invalid = 0;
        foreach ($equipments as $equipment) {
            $items = array($equipment);
            foreach ($items as $item) {
                $value = $item->getConfiguration('auth_mode', '');
                $matched = is_string($value) && in_array($value, array('server_certificate_readonly'), true);
                if ($matched) { $total++; }
            }
        }
        $lines[] = __('Lecture seule', __FILE__) . ' : ' . ($invalid > 0 ? $unknown : (string) $total);
        $total = 0;
        $invalid = 0;
        foreach ($equipments as $equipment) {
            $items = array($equipment);
            foreach ($items as $item) {
                $value = $item->getConfiguration('auth_mode', '');
                $matched = is_string($value) && in_array($value, array('certificate', 'owner_psk'), true);
                if ($matched) { $total++; }
            }
        }
        $lines[] = __('Connexion standard', __FILE__) . ' : ' . ($invalid > 0 ? $unknown : (string) $total);
        $total = 0;
        $invalid = 0;
        foreach ($equipments as $equipment) {
            $items = array($equipment);
            foreach ($items as $item) {
                $value = $item->getConfiguration('auth_mode', '');
                $matched = is_string($value) && in_array($value, array('server_certificate_readonly', 'certificate', 'owner_psk'), true);
                if (!$matched) { $total++; }
            }
        }
        $lines[] = __('Authentification inconnue', __FILE__) . ' : ' . ($invalid > 0 ? $unknown : (string) $total);
        $lines[] = __('Polling en ligne', __FILE__) . ' : ' . $format(config::byKey('poll_interval_online', __CLASS__, ''), 'enum', array('10s', '20s', '30s', '1', '2', '3', '4', '5', '10', '15', '30', '60'));
        $lines[] = __('Polling hors ligne (min)', __FILE__) . ' : ' . $format(config::byKey('poll_interval_offline', __CLASS__, ''), 'enum', array('1', '2', '3', '4', '5', '10', '15', '30', '60'));
        $total = 0;
        $invalid = 0;
        foreach ($equipments as $equipment) {
            $items = array($equipment);
            foreach ($items as $item) {
                $value = $item->getConfiguration('offline_retry_failures', '');
                $number = $integer($value, 0, 1000000);
                if ($number === null) { $invalid++; } else { $total += ($number > 0 ? 1 : 0); }
            }
        }
        $lines[] = __('Équipements avec échecs mémorisés', __FILE__) . ' : ' . ($invalid > 0 ? $unknown : (string) $total);
        $typeCounts = array('dtls' => 0, 'legacy_8888' => 0, 'coap' => 0, 'none' => 0);
        foreach ($equipments as $equipment) {
            $type = self::connectionType($equipment->getConfiguration('auth_mode', ''));
            $typeCounts[$type]++;
        }
        $lines[] = __('Type de connexion — DTLS', __FILE__) . ' : ' . $typeCounts['dtls'];
        $lines[] = __('Type de connexion — Legacy 8888', __FILE__) . ' : ' . $typeCounts['legacy_8888'];
        $lines[] = __('Type de connexion — CoAP public', __FILE__) . ' : ' . $typeCounts['coap'];
        $lines[] = __('Type de connexion — Ni DTLS, ni 8888, ni CoAP', __FILE__) . ' : ' . $typeCounts['none'];
        $lines[] = '<!-- JEEDOM_PLUGIN_DIAGNOSTICS_END -->';
        return implode($_separator, $lines) . $_separator;
    }

    /**
     * Pur : type de connexion local déduit du mode d'authentification enregistré.
     * Sert au badge de la page équipement et au diagnostic communauté.
     *
     * @param string $authMode Mode d'authentification (auth_mode).
     * @return string 'dtls'|'legacy_8888'|'coap'|'none'
     */
    public static function connectionType($authMode)
    {
        switch ((string) $authMode) {
            case 'certificate':
            case 'owner_psk':
                return 'dtls';
            case 'legacy_token':
                return 'legacy_8888';
            case LocalThingsDeviceClient::AUTH_READ_ONLY:
                return 'coap';
            default:
                return 'none';
        }
    }

    /**
     * Pur : libellé localisé du type de connexion pour le badge équipement.
     *
     * @param string $authMode
     * @return string
     */
    public static function connectionTypeLabel($authMode)
    {
        switch (self::connectionType($authMode)) {
            case 'dtls':
                return __('DTLS (OCF sécurisé)', __FILE__);
            case 'legacy_8888':
                return __('Legacy 8888 (pré-DTLS)', __FILE__);
            case 'coap':
                return __('CoAP public (lecture seule)', __FILE__);
            default:
                return __('Ni DTLS, ni 8888, ni CoAP', __FILE__);
        }
    }

    /**
     * Anti-doublon DHCP : retrouve un équipement parent par identité stable (numéro
     * de série ou di authentifié) même si device_id/host a changé après un nouveau
     * bail. Réutilise eqLogic::byTypeAndSearchConfiguration du core Jeedom plutôt
     * que de refabriquer une recherche par configuration.
     *
     * @param array<string,mixed> $device
     * @return object|null
     */
    private static function byStableIdentity($device)
    {
        foreach (array('serial', 'ocf_di') as $key) {
            $value = trim((string) ($device[$key] ?? ''));
            if ($value === '') {
                continue;
            }
            $matches = eqLogic::byTypeAndSearchConfiguration(__CLASS__, array($key => $value));
            if (!is_array($matches)) {
                continue;
            }
            foreach ($matches as $candidate) {
                if (is_object($candidate) && trim((string) $candidate->getConfiguration('subdevice_uuid', '')) === ''
                    && trim((string) $candidate->getConfiguration($key, '')) === $value
                    && self::identityCompatible($candidate, $device)) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    /**
     * Retourne le répertoire des ressources distribuées avec le plugin.
     *
     * @return string
     */
    private static function resourcePath()
    {
        return realpath(__DIR__ . '/../../resources');
    }

    /**
     * Retourne le répertoire persistant privé du plugin en le créant au besoin.
     *
     * @return string
     */
    private static function dataPath()
    {
        $path = realpath(__DIR__ . '/../..') . '/data';
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException(__('Création du répertoire de données impossible', __FILE__));
        }
        @chmod($path, 0700);
        return $path;
    }

    private static function pluginRoot()
    {
        return dirname(__DIR__, 2);
    }

    public static function daemonRuntimePath()
    {
        $path = rtrim((string) jeedom::getTmpFolder(__CLASS__), '/') . '/daemon';
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException(__('Création du répertoire du démon impossible', __FILE__));
        }
        @chmod($path, 0700);
        return $path;
    }

    private static function daemonIpc($timeout = 45.0)
    {
        return new LocalThingsDaemonClient(self::daemonRuntimePath(), $timeout);
    }

    public static function enterDaemonMode()
    {
        if (!(self::$daemonDeviceClient instanceof LocalThingsDeviceClient)) {
            self::$daemonDeviceClient = self::buildDeviceClient(__CLASS__);
        }
        return self::$daemonDeviceClient;
    }

    public static function leaveDaemonMode()
    {
        if (self::$daemonDeviceClient instanceof LocalThingsDeviceClient) {
            self::$daemonDeviceClient->closeSessions();
        }
        self::$daemonDeviceClient = null;
        self::$discoveryLease = null;
    }

    /**
     * Charge et valide les sous-réseaux configurés pour la découverte.
     *
     * @return string[] Réseaux IPv4 au format CIDR.
     */
    private static function configuredNetworks()
    {
        $raw = (string) config::byKey('discovery_networks', __CLASS__, '');
        $rows = preg_split('/[\s,;]+/', trim($raw));
        $networks = array_values(array_filter(array_map('trim', $rows), 'strlen'));
        if (count($networks) === 0) {
            $host = (string) parse_url(network::getNetworkAccess('internal'), PHP_URL_HOST);
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $octets = explode('.', $host);
                $networks[] = $octets[0] . '.' . $octets[1] . '.' . $octets[2] . '.0/24';
            }
        }
        return LocalThingsDiscovery::validateNetworks(array_values(array_unique($networks)));
    }

    /**
     * Construit le magasin de certificats du plugin.
     *
     * @return LocalThingsCertificateStore
     */
    public static function certificateStore()
    {
        return new LocalThingsCertificateStore(
            self::dataPath(),
            function ($level, $message) {
                log::add(__CLASS__, $level, $message);
            }
        );
    }

    /**
     * Construit un client LocalThings prêt à journaliser dans Jeedom.
     *
     * @return LocalThingsDeviceClient
     */
    private static function buildDeviceClient($logName = 'localthings')
    {
        $openssl = LocalThingsDeviceClient::findOpenSsl();
        if ($openssl === '' || !LocalThingsDeviceClient::supportsDtls($openssl)) {
            throw new RuntimeException(__('OpenSSL avec prise en charge DTLS est introuvable', __FILE__));
        }
        return new LocalThingsDeviceClient(
            $openssl,
            self::certificateStore(),
            self::resourcePath() . '/certificates/ocf_root_ca.pem',
            null,
            function ($level, $message) use ($logName) {
                log::add($logName, $level, $message);
            }
        );
    }

    public static function deviceClient($logName = 'localthings')
    {
        if (self::$daemonDeviceClient instanceof LocalThingsDeviceClient && $logName === __CLASS__) {
            return self::$daemonDeviceClient;
        }
        return self::buildDeviceClient($logName);
    }

    /**
     * Retourne l'état des dépendances au format attendu par Jeedom.
     *
     * @return array<string,mixed>
     */
    public static function dependancy_info()
    {
        $openssl = LocalThingsDeviceClient::findOpenSsl();
        $state = $openssl !== '' && LocalThingsDeviceClient::supportsDtls($openssl) ? 'ok' : 'nok';
        return array(
            'log' => __CLASS__ . '_update',
            'progress_file' => jeedom::getTmpFolder(__CLASS__) . '/dependance',
            'state' => $state,
        );
    }

    /**
     * Prépare la commande d'installation des dépendances Jeedom.
     *
     * @return array<string,string>
     */
    public static function dependancy_install()
    {
        log::remove(__CLASS__ . '_update');
        return array(
            'script' => '/bin/bash ' . escapeshellarg(self::resourcePath() . '/install.sh')
                . ' ' . escapeshellarg(jeedom::getTmpFolder(__CLASS__) . '/dependance'),
            'log' => log::getPathToLog(__CLASS__ . '_update'),
        );
    }

    /**
     * Démarre une découverte sur les sous-réseaux configurés.
     *
     * @return array<string,mixed> État initial de la tâche.
     */
    public static function synchronize()
    {
        self::assertCertificates();
        $networks = self::configuredNetworks();
        log::add(__CLASS__, 'info', sprintf(__('[Discovery] Découverte réseau demandée : %s', __FILE__), implode(', ', $networks)));
        $lease = self::daemonIpc(5.0)->request('discovery.pause', array(), 5000);
        $token = (string) ($lease['token'] ?? '');
        try {
            $status = LocalThingsDiscovery::start(
                self::resourcePath() . '/discover.php',
                $networks,
                array(),
                log::getPathToLog(__CLASS__),
                $token
            );
        } catch (Throwable $error) {
            self::resumeDiscoveryLease($token);
            throw $error;
        }
        log::add(__CLASS__, 'info', sprintf(__('[Discovery] Tâche PHP lancée, PID=%d', __FILE__), (int) ($status['worker_pid'] ?? 0)));
        return $status;
    }

    /**
     * Démarre une découverte exhaustive sur une adresse précise.
     *
     * @param string $host Adresse IPv4 cible.
     * @return array<string,mixed> État initial de la tâche.
     */
    public static function probeHost($host)
    {
        $host = trim((string) $host);
        if ((new LocalThingsOwnerPsk(self::dataPath()))->load($host) === null) {
            self::assertCertificates();
        }
        log::add(__CLASS__, 'info', sprintf(__('[Discovery] Ajout manuel demandé pour %s', __FILE__), $host));
        $lease = self::daemonIpc(5.0)->request('discovery.pause', array(), 5000);
        $token = (string) ($lease['token'] ?? '');
        try {
            $status = LocalThingsDiscovery::start(
                self::resourcePath() . '/discover.php',
                array(),
                array($host),
                log::getPathToLog(__CLASS__),
                $token
            );
        } catch (Throwable $error) {
            self::resumeDiscoveryLease($token);
            throw $error;
        }
        log::add(__CLASS__, 'info', sprintf(
            __('[Discovery] Tâche PHP manuelle lancée, PID=%d', __FILE__),
            (int) ($status['worker_pid'] ?? 0)
        ));
        return $status;
    }

    /**
     * Démarre une découverte exhaustive sur plusieurs adresses déjà munies
     * d'une clé OwnerPSK vérifiée.
     *
     * @param array<int,mixed> $hosts Adresses IPv4 cibles.
     * @return array<string,mixed> État initial de la tâche.
     */
    public static function probeHosts(array $hosts)
    {
        if (count($hosts) < 1 || count($hosts) > 20) {
            throw new InvalidArgumentException(__('Entre 1 et 20 adresses OwnerPSK sont attendues', __FILE__));
        }
        $validated = array();
        $store = new LocalThingsOwnerPsk(self::dataPath());
        foreach ($hosts as $host) {
            $host = trim((string) $host);
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                throw new InvalidArgumentException(__('Adresse IPv4 OwnerPSK invalide', __FILE__));
            }
            if ($store->load($host) === null) {
                throw new RuntimeException(__('Aucune clé OwnerPSK vérifiée pour ', __FILE__) . $host);
            }
            $validated[$host] = $host;
        }
        $validated = array_values($validated);
        log::add(__CLASS__, 'info', sprintf(
            __('[Discovery] Ajout OwnerPSK demandé pour %d adresse(s)', __FILE__),
            count($validated)
        ));
        $lease = self::daemonIpc(5.0)->request('discovery.pause', array(), 5000);
        $token = (string) ($lease['token'] ?? '');
        try {
            $status = LocalThingsDiscovery::start(
                self::resourcePath() . '/discover.php',
                array(),
                $validated,
                log::getPathToLog(__CLASS__),
                $token
            );
        } catch (Throwable $error) {
            self::resumeDiscoveryLease($token);
            throw $error;
        }
        log::add(__CLASS__, 'info', sprintf(
            __('[Discovery] Tâche OwnerPSK lancée, PID=%d', __FILE__),
            (int) ($status['worker_pid'] ?? 0)
        ));
        return $status;
    }

    /**
     * Lit l'état courant de la découverte.
     *
     * @return array<string,mixed>
     */
    public static function scanStatus()
    {
        return LocalThingsDiscovery::readStatus();
    }

    public static function resumeDiscoveryLease($token)
    {
        $token = trim((string) $token);
        if ($token === '') {
            return false;
        }
        try {
            self::daemonIpc(5.0)->request('discovery.resume', array('token' => $token), 5000);
            return true;
        } catch (Throwable $error) {
            log::add(__CLASS__, 'warning', '[Discovery] Reprise du démon impossible : ' . $error->getMessage());
            return false;
        }
    }

    /** Demande l'arrêt de la découverte identifiée par l'interface. */
    public static function stopDiscovery($jobId)
    {
        $status = LocalThingsDiscovery::stop($jobId);
        if (!empty($status['stop_requested'])) {
            log::add(__CLASS__, 'info', '[Discovery] Arrêt demandé depuis Jeedom');
        }
        return $status;
    }

    /**
     * Compare les profils de certificat acceptés par un appareil.
     *
     * Sérialisé sur l'hôte comme une découverte : un seul client DTLS actif est
     * autorisé par appareil. En lecture seule, sans création d'équipement.
     *
     * @param string $host Adresse IPv4 cible.
     * @param mixed $port Port DTLS, ou vide pour le port déjà enregistré.
     * @return array<int,array<string,mixed>>
     */
    public static function compareCertificates($host, $port = null)
    {
        self::assertCertificates();
        $host = trim((string) $host);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException(__('Adresse IPv4 invalide', __FILE__));
        }
        $port = (int) $port;
        if ($port < 1 || $port > 65535) {
            $port = self::registeredPort($host);
        }
        $diagnostic = new LocalThingsCertificateDiagnostic(
            LocalThingsDeviceClient::findOpenSsl(),
            self::certificateStore(),
            self::resourcePath() . '/certificates/ocf_root_ca.pem',
            function ($level, $message) { log::add(__CLASS__, $level, $message); }
        );
        // Même verrou qu'une découverte : un seul client DTLS actif par appareil.
        return self::deviceClient()->withHostLockFor(
            $host,
            function () use ($diagnostic, $host, $port) {
                $port = self::deviceClient()->certificateDiagnosticPort($host, $port > 0 ? $port : null);
                log::add(__CLASS__, 'info', '[Certificat comparatif] Endpoint détecté : ' . $host . ':' . $port);
                return $diagnostic->compare($host, $port);
            }
        );
    }

    /**
     * Retrouve le port DTLS d'un appareil déjà enregistré.
     *
     * @param string $host Adresse IPv4 cible.
     * @return int Port connu, ou 0.
     */
    private static function registeredPort($host)
    {
        foreach (self::byType(__CLASS__) as $eqLogic) {
            if ((string) $eqLogic->getConfiguration('host') === $host) {
                $port = (int) $eqLogic->getConfiguration('port');
                if ($port > 0) {
                    return $port;
                }
            }
        }
        return 0;
    }

    /**
     * Diagnostique les prérequis du transport DTLS.
     *
     * @return array<string,mixed>
     */
    public static function transportStatus()
    {
        $openssl = LocalThingsDeviceClient::findOpenSsl();
        $phpOpenSsl = function_exists('openssl_x509_read')
            && function_exists('openssl_pkey_new')
            && function_exists('openssl_x509_verify');
        return array(
            'ok' => $openssl !== ''
                && LocalThingsDeviceClient::supportsDtls($openssl)
                && $phpOpenSsl,
            'path' => $openssl,
            'php' => PHP_VERSION,
            'proc_open' => function_exists('proc_open'),
            'exec' => function_exists('exec'),
            'curl' => function_exists('curl_init'),
            'openssl_extension' => $phpOpenSsl,
            'php_cli' => LocalThingsDiscovery::findPhpCli(),
        );
    }

    /**
     * Retourne l'état du magasin de certificats.
     *
     * @return array<string,mixed>
     */
    public static function certificateStatus()
    {
        return self::certificateStore()->status();
    }

    /**
     * Télécharge et installe le bundle communautaire de certificats.
     *
     * @return array<string,mixed>
     */
    public static function bootstrapCertificates()
    {
        return self::certificateStore()->bootstrap();
    }

    /**
     * Installe les certificats fournis depuis la configuration Jeedom.
     *
     * @param string $certificate Chaîne de certificats PEM.
     * @param string $privateKey Clé privée PEM.
     * @return array<string,mixed>
     */
    public static function installCertificates($certificate, $privateKey)
    {
        return self::certificateStore()->install($certificate, $privateKey);
    }

    /**
     * Interrompt l'opération lorsque les certificats ne sont pas configurés.
     *
     * @return void
     */
    private static function assertCertificates()
    {
        if (!self::certificateStore()->isConfigured()) {
            throw new RuntimeException(__('Configurez d’abord les certificats LocalThings', __FILE__));
        }
    }

    /**
     * Crée ou actualise un équipement Jeedom depuis un instantané LocalThings.
     *
     * @param array<string,mixed> $snapshot Appareil, entités et états découverts.
     * @return array<string,mixed> Résumé de l'équipement enregistré.
     */
    public static function registerSnapshot($snapshot)
    {
        if (!is_array($snapshot) || !isset($snapshot['device']) || !is_array($snapshot['device'])) {
            throw new InvalidArgumentException(__('Réponse LocalThings invalide', __FILE__));
        }
        $device = $snapshot['device'];
        $deviceId = trim((string) ($device['device_id'] ?? ''));
        if ($deviceId === '' || strlen($deviceId) > 255) {
            throw new InvalidArgumentException(__('Identifiant d’appareil invalide', __FILE__));
        }
        $subdeviceUuid = trim((string) ($device['subdevice_uuid'] ?? ''));
        $eqLogic = self::byDeviceId($deviceId);
        if (is_object($eqLogic) && !self::identityCompatible($eqLogic, $device)) {
            $eqLogic = null;
        }
        if (!is_object($eqLogic) && $subdeviceUuid === '') {
            $eqLogic = self::byStableIdentity($device);
        }
        if (!is_object($eqLogic) && $subdeviceUuid === '') {
            $eqLogic = self::byEndpoint(
                (string) ($device['host'] ?? ''),
                (int) ($device['port'] ?? 0),
                $device
            );
        }
        $isNew = !is_object($eqLogic);
        if ($isNew) {
            $eqLogic = new self();
            $eqLogic->setEqType_name(__CLASS__);
            $eqLogic->setLogicalId('device_' . substr(sha1($deviceId), 0, 24));
            $eqLogic->setName(trim((string) ($device['name'] ?? '')) ?: 'Samsung LocalThings');
            $eqLogic->setIsEnable(1);
            $eqLogic->setIsVisible(1);
        }
        $eqLogic->setConfiguration('device_id', $deviceId);
        $ocfDi = trim((string) ($device['ocf_di'] ?? ''));
        if ($ocfDi !== '') {
            $eqLogic->setConfiguration('ocf_di', $ocfDi);
        }
        $eqLogic->setConfiguration('parent_device_id', (string) ($device['parent_device_id'] ?? ''));
        $eqLogic->setConfiguration('subdevice_uuid', $subdeviceUuid);
        $eqLogic->setConfiguration('serial', (string) ($device['serial'] ?? ''));
        $eqLogic->setConfiguration('host', (string) ($device['host'] ?? ''));
        $eqLogic->setConfiguration('port', (int) ($device['port'] ?? 0));
        $eqLogic->setConfiguration('auth_mode', (string) ($device['auth_mode'] ?? 'certificate'));
        $eqLogic->setConfiguration('access_mode', (($device['auth_mode'] ?? '') === LocalThingsDeviceClient::AUTH_READ_ONLY
            || ($device['auth_mode'] ?? '') === 'legacy_token')
            ? __('Lecture seule — pilotage non validé', __FILE__) : __('Connexion standard', __FILE__));
        $eqLogic->setConfiguration('connection_type', self::connectionTypeLabel((string) ($device['auth_mode'] ?? 'certificate')));
        $eqLogic->setConfiguration('manufacturer', (string) ($device['manufacturer'] ?? 'Samsung'));
        $eqLogic->setConfiguration('model', (string) ($device['model'] ?? ''));
        $eqLogic->setConfiguration('device_type', (string) ($device['device_type'] ?? 'unknown'));
        $eqLogic->setConfiguration('last_error', (string) ($device['last_error'] ?? ''));
        $lastUpdate = (int) ($device['last_update'] ?? time());
        $eqLogic->setConfiguration('last_communication', date('Y-m-d H:i:s', $lastUpdate));
        $eqLogic->setConfiguration('last_refresh', $lastUpdate);
        $eqLogic->setConfiguration('offline_retry_failures', 0);
        $eqLogic->save();

        self::ensureConnectedCommand($eqLogic);
        self::ensureRefreshCommand($eqLogic);
        if (isset($snapshot['entities']) && is_array($snapshot['entities'])) {
            self::syncCommands($eqLogic, $snapshot['entities']);
        }
        self::applyStates($eqLogic, $snapshot['states'] ?? array(), true);
        if ($isNew) {
            log::add(__CLASS__, 'info', __('Nouvel appareil local découvert : ', __FILE__) . $eqLogic->getHumanName());
        }
        $subdeviceSummaries = array();
        foreach ((array) ($snapshot['subdevices'] ?? array()) as $subdeviceSnapshot) {
            if (is_array($subdeviceSnapshot)) {
                $subdeviceSummaries[] = self::registerSnapshot($subdeviceSnapshot);
            }
        }
        return array(
            'id' => $eqLogic->getId(),
            'name' => $eqLogic->getName(),
            'device_id' => $deviceId,
            'host' => $eqLogic->getConfiguration('host'),
            'subdevices' => $subdeviceSummaries,
        );
    }

    /**
     * Recherche un équipement par identifiant physique stable.
     *
     * @param string $deviceId Identifiant LocalThings.
     * @return localthings|null
     */
    private static function byDeviceId($deviceId)
    {
        foreach (self::byType(__CLASS__) as $eqLogic) {
            if ((string) $eqLogic->getConfiguration('device_id') === (string) $deviceId) {
                return $eqLogic;
            }
        }
        return null;
    }

    /** Un bail DHCP ne doit pas fusionner deux identités différentes ni un parent et un enfant. */
    private static function identityCompatible($equipment, array $device)
    {
        if (trim((string) $equipment->getConfiguration('subdevice_uuid', '')) !== trim((string) ($device['subdevice_uuid'] ?? ''))) {
            return false;
        }
        foreach (array('ocf_di', 'serial') as $key) {
            $known = trim((string) $equipment->getConfiguration($key, ''));
            $received = trim((string) ($device[$key] ?? ''));
            if ($known !== '' && $received !== '') { return $known === $received; }
        }
        return true;
    }

    /**
     * Recherche un équipement existant par adresse et port.
     *
     * @param string $host Adresse IPv4.
     * @param int $port Port DTLS.
     * @return localthings|null
     */
    private static function byEndpoint($host, $port, array $device)
    {
        if ($host === '' || $port === 0) {
            return null;
        }
        foreach (self::byType(__CLASS__) as $eqLogic) {
            if (
                (string) $eqLogic->getConfiguration('host') === (string) $host
                && (int) $eqLogic->getConfiguration('port') === (int) $port
                && self::identityCompatible($eqLogic, $device)
            ) {
                return $eqLogic;
            }
        }
        return null;
    }

    /**
     * Crée la commande d'état de connexion si elle est absente.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @return void
     */
    private static function ensureConnectedCommand($eqLogic)
    {
        $command = $eqLogic->getCmd('info', 'connected');
        if (!is_object($command)) {
            $command = new localthingsCmd();
            $command->setEqLogic_id($eqLogic->getId());
            $command->setLogicalId('connected');
            $command->setName(__('Connecté', __FILE__));
            $command->setType('info');
            $command->setSubType('binary');
            $command->setIsVisible(1);
            $command->setIsHistorized(0);
            $command->setConfiguration('managedByLocalThings', 1);
            $command->setConfiguration('entityKey', '__connected');
            $command->save();
        }
    }

    /**
     * Crée ou normalise la commande de rafraîchissement native.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @return void
     */
    private static function ensureRefreshCommand($eqLogic)
    {
        $command = $eqLogic->getCmd('action', 'refresh');
        $nameRegistry = self::commandNameRegistry($eqLogic);
        if (!is_object($command)) {
            $command = new localthingsCmd();
            $command->setEqLogic_id($eqLogic->getId());
            $command->setLogicalId('refresh');
            $command->setType('action');
        }
        self::releaseCommandName($nameRegistry, $command);
        $command->setName(
            self::reserveCommandName($nameRegistry, __('Rafraîchir', __FILE__), 'refresh')
        );
        $command->setSubType('other');
        $command->setIsVisible(1);
        $command->setConfiguration('managedByLocalThings', 1);
        $command->setConfiguration('entityKey', '__refresh');
        $command->setConfiguration('operation', 'refresh');
        $command->setConfiguration('fixedValue', 'null');
        $command->setConfiguration('extra', '{}');
        $command->save();
    }

    /**
     * Génère un identifiant logique court et stable pour une commande.
     *
     * @param string $prefix Préfixe `info` ou `action`.
     * @param string $key Clé sémantique complète.
     * @return string
     */
    private static function commandLogicalId($prefix, $key)
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $key);
        $clean = trim($clean, '_') ?: 'value';
        return $prefix . '_' . substr($clean, 0, 80) . '_' . substr(sha1((string) $key), 0, 8);
    }

    /**
     * Normalise un nom de commande pour les comparaisons d'unicité.
     *
     * @param string $name Nom visible.
     * @return string
     */
    private static function commandNameKey($name)
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) $name));
        return function_exists('mb_strtolower')
            ? mb_strtolower($name, 'UTF-8')
            : strtolower($name);
    }

    /**
     * Indexe les noms déjà réservés sur un équipement.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @return array<string,string> Nom normalisé vers identifiant logique.
     */
    private static function commandNameRegistry($eqLogic)
    {
        $registry = array();
        foreach (array('info', 'action') as $type) {
            foreach ($eqLogic->getCmd($type) as $command) {
                $key = self::commandNameKey($command->getName());
                if ($key !== '') {
                    $registry[$key] = (string) $command->getLogicalId();
                }
            }
        }
        return $registry;
    }

    /**
     * Libère le nom courant d'une commande avant son renommage.
     *
     * @param array<string,string> $registry Registre modifié par référence.
     * @param cmd|null $command Commande concernée.
     * @return void
     */
    private static function releaseCommandName(&$registry, $command)
    {
        if (!is_object($command)) {
            return;
        }
        $key = self::commandNameKey($command->getName());
        $logicalId = (string) $command->getLogicalId();
        if ($key !== '' && isset($registry[$key]) && $registry[$key] === $logicalId) {
            unset($registry[$key]);
        }
    }

    /**
     * Réserve un nom unique en ajoutant un suffixe lisible si nécessaire.
     *
     * @param array<string,string> $registry Registre modifié par référence.
     * @param string $preferredName Nom souhaité.
     * @param string $logicalId Identifiant logique propriétaire.
     * @return string Nom réellement réservé.
     */
    private static function reserveCommandName(&$registry, $preferredName, $logicalId)
    {
        $base = preg_replace('/\s+/u', ' ', trim((string) $preferredName));
        if ($base === '') {
            $base = __('Commande', __FILE__);
        }

        $name = $base;
        $suffix = 2;
        $key = self::commandNameKey($name);
        while (isset($registry[$key]) && $registry[$key] !== (string) $logicalId) {
            $name = $base . ' (' . $suffix++ . ')';
            $key = self::commandNameKey($name);
        }
        $registry[$key] = (string) $logicalId;
        return $name;
    }

    /**
     * Conserve l’ordre, les libellés et les valeurs ajoutées par l’utilisateur.
     *
     * Une option auparavant générée mais que l’appareil ne publie plus est
     * retirée. Une valeur absente de la précédente liste générée est considérée
     * comme personnalisée et ne doit jamais disparaître au prochain polling.
     *
     * @param string $stored Liste actuellement enregistrée.
     * @param string $generated Liste fraîchement annoncée par l’appareil.
     * @param string $previousGenerated Dernière liste générée connue.
     * @return string
     */
    private static function mergeListValueOrder($stored, $generated, $previousGenerated = '', $refreshLabels = false)
    {
        $parse = static function ($list) {
            $entries = array();
            foreach (array_filter(explode(';', (string) $list), 'strlen') as $entry) {
                $parts = explode('|', $entry, 2);
                $value = (string) $parts[0];
                if ($value !== '') {
                    $entries[$value] = $entry;
                }
            }
            return $entries;
        };
        $generatedEntries = $parse($generated);
        if (count($generatedEntries) === 0) {
            return (string) $stored;
        }
        $previousEntries = $parse($previousGenerated);

        $ordered = array();
        foreach ($parse($stored) as $value => $entry) {
            if (isset($generatedEntries[$value])) {
                // Le libellé saisi par l’utilisateur prévaut sur la traduction générée.
                $ordered[] = $refreshLabels && ($previousEntries[$value] ?? null) === $entry
                    ? $generatedEntries[$value] : $entry;
                unset($generatedEntries[$value]);
                continue;
            }
            if (count($previousEntries) === 0 || !isset($previousEntries[$value])) {
                $ordered[] = $entry;
            }
        }
        foreach ($generatedEntries as $entry) {
            $ordered[] = $entry;
        }
        return implode(';', $ordered);
    }

    /**
     * Autorise les valeurs générées et les valeurs ajoutées à la liste Jeedom.
     *
     * La recette reste la source de vérité du transport ; seules les valeurs
     * réellement présentes dans la liste de la commande sont ajoutées. Les
     * entrées personnalisées ainsi conservées redeviennent exécutables.
     *
     * @param array<string,mixed> $recipe Recette de la commande.
     * @param string $listValue Liste Jeedom au format valeur|libellé.
     * @return string[]
     */
    public static function commandAllowedValues($recipe, $listValue)
    {
        $allowed = array();
        if (isset($recipe['allowed']) && is_array($recipe['allowed'])) {
            foreach ($recipe['allowed'] as $value) {
                if (is_scalar($value)) {
                    $allowed[] = (string) $value;
                }
            }
        }
        foreach (array_filter(explode(';', (string) $listValue), 'strlen') as $entry) {
            $parts = explode('|', $entry, 2);
            if (count($parts) !== 2 || $parts[0] === '' || strpos($parts[1], '|') !== false) {
                continue;
            }
            if (!in_array($parts[0], $allowed, true)) {
                $allowed[] = $parts[0];
            }
        }
        return $allowed;
    }

    /** Ne regrouper que les deux sélecteurs HVAC équivalents d'un même climatiseur. */
    private static function duplicateClimateMode($eqLogic, $entities)
    {
        if ($eqLogic->getConfiguration('device_type', '') !== 'airconditioner') { return ''; }
        $modes = array();
        foreach ($entities as $entity) {
            $key = (string) ($entity['key'] ?? '');
            if (!preg_match('/^mode_(vs_)?0_modes_/', $key, $match)) { continue; }
            $action = $entity['actions'][0] ?? array();
            if (($action['subtype'] ?? '') !== 'select' || empty($action['options'])) { continue; }
            $role = empty($match[1]) ? 'standard' : 'vendor';
            $values = array_column($action['options'], 'value');
            sort($values, SORT_STRING);
            $modes[$role] = array('key' => $key, 'values' => $values);
        }
        if (!isset($modes['vendor'], $modes['standard'])
            || $modes['vendor']['values'] !== $modes['standard']['values']) { return ''; }
        $preferred = $eqLogic->getCmd('action', self::commandLogicalId('action', $modes['vendor']['key'] . '::set'));
        return is_object($preferred) && !$preferred->getIsVisible() ? '' : $modes['standard']['key'];
    }

    /**
     * Synchronise les commandes Jeedom gérées avec les entités du mappeur.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @param array<int,array<string,mixed>> $entities Entités mappées.
     * @return void
     */
    private static function syncCommands($eqLogic, $entities)
    {
        $nameRegistry = self::commandNameRegistry($eqLogic);
        $duplicateMode = self::duplicateClimateMode($eqLogic, $entities);
        $processedEntityKeys = array();
        $actionBearingEntityKeys = array();
        $desiredActionLogicalIds = array();
        foreach ($entities as $entity) {
            if (!is_array($entity) || empty($entity['key'])) {
                continue;
            }
            $entityKey = (string) $entity['key'];
            $processedEntityKeys[$entityKey] = true;
            if (!empty($entity['actions'])) {
                $actionBearingEntityKeys[$entityKey] = true;
            }
            $logicalId = self::commandLogicalId('info', $entityKey);
            $info = $eqLogic->getCmd('info', $logicalId);
            // Ne pas créer le doublon. S'il existe, conserver ses IDs, états et scénarios.
            $duplicate = $entityKey === $duplicateMode;
            if ($duplicate && !is_object($info)) { continue; }
            if (!is_object($info)) {
                $info = new localthingsCmd();
                $info->setEqLogic_id($eqLogic->getId());
                $info->setLogicalId($logicalId);
                $info->setType('info');
                $info->setIsVisible(1);
                $info->setIsHistorized(0);
            }
            if ($duplicate && !$info->getConfiguration('climateModeReviewed', 0)) {
                if ($info->getName() === $info->getConfiguration('generatedName', '')) { $info->setIsVisible(0); }
                $info->setConfiguration('climateModeReviewed', 1);
            }
            self::releaseCommandName($nameRegistry, $info);
            $generatedInfoName = (string) ($entity['name'] ?? $entityKey);
            $preferredInfoName = self::preserveGeneratedValue(
                (string) $info->getName(),
                $generatedInfoName,
                (string) $info->getConfiguration('generatedName', '')
            );
            $infoName = self::reserveCommandName(
                $nameRegistry,
                $preferredInfoName,
                $logicalId
            );
            $info->setName($infoName);
            $info->setConfiguration('generatedName', $generatedInfoName);
            $subtype = (string) ($entity['subtype'] ?? 'string');
            if (!in_array($subtype, array('binary', 'numeric', 'string'), true)) {
                $subtype = 'string';
            }
            $info->setSubType($subtype);
            $generatedUnit = (string) ($entity['unit'] ?? '');
            $info->setUnite(self::preserveGeneratedUnit(
                (string) $info->getUnite(),
                $generatedUnit,
                (string) $info->getConfiguration('generatedUnit', ''),
                $subtype,
                $entityKey
            ));
            $info->setConfiguration('generatedUnit', $generatedUnit);
            $info->setConfiguration('managedByLocalThings', 1);
            $info->setConfiguration('entityKey', $entityKey);
            $info->setConfiguration('platform', (string) ($entity['platform'] ?? ''));
            $info->setConfiguration('entityCategory', (string) ($entity['category'] ?? ''));
            if (stripos($entityKey, 'cumulativeWater') !== false) {
                $calculation = preg_replace(
                    '/\s+/',
                    '',
                    (string) $info->getConfiguration('calculValueOffset', '')
                );
                if (in_array(strtolower($calculation), array('value/1000', '#value#/1000'), true)) {
                    $info->setConfiguration('calculValueOffset', '');
                }
            }
            $info->save();

            foreach (($entity['actions'] ?? array()) as $action) {
                if (!is_array($action) || empty($action['key'])) {
                    continue;
                }
                $actionIdentity = $entityKey . '::' . (string) $action['key'];
                $actionLogicalId = self::commandLogicalId('action', $actionIdentity);
                $desiredActionLogicalIds[$actionLogicalId] = true;
                $command = $eqLogic->getCmd('action', $actionLogicalId);
                if ($duplicate && !is_object($command)) { continue; }
                if ($duplicate && !$command->getConfiguration('climateModeReviewed', 0)) {
                    $original = (string) $command->getConfiguration('generatedName', '');
                    if (in_array($command->getName(), array($original, $original . ' (2)'), true)
                        && $command->getConfiguration('listValue') === $command->getConfiguration('generatedListValue')) {
                        $command->setIsVisible(0);
                    }
                    $command->setConfiguration('climateModeReviewed', 1);
                }
                if (!is_object($command)) {
                    $command = new localthingsCmd();
                    $command->setEqLogic_id($eqLogic->getId());
                    $command->setLogicalId($actionLogicalId);
                    $command->setType('action');
                    $command->setIsVisible(1);
                }
                self::releaseCommandName($nameRegistry, $command);
                $actionSubtype = (string) ($action['subtype'] ?? 'other');
                if (!in_array($actionSubtype, array('other', 'slider', 'select', 'message', 'color'), true)) {
                    $actionSubtype = 'other';
                }
                $generatedActionName = self::generatedActionName($entityKey, $infoName, $action, $actionSubtype);
                // Le suffixe de collision appartient au nom généré du sélecteur, pas à un renommage utilisateur.
                $fanSelector = preg_match('/^(wind_strength_vs_0_modes|airflow_vs_0_speedLevel)_/', $entityKey)
                    && $eqLogic->getConfiguration('device_type', '') === 'airconditioner';
                $previousName = (string) $command->getConfiguration('generatedName', '');
                if ($fanSelector && $previousName !== '' && $command->getName() === $previousName . ' (2)') {
                    $previousName = $command->getName();
                }
                $preferredActionName = self::preserveGeneratedValue(
                    (string) $command->getName(),
                    $generatedActionName,
                    $previousName
                );
                $command->setName(self::reserveCommandName($nameRegistry, $preferredActionName, $actionLogicalId));
                $command->setConfiguration('generatedName', $generatedActionName);
                $command->setSubType($actionSubtype);
                $command->setValue($info->getId());
                $generatedActionUnit = (string) ($action['unit'] ?? '');
                $command->setUnite(self::preserveGeneratedValue(
                    (string) $command->getUnite(),
                    $generatedActionUnit,
                    (string) $command->getConfiguration('generatedUnit', '')
                ));
                $command->setConfiguration('generatedUnit', $generatedActionUnit);
                $command->setConfiguration('managedByLocalThings', 1);
                $command->setConfiguration('entityKey', (string) ($action['target'] ?? $entityKey));
                $command->setConfiguration('operation', (string) ($action['operation'] ?? 'write'));
                $command->setConfiguration(
                    'fixedValue',
                    json_encode($action['fixed_value'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );
                $command->setConfiguration(
                    'extra',
                    json_encode($action['extra'] ?? array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );
                if ($actionSubtype === 'select') {
                    $values = array();
                    foreach (($action['options'] ?? array()) as $option) {
                        if (is_array($option)) {
                            $optionValue = $option['value'] ?? null;
                            $optionLabel = $option['label'] ?? $optionValue;
                        } else {
                            $optionValue = $option;
                            $optionLabel = $option;
                        }
                        if (!is_scalar($optionValue) || !is_scalar($optionLabel)) {
                            continue;
                        }
                        $optionValue = str_replace(array(';', '|'), '', (string) $optionValue);
                        $optionLabel = str_replace(array(';', '|'), '', (string) $optionLabel);
                        $values[] = $optionValue . '|' . $optionLabel;
                    }
                    $generatedListValue = implode(';', $values);
                    $storedListValue = (string) $command->getConfiguration('listValue', '');
                    $previousGeneratedListValue = (string) $command->getConfiguration('generatedListValue', '');
                    $command->setConfiguration(
                        'listValue',
                        self::mergeListValueOrder(
                            $storedListValue,
                            $generatedListValue,
                            $previousGeneratedListValue,
                            $fanSelector || preg_match('/^mode_(vs_)?0_modes_/', $entityKey)
                        )
                    );
                    $command->setConfiguration('generatedListValue', $generatedListValue);
                } else {
                    $command->setConfiguration('listValue', '');
                    $command->setConfiguration('generatedListValue', '');
                }
                if ($actionSubtype === 'slider') {
                    foreach (array('minValue' => 'min', 'maxValue' => 'max', 'step' => 'step') as $configuration => $source) {
                        $generatedValue = isset($action[$source]) && is_numeric($action[$source])
                            ? (string) $action[$source]
                            : '';
                        $generatedKey = 'generated' . ucfirst($configuration);
                        $command->setConfiguration($configuration, self::preserveGeneratedValue(
                            (string) $command->getConfiguration($configuration, ''),
                            $generatedValue,
                            (string) $command->getConfiguration($generatedKey, '')
                        ));
                        $command->setConfiguration($generatedKey, $generatedValue);
                    }
                } else {
                    $command->setConfiguration('minValue', '');
                    $command->setConfiguration('maxValue', '');
                    $command->setConfiguration('step', '');
                }
                $command->save();
            }
        }

        // Avant la séparation code/libellé, modesName générait même un sélecteur.
        // Ne pas supprimer les IDs installés, mais retirer ces métadonnées de la tuile.
        if ($eqLogic->getConfiguration('device_type', '') === 'airconditioner') {
            foreach (array('info', 'action') as $type) {
                foreach ($eqLogic->getCmd($type) as $cmd) {
                    if ($cmd->getIsVisible() && $cmd->getConfiguration('managedByLocalThings', 0)
                        && preg_match('/^(wind_strength_vs_0_modesName|airflow_vs_0_supportedSpeedLevels)_/',
                            (string) $cmd->getConfiguration('entityKey', ''))) {
                        $cmd->setIsVisible(0);
                        $cmd->save();
                    }
                }
            }
        }
        // Partial reads must preserve existing scenario references. The execute
        // guard also rejects hidden actions when called from a scenario.
        if ($eqLogic->getConfiguration('auth_mode', 'certificate') === LocalThingsDeviceClient::AUTH_READ_ONLY) {
            foreach ($eqLogic->getCmd('action') as $command) {
                if ((int) $command->getConfiguration('managedByLocalThings', 0) === 1) {
                    $command->setIsVisible(0);
                    $command->save();
                }
            }
            return;
        }

        foreach ($eqLogic->getCmd('action') as $command) {
            if ((int) $command->getConfiguration('managedByLocalThings', 0) !== 1) {
                continue;
            }
            $entityKey = (string) $command->getConfiguration('entityKey', '');
            if (self::shouldRemoveManagedAction(
                $entityKey,
                (string) $command->getLogicalId(),
                $processedEntityKeys,
                $actionBearingEntityKeys,
                $desiredActionLogicalIds
            )) {
                $command->remove();
            }
        }

        self::removeDeprecatedGeneratedCommands($eqLogic, $processedEntityKeys);

        // Some firmwares return temporary {"href": ...} stubs in /device/0.
        // Keep previously discovered commands so one partial poll cannot
        // erase a working equipment schema.
    }

    private static function preserveGeneratedValue($current, $generated, $previousGenerated)
    {
        $current = (string) $current;
        $previousGenerated = (string) $previousGenerated;
        if ($current === '' || ($previousGenerated !== '' && $current === $previousGenerated)) {
            return (string) $generated;
        }
        return $current;
    }

    private static function preserveGeneratedUnit($current, $generated, $previousGenerated, $subtype, $entityKey)
    {
        $current = trim((string) $current);
        $generated = (string) $generated;
        $previousGenerated = (string) $previousGenerated;
        if ($generated === '' && $previousGenerated === '' && $subtype === 'string'
            && preg_match('/(?:temperature|spin|essorage)/i', (string) $entityKey)
            && in_array(strtolower($current), array('°c', '°f', 'tr/min', 'rpm'), true)) {
            return '';
        }
        return self::preserveGeneratedValue($current, $generated, $previousGenerated);
    }

    private static function shouldRemoveManagedAction(
        $entityKey,
        $logicalId,
        $processedEntityKeys,
        $actionBearingEntityKeys,
        $desiredActionLogicalIds
    ) {
        return isset($processedEntityKeys[$entityKey])
            && isset($actionBearingEntityKeys[$entityKey])
            && !isset($desiredActionLogicalIds[$logicalId]);
    }

    /**
     * Produit un nom d'action concis à partir de son information cible.
     *
     * @param string $entityKey Clé de l'entité cible.
     * @param string $infoName Nom de l'information.
     * @param array<string,mixed> $action Métadonnées de l'action.
     * @param string $subtype Sous-type Jeedom.
     * @return string
     */
    private static function generatedActionName($entityKey, $infoName, $action, $subtype)
    {
        $actionName = (string) ($action['name'] ?? $action['key'] ?? __('Action', __FILE__));
        if (in_array($subtype, array('select', 'slider'), true)) {
            return $infoName;
        }
        if (strpos((string) $entityKey, 'operational_controls_') === 0) {
            return $actionName;
        }
        $fixedValue = $action['fixed_value'] ?? null;
        if (is_bool($fixedValue)) {
            return ($fixedValue ? __('Activer', __FILE__) : __('Désactiver', __FILE__)) . ' ' . $infoName;
        }
        return $infoName . ' - ' . $actionName;
    }

    /**
     * Supprime les anciennes commandes remplacées par une ressource canonique.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @param array<string,bool> $processedEntityKeys Entités reçues au dernier mapping.
     * @return void
     */
    private static function removeDeprecatedGeneratedCommands($eqLogic, $processedEntityKeys)
    {
        $rules = array(
            array('current' => 'power_0_value_', 'obsolete' => 'power_vs_0_power_'),
            array('current' => 'kidslock_0_value_', 'obsolete' => 'kidslock_vs_0_kidsLock_'),
            array('current' => 'remotectrl_0_value_', 'obsolete' => 'remotectrl_vs_0_remoteControlEnabled_'),
            array('current' => 'washer_cycle_', 'obsolete' => 'course_vs_0_option_Course_'),
            array('current' => 'operational_state_vs_0_state_', 'obsolete' => 'operational_state_0_state_'),
            array('current' => 'operational_state_vs_0_remainingTime_', 'obsolete' => 'operational_state_0_remainingTime_'),
            array('current' => 'operational_state_vs_0_progressPercentage_', 'obsolete' => 'operational_state_0_progressPercentage_'),
        );
        $obsoletePrefixes = array();
        foreach ($rules as $rule) {
            foreach (array_keys($processedEntityKeys) as $entityKey) {
                if (strpos($entityKey, $rule['current']) === 0) {
                    $obsoletePrefixes[] = $rule['obsolete'];
                    break;
                }
            }
        }
        if (count($obsoletePrefixes) === 0) {
            return;
        }
        foreach (array('action', 'info') as $type) {
            foreach ($eqLogic->getCmd($type) as $command) {
                if ((int) $command->getConfiguration('managedByLocalThings', 0) !== 1) {
                    continue;
                }
                $entityKey = (string) $command->getConfiguration('entityKey', '');
                foreach ($obsoletePrefixes as $prefix) {
                    if (strpos($entityKey, $prefix) === 0) {
                        $command->remove();
                        break;
                    }
                }
            }
        }
    }

    /**
     * Publie les nouveaux états via le mécanisme natif de Jeedom.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @param array<string,mixed> $states États indexés par clé d'entité.
     * @param bool $connected État de la communication.
     * @return void
     */
    private static function applyStates($eqLogic, $states, $connected)
    {
        $commands = array();
        foreach ($eqLogic->getCmd('info') as $command) {
            $key = (string) $command->getConfiguration('entityKey', '');
            if ($key !== '') {
                $commands[$key] = $command;
            }
        }
        foreach ((array) $states as $key => $value) {
            if (isset($commands[$key])) {
                if (is_array($value) || is_object($value)) {
                    $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif (is_bool($value)) {
                    $value = $value ? 1 : 0;
                }
                // Laisse le core formater la valeur et n'émettre un évènement
                // que lorsqu'elle a réellement changé.
                $eqLogic->checkAndUpdateCmd($commands[$key], $value, false);
            }
        }
        $eqLogic->checkAndUpdateCmd('connected', $connected ? 1 : 0);
    }

    /**
     * Convertit une valeur de configuration en secondes et la borne.
     *
     * @param mixed $value Intervalle en minutes ou suffixé par `s`.
     * @return int
     */
    public static function pollIntervalSeconds($value = null)
    {
        if ($value === null) {
            $legacy = config::byKey('poll_interval', __CLASS__, 5);
            $value = config::byKey('poll_interval_online', __CLASS__, $legacy);
        }
        $value = strtolower(trim((string) $value));
        if (preg_match('/^(\d+)s$/', $value, $matches) === 1) {
            return max(10, min(86400, (int) $matches[1]));
        }
        return max(1, min(1440, (int) $value)) * 60;
    }

    /**
     * Retourne l'intervalle applicable selon la dernière connectivité connue.
     *
     * @param bool $online Vrai pour la cadence en ligne.
     * @return int Nombre de secondes.
     */
    public static function pollIntervalSecondsForState($online)
    {
        $legacy = config::byKey('poll_interval', __CLASS__, 5);
        $key = $online ? 'poll_interval_online' : 'poll_interval_offline';
        $fallback = $online ? $legacy : 5;
        $value = config::byKey($key, __CLASS__, $fallback);
        if (trim((string) $value) === '') {
            $value = $fallback;
        }
        return self::pollIntervalSeconds($value);
    }

    /**
     * Lit la commande de connexion d'un équipement.
     *
     * @param localthings $eqLogic Équipement concerné.
     * @return bool
     */
    private static function equipmentIsOnline($eqLogic)
    {
        $connected = $eqLogic->getCmd('info', 'connected');
        return is_object($connected) && (int) $connected->execCmd() === 1;
    }

    /**
     * Formate un intervalle de rafraîchissement pour la page Santé.
     *
     * @param int $seconds Durée en secondes.
     * @return string
     */
    private static function pollIntervalLabel($seconds)
    {
        $seconds = max(1, (int) $seconds);
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds % 86400 === 0) {
            return ($seconds / 86400) . ' j';
        }
        if ($seconds % 3600 === 0) {
            return ($seconds / 3600) . ' h';
        }
        return ($seconds / 60) . ' min';
    }

    /**
     * Invalide le cache du niveau de log conservé par le processus démon.
     *
     * Le core Jeedom charge la configuration des logs une seule fois dans la
     * propriété statique privée `log::$config`. Comme le cron de lecture est
     * persistant, ce cache doit être invalidé avant chaque passage pour que le
     * niveau choisi dans Jeedom soit appliqué sans redémarrage manuel.
     *
     * @return bool Vrai lorsque le cache a pu être invalidé.
     */
    private static function reloadLogConfiguration()
    {
        try {
            $property = new ReflectionProperty('log', 'config');
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, null);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(false);
            }
            return true;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Indique si le plugin s'exécute dans le démon PHP.
     *
     * @return bool
     */
    public static function inDaemonMode()
    {
        return self::$daemonDeviceClient instanceof LocalThingsDeviceClient;
    }

    public static function daemonCommand($commandId, array $options)
    {
        return self::daemonIpc(70.0)->request('command', array(
            'cmd_id' => (int) $commandId,
            'options' => $options,
        ), 70000);
    }

    public static function daemonHandle($operation, array $payload)
    {
        $now = time();
        if (is_array(self::$discoveryLease) && (int) (self::$discoveryLease['expires'] ?? 0) <= $now) {
            log::add(__CLASS__, 'warning', '[Daemon] Bail de découverte expiré, reprise des communications');
            self::$discoveryLease = null;
        }
        if ($operation === 'discovery.pause') {
            self::enterDaemonMode()->closeSessions();
            $token = bin2hex(random_bytes(24));
            self::$discoveryLease = array('token' => $token, 'expires' => $now + 900);
            return self::$discoveryLease;
        }
        if ($operation === 'discovery.resume') {
            $token = (string) ($payload['token'] ?? '');
            if (is_array(self::$discoveryLease)
                && !hash_equals((string) self::$discoveryLease['token'], $token)) {
                throw new LocalThingsDaemonRemoteException(
                    __('Bail de découverte invalide', __FILE__), 'INVALID_DISCOVERY_LEASE', false, 'discovery'
                );
            }
            self::$discoveryLease = null;
            return array('resumed' => true);
        }
        if ($operation === 'sessions.close') {
            return array('closed' => self::enterDaemonMode()->closeSessions());
        }
        if (is_array(self::$discoveryLease)) {
            throw new LocalThingsDaemonRemoteException(
                __('Découverte LocalThings en cours', __FILE__), 'DISCOVERY_BUSY', true, 'discovery'
            );
        }
        if ($operation === 'refresh' || $operation === 'test') {
            $eqLogic = self::byId((int) ($payload['eq_id'] ?? 0));
            if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== __CLASS__) {
                throw new LocalThingsDaemonRemoteException(
                    __('Équipement LocalThings introuvable', __FILE__), 'EQUIPMENT_NOT_FOUND', false, 'validation'
                );
            }
            return $operation === 'test' ? $eqLogic->testCommunicationDirect() : $eqLogic->refreshDirect();
        }
        if ($operation === 'command') {
            $command = cmd::byId((int) ($payload['cmd_id'] ?? 0));
            if (!is_object($command) || !($command instanceof localthingsCmd)) {
                throw new LocalThingsDaemonRemoteException(
                    __('Commande LocalThings introuvable', __FILE__), 'COMMAND_NOT_FOUND', false, 'validation'
                );
            }
            try {
                return $command->executeDirect((array) ($payload['options'] ?? array()));
            } catch (LocalThingsCommandRejectedException $exception) {
                throw new LocalThingsDaemonRemoteException(
                    $exception->getMessage(), 'COMMAND_REJECTED', false, 'verification'
                );
            }
        }
        if ($operation === 'poll.now') {
            self::pollDirect();
            return array('polled' => true);
        }
        throw new LocalThingsDaemonRemoteException(
            __('Opération du démon inconnue', __FILE__), 'UNKNOWN_OPERATION', false, 'ipc'
        );
    }

    public static function daemonTick($shouldYield = null)
    {
        if (is_array(self::$discoveryLease)) {
            if ((int) (self::$discoveryLease['expires'] ?? 0) <= time()) {
                self::$discoveryLease = null;
            } else {
                return;
            }
        }
        self::pollDirect($shouldYield);
    }

    /**
     * Évite qu'un unique timeout OwnerPSK transitoire fasse immédiatement passer
     * un équipement jusque-là en ligne à « hors ligne ». Le backoff est armé et
     * le prochain échec consécutif confirme la coupure réelle.
     *
     * @param bool $wasOnline
     * @param int $failureCount Nombre d'échecs consécutifs AVANT cette tentative.
     * @param string $message
     * @return bool
     */
    public static function preserveOnlineOnTransientFailure($wasOnline, $failureCount, $message)
    {
        if (!$wasOnline || (int) $failureCount > 0) {
            return false;
        }
        $message = strtolower((string) $message);
        return strpos($message, 'ownerpsk_connect_timeout') !== false
            || strpos($message, 'ownerpsk_rpc_timeout') !== false
            || strpos($message, 'ownerpsk_read_timeout') !== false;
    }

    public static function pollDirect($shouldYield = null)
    {
        self::reloadLogConfiguration();
        $now = time();
        $refreshedChildren = array();
        foreach (self::byType(__CLASS__, true) as $eqLogic) {
            // Céder uniquement entre deux appareils, jamais au milieu d'une
            // transaction DTLS. Les appareils non lus restent dus au prochain tick.
            if (is_callable($shouldYield) && call_user_func($shouldYield)) { return; }
            // La liste vient du début du passage. Un parent peut avoir déjà relu
            // et enregistré ses zones à une autre adresse pendant ce même tour.
            if (isset($refreshedChildren[$eqLogic->getConfiguration('device_id', '')])) { continue; }
            $online = self::equipmentIsOnline($eqLogic);
            $interval = self::pollIntervalSecondsForState($online);
            $failureCount = (int) $eqLogic->getConfiguration('offline_retry_failures', 0);
            if (!$online) {
                $interval = LocalThingsOfflineBackoff::delaySeconds(
                    $failureCount,
                    $interval
                );
            }
            $lastRefresh = (int) $eqLogic->getConfiguration('last_refresh', 0);
            if ($lastRefresh > 0 && $now - $lastRefresh < $interval) {
                continue;
            }
            try {
                // registerSnapshot() a déjà sauvegardé la configuration canonique.
                // Ne pas réécrire l'ancienne IP ou l'ancien port avec l'objet du poll.
                $snapshot = $eqLogic->refreshDirect();
                foreach ($snapshot['subdevices'] ?? array() as $child) {
                    if (!empty($child['device']['device_id'])) {
                        $refreshedChildren[$child['device']['device_id']] = true;
                    }
                }
                if ($failureCount > 0) {
                    $eqLogic->setConfiguration('offline_retry_failures', 0);
                }
            } catch (Throwable $exception) {
                if (self::isLocalOperationFailure($exception)) {
                    $eqLogic->setConfiguration('last_error', $exception->getMessage());
                    $eqLogic->save(true);
                    log::add(__CLASS__, 'info', $eqLogic->getHumanName() . ' : ' . $exception->getMessage());
                    continue;
                }
                $preserveOnline = self::preserveOnlineOnTransientFailure(
                    $online,
                    $failureCount,
                    $exception->getMessage()
                );
                if (!$preserveOnline) {
                    $eqLogic->checkAndUpdateCmd('connected', 0);
                }
                $eqLogic->setConfiguration('last_error', $exception->getMessage());
                $eqLogic->setConfiguration('last_refresh', time());
                $eqLogic->setConfiguration(
                    'offline_retry_failures',
                    LocalThingsOfflineBackoff::nextFailureCount($failureCount)
                );
                $eqLogic->save(true);
                // Alerter une seule fois au 3e échec consécutif, pas au premier
                // incident rattrapable ni à chaque relevé de la même coupure.
                log::add(__CLASS__, $failureCount === 2 ? 'warning' : 'info',
                    $eqLogic->getHumanName() . ' : ' . $exception->getMessage());
            }
        }
    }

    public static function poll()
    {
        if (self::inDaemonMode()) {
            self::pollDirect();
            return;
        }
        self::daemonIpc(120.0)->request('poll.now', array(), 120000);
    }

    public static function cron()
    {
        if ((int) config::byKey('deamonAutoMode', __CLASS__, 1) !== 1) {
            return;
        }
        if ((self::deamon_info()['state'] ?? 'nok') !== 'ok') {
            self::deamon_start();
        }
    }

    private static function phpCliBinary()
    {
        $candidates = array();
        if (PHP_SAPI === 'cli' && defined('PHP_BINARY')) { $candidates[] = PHP_BINARY; }
        $candidates[] = '/usr/bin/php';
        if (defined('PHP_BINDIR')) { $candidates[] = rtrim(PHP_BINDIR, '/') . '/php'; }
        $candidates[] = '/usr/local/bin/php';
        foreach (array_unique($candidates) as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        throw new RuntimeException(__('Exécutable PHP CLI introuvable', __FILE__));
    }

    public static function deamon_info()
    {
        try {
            // Le démon traite volontairement les échanges DTLS dans une seule
            // boucle. Pendant une lecture longue, une requête `health` attendrait
            // derrière l'opération et Jeedom lancerait à tort un second démon.
            // Le triplet verrou détenu + socket + heartbeat identifie ce cas
            // comme « occupé mais vivant » sans créer de requête en attente.
            $state = self::daemonIpc(2.0)->runtimeStatus(180, self::$_pluginVersion) ? 'ok' : 'nok';
        } catch (Throwable $exception) {
            $state = 'nok';
        }
        $script = self::pluginRoot() . '/resources/daemon.php';
        $launchable = is_file($script) ? 'ok' : 'nok';
        return array(
            'log' => __CLASS__ . '_daemon',
            'state' => $state,
            'launchable' => $launchable,
            'launchable_message' => $launchable === 'ok' ? '' : __('Script du démon PHP introuvable', __FILE__),
        );
    }

    public static function deamon_start()
    {
        if ((self::deamon_info()['state'] ?? 'nok') === 'ok') {
            return true;
        }
        // Un démon vivant avec une version de code différente doit être arrêté
        // avant le lancement, sinon son verrou empêche silencieusement la nouvelle version.
        try {
            if (self::daemonIpc(2.0)->runtimeStatus(180)) {
                if (!self::deamon_stop()) {
                    throw new RuntimeException(__('L’ancien démon LocalThings ne peut pas être arrêté', __FILE__));
                }
            }
        } catch (LocalThingsDaemonUnavailableException $error) {
            // Aucun démon vivant : lancement normal.
        }
        $script = self::pluginRoot() . '/resources/daemon.php';
        if (!is_file($script)) {
            throw new RuntimeException(__('Script du démon PHP introuvable', __FILE__));
        }
        $php = self::phpCliBinary();
        $logPath = log::getPathToLog(__CLASS__ . '_daemon');
        $command = escapeshellarg($php) . ' ' . escapeshellarg($script)
            . ' >> ' . escapeshellarg($logPath) . ' 2>&1 &';
        exec($command, $output, $status);
        if ($status !== 0) {
            throw new RuntimeException(__('Échec du lancement du démon LocalThings', __FILE__));
        }
        $deadline = microtime(true) + 8.0;
        do {
            usleep(100000);
            if ((self::deamon_info()['state'] ?? 'nok') === 'ok') {
                return true;
            }
        } while (microtime(true) < $deadline);
        throw new RuntimeException(__('Le démon LocalThings ne répond pas après son lancement', __FILE__));
    }

    public static function deamon_stop()
    {
        try {
            self::daemonIpc(3.0)->stop();
        } catch (Throwable $exception) {
            // Le démon peut être occupé dans un échange DTLS synchrone.
        }
        $deadline = microtime(true) + 4.0;
        while (microtime(true) < $deadline) {
            // Ici on teste la vie du processus quelle que soit sa version : un
            // heartbeat ancien ne signifie pas encore que le processus a quitté.
            if (!self::daemonIpc(2.0)->runtimeStatus(180)) {
                return true;
            }
            usleep(100000);
        }

        // Une mise à jour ne doit jamais conserver en mémoire les anciennes classes
        // PHP. Réutilise system::kill du core Jeedom, comme les autres démons core,
        // si l'arrêt IPC n'a pas pu être servi parce que le démon était occupé.
        $pid = (int) @file_get_contents(self::daemonRuntimePath() . '/daemon.pid');
        if ($pid > 1 && class_exists('system')) {
            system::kill($pid, false);
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline) {
                if (!self::daemonIpc(2.0)->runtimeStatus(180)) {
                    return true;
                }
                usleep(100000);
            }
        }
        return false;
    }

    /**
     * Construit les contrôles synthétiques affichés par la page Santé.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function health()
    {
        $dependency = self::dependancy_info();
        $transport = self::transportStatus();
        $certificate = self::certificateStatus();
        $equipment = self::byType(__CLASS__);
        $connected = 0;
        $enabled = 0;
        foreach ($equipment as $eqLogic) {
            if (!$eqLogic->getIsEnable()) {
                continue;
            }
            $enabled++;
            $command = $eqLogic->getCmd('info', 'connected');
            if (is_object($command) && (int) $command->execCmd() === 1) {
                $connected++;
            }
        }
        $certificateExpires = !empty($certificate['expires']) ? strtotime($certificate['expires']) : false;
        $certificateOk = !empty($certificate['configured'])
            && ($certificateExpires === false || $certificateExpires > time());
        $certificateResult = $certificateOk ? 'OK' : 'NOK';
        if ($certificateExpires !== false) {
            $certificateResult .= ' (' . date('Y-m-d', $certificateExpires) . ')';
        }
        $pollIntervalOnline = self::pollIntervalSecondsForState(true);
        $pollIntervalOffline = self::pollIntervalSecondsForState(false);
        $daemon = self::deamon_info();
        $daemonRunning = ($daemon['state'] ?? 'nok') === 'ok';
        return array(
            array(
                'test' => __('Transport OpenSSL DTLS', __FILE__),
                'result' => strtoupper($dependency['state'])
                    . (!empty($transport['path']) ? ' - ' . $transport['path'] : ''),
                'advice' => $dependency['state'] === 'ok' ? '' : __('Relancez les dépendances', __FILE__),
                'state' => $dependency['state'] === 'ok',
            ),
            array(
                'test' => __('Fonctions PHP requises', __FILE__),
                'result' => 'OpenSSL : ' . (!empty($transport['openssl_extension']) ? 'OK' : 'NOK')
                    . ' / proc_open : ' . (!empty($transport['proc_open']) ? 'OK' : 'NOK')
                    . ' / exec : ' . (!empty($transport['exec']) ? 'OK' : 'NOK')
                    . ' / cURL : ' . (!empty($transport['curl']) ? 'OK' : 'NOK'),
                'advice' => !empty($transport['openssl_extension'])
                    && !empty($transport['proc_open'])
                    && !empty($transport['exec'])
                    && !empty($transport['curl'])
                    ? ''
                    : __('Activez les extensions et fonctions PHP indiquées', __FILE__),
                'state' => !empty($transport['openssl_extension'])
                    && !empty($transport['proc_open'])
                    && !empty($transport['exec'])
                    && !empty($transport['curl']),
            ),
            array(
                'test' => __('Interpréteur PHP CLI', __FILE__),
                'result' => !empty($transport['php_cli']) ? $transport['php_cli'] : 'NOK',
                'advice' => !empty($transport['php_cli']) ? '' : __('Installez PHP CLI', __FILE__),
                'state' => !empty($transport['php_cli']),
            ),
            array(
                'test' => __('Certificats DTLS', __FILE__),
                'result' => $certificateResult,
                'advice' => $certificateOk ? '' : __('Configurez les certificats dans la page du plugin', __FILE__),
                'state' => $certificateOk,
            ),
            array(
                'test' => __('Appareils connectés', __FILE__),
                'result' => $connected . ' / ' . $enabled,
                'advice' => $enabled > 0 && $connected === 0
                    ? __('Testez la communication depuis la page de l’équipement', __FILE__)
                    : '',
                'state' => $connected > 0 || $enabled === 0,
            ),
            array(
                'test' => __('Rafraîchissement automatique', __FILE__),
                'result' => __('En ligne', __FILE__) . ' : '
                    . self::pollIntervalLabel($pollIntervalOnline)
                    . ' / ' . __('Hors ligne', __FILE__) . ' : '
                    . self::pollIntervalLabel($pollIntervalOffline)
                    . ' - ' . ($daemonRunning ? 'OK' : __('Démon arrêté', __FILE__)),
                'advice' => $daemonRunning ? '' : __('Démarrez le démon du plugin', __FILE__),
                'state' => $daemonRunning,
            ),
        );
    }

    /**
     * Retourne les métadonnées stables réutilisées lors des lectures légères.
     *
     * @return array<string,mixed>
     */
    private function knownDeviceContext()
    {
        return array(
            'device_id' => (string) $this->getConfiguration('device_id', ''),
            'ocf_di' => (string) $this->getConfiguration('ocf_di', ''),
            'parent_device_id' => (string) $this->getConfiguration('parent_device_id', ''),
            'subdevice_uuid' => (string) $this->getConfiguration('subdevice_uuid', ''),
            'serial' => (string) $this->getConfiguration('serial', ''),
            'auth_mode' => (string) $this->getConfiguration('auth_mode', 'certificate'),
            'name' => (string) $this->getName(),
            'manufacturer' => (string) $this->getConfiguration('manufacturer', 'Samsung'),
            'model' => (string) $this->getConfiguration('model', ''),
            'device_type' => (string) $this->getConfiguration('device_type', 'unknown'),
        );
    }

    /**
     * Relit l'appareil et enregistre l'instantané obtenu.
     *
     * @return array<string,mixed>
     */
    public function refresh()
    {
        try {
            if (self::$daemonDeviceClient instanceof LocalThingsDeviceClient) {
                return $this->refreshDirect();
            }
            return self::daemonIpc(45.0)->request('refresh', array(
                'eq_id' => (int) $this->getId(),
                'reason' => 'manual',
            ), 45000);
        } catch (Throwable $exception) {
            $this->recordCommunicationFailure($exception);
            throw $exception;
        }
    }

    public function recordCommunicationFailure($message)
    {
        // Une réponse IPC perdue ou expirée ne prouve rien sur l'appareil :
        // l'écriture peut même avoir été appliquée avant la perte de réponse.
        if ($message instanceof Throwable && self::isLocalOperationFailure($message)) {
            $this->setConfiguration('last_error', $message->getMessage());
            $this->save(true);
            return;
        }
        if ($message instanceof Throwable) { $message = $message->getMessage(); }
        $this->checkAndUpdateCmd('connected', 0);
        $this->setConfiguration('last_error', (string) $message);
        $this->setConfiguration('last_refresh', time());
        $this->setConfiguration(
            'offline_retry_failures',
            LocalThingsOfflineBackoff::nextFailureCount(
                (int) $this->getConfiguration('offline_retry_failures', 0)
            )
        );
        $this->save(true);
    }

    /** Incidents du plugin/démon, distincts d'un échec de communication appareil. */
    private static function isLocalOperationFailure(Throwable $exception)
    {
        return $exception instanceof LocalThingsDaemonUnavailableException
            || $exception instanceof LocalThingsOperationDeadlineExceeded
            || $exception instanceof LocalThingsDiscoveryCancelled
            || ($exception instanceof LocalThingsDaemonRemoteException
                && in_array($exception->phase(), array('ipc', 'discovery', 'validation'), true));
    }

    public function refreshDirect()
    {
        $host = (string) $this->getConfiguration('host');
        $port = (int) $this->getConfiguration('port');
        if ($host === '' || $port === 0) {
            throw new RuntimeException(__('Adresse LocalThings absente', __FILE__));
        }
        $context = $this->knownDeviceContext();
        $inventoryDue = $this->inventoryRefreshDue();
        try {
            $snapshot = $inventoryDue
                ? self::deviceClient()->refreshInventory($host, $port, $context)
                : self::deviceClient()->refresh($host, $port, $context);
        } catch (LocalThingsDiscoveryCancelled $cancel) {
            throw $cancel;
        } catch (Throwable $error) {
            // Un inventaire grow-only en échec ne doit pas marquer l'appareil mort :
            // on retombe d'abord sur le refresh léger (upstream #851).
            if ($inventoryDue) {
                $inventoryDue = false;
                try {
                    $snapshot = self::deviceClient()->refresh($host, $port, $context);
                } catch (LocalThingsDiscoveryCancelled $cancel) {
                    throw $cancel;
                } catch (Throwable $lightError) {
                    $error = $lightError;
                }
            }
            if (!isset($snapshot)) {
                // Bail DHCP changé : tenter de suivre l'appareil par di avant de le
                // marquer mort (upstream #469/#647). Une seule relance sur la nouvelle adresse.
                if (self::isLocalOperationFailure($error)) { throw $error; }
                $snapshot = $this->followDeviceByDi($host, $port);
                if ($snapshot === null) { throw $error; }
            }
        }
        $summary = self::registerSnapshot($snapshot);
        if ($summary['host'] !== $host) {
            log::add(__CLASS__, 'info', sprintf(
                __('[Suivi IP] %1$s : adresse mise à jour par redécouverte di (bail DHCP changé)', __FILE__),
                $this->getHumanName()
            ));
        }
        $this->setConfiguration('offline_retry_failures', 0);
        if ($inventoryDue && isset($summary['id'])) {
            // Persister sur l'objet canonique que registerSnapshot vient de sauver
            // (byDeviceId) : setConfiguration seul ne survit pas au poll suivant,
            // sinon l'inventaire complet repart à chaque cycle au lieu d'une fois par jour.
            $canonical = self::byId($summary['id']);
            if (is_object($canonical)) {
                $canonical->setConfiguration('last_inventory_refresh', time());
                $canonical->save(true);
            }
        }
        return $snapshot;
    }

    /**
     * Décision pure d'inventaire grow-only (upstream #851) : réservé à l'équipement
     * parent, désactivable (intervalle <= 0), et borné par un intervalle en secondes.
     */
    public static function inventoryRefreshDecision($interval, $lastRefresh, $now, $isSubdevice)
    {
        if ($isSubdevice) {
            return false;
        }
        $interval = (int) $interval;
        if ($interval <= 0) {
            return false;
        }
        return ((int) $now - (int) $lastRefresh) >= $interval;
    }

    /** L'inventaire grow-only est-il dû pour cet équipement (parent, intervalle écoulé) ? */
    private function inventoryRefreshDue()
    {
        $isSubdevice = trim((string) $this->getConfiguration('subdevice_uuid', '')) !== '';
        $interval = (int) config::byKey('inventoryRefreshInterval', __CLASS__, 86400);
        $last = (int) $this->getConfiguration('last_inventory_refresh', 0);
        return self::inventoryRefreshDecision($interval, $last, time(), $isSubdevice);
    }

    /** Vérifie une adresse candidate sans modifier l’équipement avant registerSnapshot(). */
    private function followDeviceByDi($currentHost, $currentPort)
    {
        $context = $this->knownDeviceContext();
        $di = trim($context['ocf_di']);
        if ($di === '' || $context['subdevice_uuid'] !== '' || $context['auth_mode'] === 'legacy_token') {
            return null;
        }
        try {
            LocalThingsOperationDeadline::checkpoint();
            $found = (new LocalThingsOcfDiagnostic($currentHost))->discoverHostByDi($di, function ($level, $message) {
                log::add(__CLASS__, 'debug', $message);
            });
            LocalThingsOperationDeadline::checkpoint();
            $host = (string) ($found['ip'] ?? '');
            if ($host === '' || !LocalThingsDiscovery::includesHost($host, self::configuredNetworks())) { return null; }
            $ports = LocalThingsDeviceClient::recoveryPorts($found['ports'] ?? array(), 0);
            $port = in_array($currentPort, $ports, true) ? $currentPort : ($ports[0] ?? $currentPort);
            if ($host === $currentHost && $port === $currentPort) { return null; }
            $context['previous_host'] = $currentHost;
            return self::deviceClient()->readMovedDevice($host, $port, $context);
        } catch (LocalThingsDiscoveryCancelled | LocalThingsOperationDeadlineExceeded $cancel) {
            throw $cancel;
        } catch (Throwable $error) {
            return null;
        }
    }

    /**
     * Teste immédiatement une lecture DTLS sans recréer l'équipement.
     *
     * @return array<string,mixed> Résultat et durée du test.
     */
    public function testCommunication()
    {
        try {
            if (self::$daemonDeviceClient instanceof LocalThingsDeviceClient) {
                return $this->testCommunicationDirect();
            }
            return self::daemonIpc(45.0)->request('test', array(
                'eq_id' => (int) $this->getId(),
            ), 45000);
        } catch (Throwable $exception) {
            $this->checkAndUpdateCmd('connected', 0);
            $this->setConfiguration('last_error', $exception->getMessage());
            $this->save(true);
            log::add(__CLASS__, 'warning', sprintf(__('[Test] Échec de communication avec %1$s : %2$s', __FILE__), $this->getHumanName(), $exception->getMessage()));
            throw $exception;
        }
    }

    public function testCommunicationDirect()
    {
        $host = trim((string) $this->getConfiguration('host'));
        $port = (int) $this->getConfiguration('port');
        if ($host === '' || $port === 0) {
            throw new RuntimeException(__('Adresse LocalThings absente', __FILE__));
        }
        $started = microtime(true);
        $snapshot = self::deviceClient()->refresh($host, $port, $this->knownDeviceContext());
        if (!is_array($snapshot) || empty($snapshot['device'])) {
            throw new RuntimeException(__('Réponse LocalThings invalide', __FILE__));
        }
        $duration = (int) round((microtime(true) - $started) * 1000);
        $lastCommunication = date('Y-m-d H:i:s');
        $this->checkAndUpdateCmd('connected', 1);
        $this->setConfiguration('last_communication', $lastCommunication);
        $this->setConfiguration('last_error', '');
        $this->save(true);
        log::add(__CLASS__, 'info', sprintf( __('[Test] Communication réussie avec %1$s en %2$d ms', __FILE__), $this->getHumanName(), $duration));
        return array(
            'success' => true,
            'duration_ms' => $duration,
            'last_communication' => $lastCommunication,
            'last_error' => '',
            'message' => __('Communication avec l’appareil réussie', __FILE__)
                . ' (' . $duration . ' ms)',
        );
    }

    /**
     * Applique les commandes et états retournés après une écriture réussie.
     *
     * @param mixed $result Résultat du client LocalThings.
     * @return void
     */
    public function applyCommandResult($result)
    {
        if (!is_array($result)) {
            return;
        }
        if (isset($result['entities']) && is_array($result['entities'])) {
            self::syncCommands($this, $result['entities']);
        }
        self::applyStates($this, $result['states'] ?? array(), true);
        $this->setConfiguration('last_communication', date('Y-m-d H:i:s'));
        $this->setConfiguration('last_refresh', time());
        $this->setConfiguration('last_error', '');
        $this->save(true);
    }

    /**
     * Génère le widget personnalisé en organisant les widgets de commandes du
     * core dans des pages compactes selon le type de l'appareil.
     *
     * @param string $_version Version d'affichage Jeedom.
     * @return string HTML du widget.
     */
    public function toHtml($_version = 'dashboard')
    {
        try {
            return $this->renderDeviceWidget($_version);
        } catch (Throwable $error) {
            log::add(__CLASS__, 'error', '[Widget] équipement=' . $this->getId()
                . ' ; ' . get_class($error) . ' : ' . $error->getMessage()
                . ' ; ' . basename($error->getFile()) . ':' . $error->getLine());
            // Une erreur de commande ne doit pas interrompre tous les widgets
            // demandés dans un même appel eqLogic.ajax.php.
            return '<div class="eqLogic-widget" data-eqLogic_id="' . (int) $this->getId() . '">'
                . '<strong>' . htmlspecialchars($this->getName(), ENT_QUOTES, 'UTF-8') . '</strong>'
                . '<p class="text-danger">'
                . htmlspecialchars(__('Affichage indisponible. Consultez le journal localthings.', __FILE__), ENT_QUOTES, 'UTF-8')
                . '</p></div>';
        }
    }

    /** Construit le widget sans effectuer de requête réseau vers l'appareil. */
    private function renderDeviceWidget($_version)
    {
        if ((int) $this->getDisplay('widgetTmpl', 0) !== 1) {
            return parent::toHtml($_version);
        }

        $version = jeedom::versionAlias($_version);
        if (!in_array($version, array('dashboard', 'mobile'), true)) {
            return parent::toHtml($_version);
        }
        $replace = $this->preToHtml($_version);
        if (!is_array($replace)) {
            return $replace;
        }

        $profile = LocalThingsWidget::profile($this->getConfiguration('device_type', 'unknown'));
        $sections = array(
            'status' => array(),
            'settings' => array(),
            'controls' => array(),
            'maintenance' => array(),
            'energy' => array(),
            'details' => array(),
        );
        $statusCandidates = array();
        $actions = array();
        $actionEntityKeys = array();
        $visibleKeys = array();
        foreach ($this->getCmd('action') as $candidate) {
            if ($candidate->getIsVisible()) { $visibleKeys[] = (string) $candidate->getConfiguration('entityKey', ''); }
        }
        $redundantModes = LocalThingsWidget::redundantClimateModes($profile['type'], $visibleKeys);
        $visibleInfoKeys = array();
        foreach ($this->getCmd('info') as $candidate) {
            if ($candidate->getIsVisible()) { $visibleInfoKeys[] = (string) $candidate->getConfiguration('entityKey', ''); }
        }
        $redundantTemperatures = LocalThingsWidget::redundantRefrigeratorTemperatures($profile['type'], $visibleInfoKeys);

        foreach ($this->getCmd('action') as $command) {
            if (!$command->getIsVisible()) {
                continue;
            }
            $entityKey = (string) $command->getConfiguration('entityKey', '');
            if (isset($redundantModes[$entityKey]) || LocalThingsWidget::hideRefrigeratorMode(
                $profile['type'], $entityKey, $command->getConfiguration('listValue', '')
            )) { continue; }
            $group = LocalThingsWidget::group(
                $profile['type'],
                $entityKey,
                $command->getType(),
                $command->getSubType(),
                $command->getConfiguration('entityCategory', ''),
                $command->getName()
            );
            if ($group === 'refresh') {
                continue;
            }
            if ($group === 'hidden') {
                continue;
            }
            if (!isset($sections[$group])) {
                $group = 'controls';
            }
            $actions[] = array('command' => $command, 'group' => $group);
            if ($entityKey !== '') {
                $actionEntityKeys[$entityKey] = true;
            }
        }

        foreach ($this->getCmd('info') as $command) {
            if (!$command->getIsVisible()) {
                continue;
            }
            $entityKey = (string) $command->getConfiguration('entityKey', '');
            if (isset($redundantModes[$entityKey]) || LocalThingsWidget::hideRefrigeratorMode(
                $profile['type'], $entityKey, $command->getConfiguration('listValue', '')
            )) { continue; }
            $group = LocalThingsWidget::group(
                $profile['type'],
                $entityKey,
                $command->getType(),
                $command->getSubType(),
                $command->getConfiguration('entityCategory', ''),
                $command->getName()
            );
            if ($group === 'hidden' || isset($actionEntityKeys[$entityKey])) {
                continue;
            }
            if (!isset($sections[$group])) {
                $group = 'details';
            }
            if (isset($redundantTemperatures[$entityKey])) {
                $sections['details'][] = $command;
                continue;
            }
            if ($group === 'status') {
                $statusCandidates[] = $command;
                continue;
            }
            $sections[$group][] = $command;
        }

        usort($statusCandidates, function ($left, $right) use ($profile) {
            $leftPriority = LocalThingsWidget::statusPriority(
                $profile['type'],
                $left->getConfiguration('entityKey', ''),
                $left->getName()
            );
            $rightPriority = LocalThingsWidget::statusPriority(
                $profile['type'],
                $right->getConfiguration('entityKey', ''),
                $right->getName()
            );
            if ($leftPriority === $rightPriority) {
                return (int) $left->getId() <=> (int) $right->getId();
            }
            return $leftPriority <=> $rightPriority;
        });
        $statusSlots = array();
        foreach ($statusCandidates as $command) {
            $slot = LocalThingsWidget::statusDeduplicationKey(
                $profile['type'],
                $command->getConfiguration('entityKey', ''),
                $command->getName()
            );
            if (
                $slot !== ''
                && count($sections['status']) < LocalThingsWidget::statusLimit($profile['type'])
                && !isset($statusSlots[$slot])
            ) {
                $sections['status'][] = $command;
                $statusSlots[$slot] = true;
            } else {
                $sections['details'][] = $command;
            }
        }

        foreach ($actions as $item) {
            $sections[$item['group']][] = $item['command'];
        }

        $renderedSections = array();
        foreach ($sections as $section => $commands) {
            usort($commands, function ($left, $right) use ($profile, $section) {
                if ($section === 'status') {
                    $leftPriority = LocalThingsWidget::statusPriority(
                        $profile['type'],
                        $left->getConfiguration('entityKey', ''),
                        $left->getName()
                    );
                    $rightPriority = LocalThingsWidget::statusPriority(
                        $profile['type'],
                        $right->getConfiguration('entityKey', ''),
                        $right->getName()
                    );
                } else {
                    $leftPriority = LocalThingsWidget::priority(
                        $profile['type'],
                        $left->getConfiguration('entityKey', ''),
                        $left->getName()
                    );
                    $rightPriority = LocalThingsWidget::priority(
                        $profile['type'],
                        $right->getConfiguration('entityKey', ''),
                        $right->getName()
                    );
                }
                if ($leftPriority === $rightPriority) {
                    return (int) $left->getId() <=> (int) $right->getId();
                }
                return $leftPriority <=> $rightPriority;
            });
            $commands = $this->deduplicateWidgetCommands($commands, $section);
            $renderedSections[$section] = $this->renderWidgetCommands(
                $commands,
                $_version,
                $section,
                $profile['type']
            );
        }

        // preToHtml() fournit déjà l'identifiant de la commande refresh visible.
        $replace['#refresh_display#'] = $replace['#refresh_id#'] === '' ? 'none' : 'inline-block';
        $health = $this->getCmd('info', 'connected');
        $healthValue = is_object($health) ? (int) $health->execCmd() : 0;
        $replace['#health_id#'] = is_object($health) ? (int) $health->getId() : '';
        $replace['#health_display#'] = is_object($health) && $health->getIsVisible() ? 'inline-block' : 'none';
        $replace['#health_online#'] = $healthValue === 1 ? 'true' : 'false';
        $replace['#health_status#'] = htmlspecialchars(
            $healthValue === 1 ? __('En ligne', __FILE__) : __('Hors ligne', __FILE__),
            ENT_QUOTES,
            'UTF-8'
        );
        $replace['#health_icon#'] = $healthValue === 1 ? 'fas fa-link' : 'fas fa-unlink';
        $replace['#health_color#'] = $healthValue === 1 ? '#4caf50' : '#d9534f';
        $replace['#device_type#'] = htmlspecialchars($profile['type'], ENT_QUOTES, 'UTF-8');
        $replace['#settings_title#'] = htmlspecialchars($profile['settings_title'], ENT_QUOTES, 'UTF-8');
        $replace['#status_commands#'] = $renderedSections['status'];
        $replace['#settings_commands#'] = $renderedSections['settings'];
        $replace['#control_commands#'] = $renderedSections['controls'];
        $replace['#maintenance_commands#'] = $renderedSections['maintenance'];
        $replace['#energy_commands#'] = $renderedSections['energy'];
        $replace['#detail_commands#'] = $renderedSections['details'];
        foreach ($renderedSections as $section => $content) {
            $replace['#' . $section . '_display#'] = $content === ''
                ? 'none'
                : ($section === 'status' ? 'flex' : 'block');
        }

        $templateName = 'localthings.device.template';
        $template = getTemplate('core', $version, $templateName, __CLASS__);
        if (!is_string($template) || $template === '') {
            return parent::toHtml($_version);
        }
        $html = template_replace($replace, $template);
        return translate::exec(
            $html,
            'plugins/localthings/core/template/' . $version . '/' . $templateName . '.html'
        );
    }

    /**
     * Rend une collection de commandes et fusionne les paires On/Off.
     *
     * @param cmd[] $commands Commandes à afficher.
     * @param string $version Version de widget Jeedom.
     * @param string $group Page du widget.
     * @param string $deviceType Type d'appareil.
     * @return string
     */
    private function renderWidgetCommands($commands, $version, $group, $deviceType)
    {
        $rendered = '';
        $renderedToggleKeys = array();
        foreach ($commands as $command) {
            $fixedValue = json_decode((string) $command->getConfiguration('fixedValue', 'null'));
            $entityKey = (string) $command->getConfiguration('entityKey', '');
            if ($command->getType() === 'action' && is_bool($fixedValue) && $entityKey !== '') {
                if (isset($renderedToggleKeys[$entityKey])) {
                    continue;
                }
                $toggleCommands = array();
                foreach ($commands as $candidate) {
                    $candidateFixedValue = json_decode((string) $candidate->getConfiguration('fixedValue', 'null'));
                    if (
                        $candidate->getType() === 'action'
                        && is_bool($candidateFixedValue)
                        && (string) $candidate->getConfiguration('entityKey', '') === $entityKey
                    ) {
                        $toggleCommands[] = $candidate;
                    }
                }
                $rendered .= $this->renderWidgetToggleCommands(
                    $toggleCommands,
                    $version,
                    $group,
                    $deviceType
                );
                $renderedToggleKeys[$entityKey] = true;
                continue;
            }
            $rendered .= $this->renderWidgetCommand($command, $version, $group, $deviceType);
        }
        return $rendered;
    }

    /**
     * Conserve une seule information par rôle dans les pages synthétiques.
     *
     * @param cmd[] $commands Commandes candidates.
     * @param string $section Page du widget.
     * @return cmd[]
     */
    private function deduplicateWidgetCommands($commands, $section)
    {
        if (!in_array($section, array('maintenance', 'energy', 'details'), true)) {
            return $commands;
        }
        $seen = array();
        $filtered = array();
        foreach ($commands as $command) {
            $entityKey = (string) $command->getConfiguration('entityKey', '');
            if ($section === 'maintenance') {
                $role = LocalThingsWidget::maintenanceRole($entityKey, $command->getName());
            } elseif ($section === 'energy') {
                $role = LocalThingsWidget::energyRole($entityKey, $command->getName());
            } else {
                $role = LocalThingsWidget::detailRole($entityKey, $command->getName());
            }
            $roleKey = $section === 'details' ? $command->getType() . ':' . $role : $role;
            if ($role !== '' && isset($seen[$roleKey]) && $seen[$roleKey] !== $entityKey) {
                continue;
            }
            if ($role !== '') {
                $seen[$roleKey] = $entityKey;
            }
            $filtered[] = $command;
        }
        return $filtered;
    }

    /**
     * Rend deux actions booléennes sous forme d'un interrupteur unique.
     *
     * @param cmd[] $commands Actions On/Off associées.
     * @param string $version Version de widget Jeedom.
     * @param string $group Page du widget.
     * @param string $deviceType Type d'appareil.
     * @return string
     */
    private function renderWidgetToggleCommands($commands, $version, $group, $deviceType)
    {
        if (count($commands) === 0) {
            return '';
        }
        $onCommand = null;
        $offCommand = null;
        foreach ($commands as $command) {
            $fixedValue = json_decode((string) $command->getConfiguration('fixedValue', 'null'));
            if ($fixedValue === true) {
                $onCommand = $command;
            } elseif ($fixedValue === false) {
                $offCommand = $command;
            }
        }
        if (is_object($onCommand) && is_object($offCommand)) {
            $stateId = (int) $onCommand->getValue();
            $stateCommand = $stateId > 0 ? cmd::byId($stateId) : null;
            $currentValue = is_object($stateCommand) ? $stateCommand->execCmd() : 0;
            $checked = in_array(
                strtolower(trim((string) $currentValue)),
                array('1', 'true', 'on', 'enable', 'enabled', 'yes'),
                true
            );
            $stateLabel = $checked ? __('Activé', __FILE__) : __('Désactivé', __FILE__);
            $html = '<label class="localthings-widget-switch">'
                . '<input type="checkbox" class="localthings-toggle-input" role="switch"'
                . ' data-on-cmd_id="' . (int) $onCommand->getId() . '"'
                . ' data-off-cmd_id="' . (int) $offCommand->getId() . '"'
                . ' data-state-cmd_id="' . $stateId . '"'
                . ' data-on-label="' . htmlspecialchars(__('Activé', __FILE__), ENT_QUOTES, 'UTF-8') . '"'
                . ' data-off-label="' . htmlspecialchars(__('Désactivé', __FILE__), ENT_QUOTES, 'UTF-8') . '"'
                . ' aria-checked="' . ($checked ? 'true' : 'false') . '"'
                . ($checked ? ' checked' : '') . '>'
                . '<span class="localthings-widget-switch-track" aria-hidden="true">'
                . '<span class="localthings-widget-switch-thumb"></span></span>'
                . '<span class="localthings-widget-switch-state">'
                . htmlspecialchars($stateLabel, ENT_QUOTES, 'UTF-8') . '</span></label>';
            return $this->renderWidgetCommandFrame(
                $onCommand,
                $html,
                $group,
                $deviceType,
                'toggle'
            );
        }
        $html = '<div class="localthings-widget-toggle-actions">';
        foreach ($commands as $command) {
            $commandHtml = $command->toHtml($version);
            if (is_string($commandHtml)) {
                $html .= $commandHtml;
            }
        }
        $html .= '</div>';
        return $this->renderWidgetCommandFrame(
            reset($commands),
            $html,
            $group,
            $deviceType,
            'toggle'
        );
    }

    /**
     * Rend le widget natif d'une commande dans son cadre LocalThings.
     *
     * @param cmd $command Commande Jeedom.
     * @param string $version Version de widget Jeedom.
     * @param string $group Page du widget.
     * @param string $deviceType Type d'appareil.
     * @return string
     */
    private function renderWidgetCommand($command, $version, $group, $deviceType)
    {
        $entityKey = (string) $command->getConfiguration('entityKey', '');
        if (
            $group === 'maintenance'
            && $command->getType() === 'info'
            && LocalThingsWidget::maintenanceRole($entityKey, $command->getName()) === 'alarm'
        ) {
            $rawAlarm = $command->execCmd();
            $alarmSummary = (new LocalThingsMapper())->formatAlarmSummary($rawAlarm);
            if ((string) $alarmSummary !== (string) $rawAlarm) {
                // Migre immédiatement les anciennes valeurs JSON sans attendre
                // le prochain rafraîchissement complet de l'appareil.
                $this->checkAndUpdateCmd($command, $alarmSummary, false);
            }
        }
        $html = $command->toHtml($version);
        if (!is_string($html) || $html === '') {
            return '';
        }
        return $this->renderWidgetCommandFrame(
            $command,
            $html,
            $group,
            $deviceType,
            $command->getSubType()
        );
    }

    /**
     * Ajoute la présentation métier autour du HTML natif d'une commande.
     *
     * @param cmd $command Commande Jeedom.
     * @param string $html HTML généré par `cmd::toHtml()`.
     * @param string $group Page du widget.
     * @param string $deviceType Type d'appareil.
     * @param string $subType Sous-type visuel.
     * @return string
     */
    private function renderWidgetCommandFrame($command, $html, $group, $deviceType, $subType)
    {
        $subType = preg_replace('/[^a-z0-9_-]/i', '', (string) $subType);
        $entityKey = (string) $command->getConfiguration('entityKey', '');
        $statusSlot = $group === 'status'
            ? LocalThingsWidget::statusSlot($entityKey, $command->getName(), $deviceType)
            : '';
        $isPercentage = $command->getType() === 'info'
            && $command->getSubType() === 'numeric'
            && LocalThingsWidget::isPercentageUnit($command->getUnite());
        $presentation = LocalThingsWidget::presentation(
            $deviceType,
            $entityKey,
            $command->getType(),
            $group,
            $command->getName()
        );
        $visual = '';
        if ($presentation['asset'] !== '') {
            $visual = '<span class="localthings-widget-command-icon"><img src="plugins/localthings/core/template/img/'
                . htmlspecialchars($presentation['asset'], ENT_QUOTES, 'UTF-8') . '" alt=""></span>';
        } elseif ($presentation['icon'] !== '') {
            $visual = '<span class="localthings-widget-command-icon"><i class="'
                . htmlspecialchars($presentation['icon'], ENT_QUOTES, 'UTF-8') . '"></i></span>';
        }
        $label = $presentation['label'] === ''
            ? ''
            : '<span class="localthings-widget-command-label">'
                . htmlspecialchars($presentation['label'], ENT_QUOTES, 'UTF-8') . '</span>';
        if ($isPercentage && $label === '') {
            $label = '<span class="localthings-widget-command-label">'
                . htmlspecialchars($command->getName(), ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $sliderValue = '';
        if ($command->getType() === 'action' && $subType === 'slider') {
            $stateId = (int) $command->getValue();
            $state = $stateId > 0 ? cmd::byId($stateId) : null;
            $value = is_object($state) ? $state->execCmd() : '';
            $unit = (string) $command->getUnite();
            if ($unit === '' && is_object($state)) { $unit = (string) $state->getUnite(); }
            $sliderValue = '<output class="localthings-slider-value" aria-live="polite" data-state-cmd_id="' . $stateId
                . '" data-step="' . htmlspecialchars((string) $command->getConfiguration('step', ''), ENT_QUOTES, 'UTF-8')
                . '" data-unit="' . htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars(is_numeric($value) ? $value . ($unit !== '' ? ' ' . $unit : '') : '—', ENT_QUOTES, 'UTF-8') . '</output>';
        }
        $percentage = '';
        if ($isPercentage) {
            $percentageValue = LocalThingsWidget::percentageValue($command->execCmd());
            $percentageText = rtrim(rtrim(number_format($percentageValue, 1, '.', ''), '0'), '.');
            $percentage = '<div class="localthings-widget-percentage"'
                . ' data-cmd_id="' . (int) $command->getId() . '"'
                . ' data-value="' . $percentageText . '"'
                . ' role="progressbar" aria-valuemin="0" aria-valuemax="100"'
                . ' aria-valuenow="' . $percentageText . '">'
                . '<span class="localthings-widget-percentage-track" aria-hidden="true">'
                . '<span class="localthings-widget-percentage-value" style="width:'
                . $percentageText . '%"></span></span></div>';
        }
        $visualClass = $visual !== '' || $label !== '' || $percentage !== ''
            ? ' localthings-widget-command-presented'
            : '';
        $maintenanceClass = '';
        if ($group === 'maintenance') {
            $maintenanceRole = LocalThingsWidget::maintenanceRole($entityKey, $command->getName());
            if ($maintenanceRole !== '') {
                $maintenanceClass = ' localthings-widget-maintenance-'
                    . preg_replace('/[^a-z0-9_-]/i', '', $maintenanceRole);
            }
        }
        $commandTypeClass = ' localthings-widget-command-type-'
            . preg_replace('/[^a-z0-9_-]/i', '', (string) $command->getType());
        $statusClass = $statusSlot === '' ? '' : ' localthings-widget-status-' . $statusSlot;
        $statusAttributes = '';
        if ($statusSlot !== '') {
            $statusValue = (string) $command->execCmd();
            $statusAttributes = ' data-status-slot="' . $statusSlot . '"'
                . ' data-status-value="'
                . htmlspecialchars($statusValue, ENT_QUOTES, 'UTF-8') . '"';
            if ($statusSlot === 'state') {
                $statusAttributes .= ' data-operating="'
                    . (LocalThingsWidget::isOperatingState($statusValue) ? 'true' : 'false') . '"';
            }
        }
        return '<div class="localthings-widget-command localthings-widget-command-' . $subType
            . $visualClass . $statusClass . $maintenanceClass . $commandTypeClass
            . '" data-command-group="' . $group . '" data-cmd_id="' . (int) $command->getId() . '"'
            . $statusAttributes . '>'
            . $visual . '<div class="localthings-widget-command-content">'
            . $label . $sliderValue . $html . $percentage . '</div></div>';
    }
}

/**
 * Exécute les actions LocalThings générées depuis les recettes du mappeur.
 */
class localthingsCmd extends cmd
{
    private static function isCycleSettingBlocked($deviceType, $encoding, $machineState)
    {
        $deviceType = strtolower(trim((string) $deviceType));
        $encoding = strtolower(trim((string) $encoding));
        $machineState = strtolower(trim((string) $machineState));
        return in_array($deviceType, array('washer', 'dryer'), true)
            && in_array($machineState, array('active', 'pause'), true)
            && !in_array($encoding, array('fixed', 'bool'), true);
    }

    private static function currentMachineState($eqLogic)
    {
        foreach ((array) $eqLogic->getCmd('info') as $command) {
            if (stripos((string) $command->getConfiguration('entityKey', ''), 'currentMachineState') !== false) {
                return strtolower(trim((string) $command->execCmd()));
            }
        }
        return '';
    }

    private function restoreCurrentActionValue()
    {
        if (!in_array($this->getSubType(), array('select', 'slider'), true)) {
            return;
        }
        $information = $this->getCmdValue();
        if (!is_object($information)) {
            return;
        }
        $value = $information->execCmd();
        event::add('cmd::update', array(
            'cmd_id' => (int) $this->getId(),
            'value' => $value,
            'display_value' => $value,
            'unit' => method_exists($information, 'getUnite') ? (string) $information->getUnite() : '',
        ));
    }

    /**
     * Traduit les options Jeedom, envoie l'écriture puis applique son résultat.
     *
     * @param array<string,mixed> $_options Valeurs transmises par le widget ou le scénario.
     * @return array<string,mixed>|null
     */
    public function execute($_options = array())
    {
        if ($this->getType() !== 'action') {
            return null;
        }
        $eqLogic = $this->getEqLogic();
        if (!is_object($eqLogic)) {
            throw new RuntimeException(__('Équipement LocalThings introuvable', __FILE__));
        }
        if ((string) $this->getConfiguration('operation', '') === 'refresh') {
            return $eqLogic->refresh();
        }
        if (localthings::inDaemonMode()) {
            return $this->executeDirect($_options);
        }
        try {
            return localthings::daemonCommand((int) $this->getId(), (array) $_options);
        } catch (Throwable $exception) {
            $this->restoreCurrentActionValue();
            if (!($exception instanceof LocalThingsDaemonRemoteException)
                || $exception->remoteCode() !== 'COMMAND_REJECTED') {
                $eqLogic->recordCommunicationFailure($exception);
            } else {
                $eqLogic->setConfiguration('last_error', $exception->getMessage());
                $eqLogic->save(true);
            }
            throw $exception;
        }
    }

    public function executeDirect($_options = array())
    {
        if ($this->getType() !== 'action') {
            return null;
        }
        $eqLogic = $this->getEqLogic();
        if (!is_object($eqLogic)) {
            throw new RuntimeException(__('Équipement LocalThings introuvable', __FILE__));
        }
        if ((string) $this->getConfiguration('operation', '') === 'refresh') {
            return $eqLogic->refresh();
        }
        if ($eqLogic->getConfiguration('auth_mode', 'certificate') === LocalThingsDeviceClient::AUTH_READ_ONLY) {
            throw new LocalThingsCommandRejectedException(__('Cet appareil est connecté en lecture seule ; pilotage non validé', __FILE__));
        }
        $connected = $eqLogic->getCmd('info', 'connected');
        if (!is_object($connected) || (int) $connected->execCmd() !== 1) {
            throw new RuntimeException(
                __('L’appareil est hors ligne. Rafraîchissez son état avant d’envoyer une commande.', __FILE__)
            );
        }
        $fixed = json_decode((string) $this->getConfiguration('fixedValue', 'null'), true);
        switch ($this->getSubType()) {
            case 'slider':
                $value = $_options['slider'] ?? null;
                break;
            case 'select':
                $value = $_options['select'] ?? null;
                break;
            case 'message':
                $value = $_options['message'] ?? ($_options['title'] ?? null);
                break;
            case 'color':
                $value = $_options['color'] ?? null;
                break;
            default:
                $value = $fixed;
                break;
        }
        $extra = json_decode((string) $this->getConfiguration('extra', '{}'), true);
        $recipe = is_array($extra) ? ($extra['recipe'] ?? null) : null;
        if (!is_array($recipe)) {
            throw new RuntimeException(__('Recette de commande LocalThings absente', __FILE__));
        }
        // L'équipement est l'autorité du routage, y compris pour les recettes
        // générées par une ancienne version sans namespace de sous-équipement.
        $recipe['subdevice_uuid'] = trim((string) $eqLogic->getConfiguration('subdevice_uuid', ''));
        $recipe['expected_di'] = trim((string) $eqLogic->getConfiguration('ocf_di', ''));
        $recipe['auth_mode'] = (string) $eqLogic->getConfiguration('auth_mode', 'certificate');
        if ($this->getSubType() === 'select') {
            $recipe['allowed'] = localthings::commandAllowedValues(
                $recipe,
                (string) $this->getConfiguration('listValue', '')
            );
        }
        try {
            $machineState = self::currentMachineState($eqLogic);
            if (self::isCycleSettingBlocked(
                $eqLogic->getConfiguration('device_type', 'unknown'),
                $recipe['encoding'] ?? 'same',
                $machineState
            )) {
                throw new LocalThingsCommandRejectedException(
                    __('Réglage impossible : un cycle est en cours', __FILE__)
                );
            }
            $result = localthings::deviceClient()->execute(
                (string) $eqLogic->getConfiguration('host'),
                (int) $eqLogic->getConfiguration('port'),
                $recipe,
                $value,
                (bool) $eqLogic->getConfiguration('bypass_remote_control', 0)
            );
            $eqLogic->applyCommandResult($result);
            return $result;
        } catch (Exception $exception) {
            $this->restoreCurrentActionValue();
            if (!($exception instanceof LocalThingsCommandRejectedException)) {
                $eqLogic->recordCommunicationFailure($exception);
            } else {
                $eqLogic->setConfiguration('last_error', $exception->getMessage());
                $eqLogic->save(true);
            }
            throw $exception;
        }
    }
}
