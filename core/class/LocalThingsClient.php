<?php

require_once __DIR__ . '/LocalThingsTransport.php';
require_once __DIR__ . '/LocalThingsOwnerPsk.php';
require_once __DIR__ . '/LocalThingsOcfDiagnostic.php';
require_once __DIR__ . '/LocalThingsDtlsProbe.php';
require_once __DIR__ . '/LocalThingsOcfOnboardingDiagnostic.php';
require_once __DIR__ . '/LocalThingsLegacyProbe.php';
require_once __DIR__ . '/LocalThingsLegacyClient.php';
require_once __DIR__ . '/LocalThingsLegacyToken.php';
require_once __DIR__ . '/LocalThingsLegacySecret.php';

/**
 * Signale une commande reçue par l'appareil mais refusée ou non appliquée.
 */
class LocalThingsCommandRejectedException extends RuntimeException
{
}

/**
 * Orchestre la découverte, la lecture et l'écriture d'un appareil LocalThings.
 */
class LocalThingsDeviceClient
{
    public const AUTH_READ_ONLY = 'server_certificate_readonly';

    public const PROBE_PORTS = array(49154, 49155, 49152, 49153, 49156, 49157, 49158, 49159, 49160, 5684);

    // Samsung appliances need a short quiet period after a write. Reading the
    // target resource too soon can make the firmware restore its former value.
    private const WRITE_SETTLE_DELAY_US = 4500000;
    // Une découverte en lecture seule peut consacrer 240 s aux ressources,
    // puis lire l'identité. Une attente de 60 s rejetait donc un second accès
    // alors que le premier échange se déroulait encore normalement.
    private const HOST_LOCK_WAIT_SECONDS = 360;

    private $openssl;
    private $certificateStore;
    private $rootCaPath;
    private $mapper;
    private $lockDirectory;
    private $logger;

    /**
     * Sessions DTLS détenues exclusivement par cette instance de client.
     * Le démon conserve une seule instance pendant toute sa durée de vie.
     *
     * @var array<string,array{session:LocalThingsSession,last_used:float,di:string}>
     */
    private $sessionCache = array();

    /**
     * Initialise le client avec ses dépendances réseau et de mapping.
     *
     * @param string $openssl Chemin du binaire OpenSSL.
     * @param LocalThingsCertificateStore $certificateStore Magasin de certificats.
     * @param string $rootCaPath Autorité racine utilisée pour DTLS.
     * @param LocalThingsMapper|null $mapper Mappeur de ressources.
     * @param callable|null $logger Journaliseur facultatif.
     */
    public function __construct(
        $openssl,
        LocalThingsCertificateStore $certificateStore,
        $rootCaPath,
        $mapper = null,
        $logger = null
    ) {
        $this->openssl = (string) $openssl;
        $this->certificateStore = $certificateStore;
        $this->rootCaPath = (string) $rootCaPath;
        $this->mapper = $mapper ?: new LocalThingsMapper();
        $this->logger = is_callable($logger) ? $logger : null;
        $this->lockDirectory = $certificateStore->dataDirectory() . '/locks';
        if (!is_dir($this->lockDirectory)) {
            mkdir($this->lockDirectory, 0700, true);
        }
        @chmod($this->lockDirectory, 0700);
    }

    /**
     * Recherche un service LocalThings sur une adresse IPv4.
     *
     * @param string $host Adresse IPv4 cible.
     * @param int|null $preferredPort Port à essayer en priorité.
     * @param bool $exhaustive Essaie tous les ports connus.
     * @return array<string,mixed> Instantané complet de l'appareil.
     */
    public function probe($host, $preferredPort = null, $exhaustive = false)
    {
        $host = $this->validateHost($host);
        $this->log(
            'info',
            sprintf(__('[Discovery] Analyse de %s', __FILE__), $host)
            . ($exhaustive ? __(' (ports UDP 5684 et 49152-49160)', __FILE__) : '')
        );
        return $this->withHostLock($host, function () use ($host, $preferredPort, $exhaustive) {
            return $this->probeUnlocked($host, $preferredPort, $exhaustive);
        });
    }

    /**
     * Tente la lecture des états métier sur un port DTLS candidat.
     *
     * Essaie d'abord la session authentifiée par certificat, puis bascule
     * en lecture sans certificat client (mode Samsung expérimental) si le
     * serveur répond `unknown_ca`.
     *
     * @param string $host Adresse IPv4 validée.
     * @param int $port Port DTLS à tester.
     * @param float $handshakeTimeout Délai de handshake initial.
     * @param bool $exhaustive Essaie tous les ports connus.
     * @return array<string,mixed> Instantané complet de l'appareil.
     * @throws LocalThingsClientCertificateRejected Si le certificat client est refusé.
     * @throws RuntimeException Si l'état métier n'est pas exploitable.
     */
    protected function probePort($host, $port, $handshakeTimeout, $exhaustive)
    {
        $started = microtime(true);
        LocalThingsDiscovery::checkpoint();
        // Le carrier PSK est un indice, pas un verrou : supporter PSK ne signifie
        // pas être exclusivement PSK. Sans preuve récente et sans clé, on tente
        // quand même le certificat par défaut. La sonde PSK reste un diagnostic,
        // pas un obstacle.
        $certificateVerified = $this->certificateStore->hasRecentCertificateAccess($host, $port);
        if ($this->ownerPskCredential($host) === null && !$certificateVerified) {
            $carrier = LocalThingsOwnerPskTransport::probeCarrier($host, $port, 2.0);
            if (($carrier['carrier'] ?? 'unknown') === 'psk') {
                // Un carrier PSK prouvé ne prouve pas que l'appareil est PSK-only :
                // il peut aussi accepter un certificat client. On le loggue comme
                // indice, mais on tente quand même le certificat par défaut.
                $this->log('info', '[DTLS] Carrier PSK prouvé hôte=' . $host . ' port=' . $port
                    . ' résultat=' . ($carrier['outcome'] ?? '?')
                    . ' ; tentative certificat malgré tout');
            }
        }
        if ($certificateVerified) {
            $this->log('info', '[Discovery] Accès certificat récemment vérifié ; sonde PSK ignorée pour ' . $host . ':' . $port);
        }
        $snapshot = null;
        $attempts = 2;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $snapshot = $this->readSnapshot($host, $port, $exhaustive ? 5.0 : $handshakeTimeout, true);
                break;
            } catch (LocalThingsClientCertificateRejected $error) {
                $this->certificateStore->clearCertificateAccess($host, $port);
                // Le certificat est refusé : c'est définitif, on bascule sur la
                // lecture sans certificat au lieu de retenter le même échec.
                $snapshot = $this->probeReadOnlyFallback($host, $port,
                    function ($level, $message) { $this->log($level, $message); });
                break;
            } catch (Throwable $error) {
                if ($attempt < $attempts && $this->isTransientDtlsFailure($error)) {
                    $this->log('info', '[DTLS] Échec transitoire sur ' . $host . ':' . $port
                        . ' (tentative ' . ($attempt + 1) . '/' . $attempts . ') ; nouvelle tentative');
                    usleep(1000000);
                    continue;
                }
                if ($certificateVerified) {
                    $this->certificateStore->clearCertificateAccess($host, $port);
                }
                throw $error;
            }
        }
        $this->log('info', sprintf(
            __('[Discovery] Appareil trouvé sur %1$s:%2$d en %3$d ms', __FILE__),
            $host, $port, $this->durationMs($started)
        ));
        return $snapshot;
    }

    /**
     * Distingue un échec de transport transitoire d'un refus définitif.
     *
     * @param Throwable $error Erreur de la tentative.
     * @return bool True si une nouvelle tentative peut conclure autrement.
     */
    private function isTransientDtlsFailure(Throwable $error)
    {
        $message = strtolower($error->getMessage());
        // Ne retenter que les échecs de handshake DTLS. Les erreurs CoAP
        // ("Pas de réponse, retransmission") sont gérées en interne et ne
        // doivent pas rallonger la découverte par une nouvelle tentative.
        foreach (array('errno=111', 'ssl_connect', 'write client hello',
            'handshake', 'délai de négociation dtls', 'negociation dtls') as $needle) {
            if (strpos($message, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tente la lecture sans certificat client après un refus `unknown_ca`.
     *
     * @param string $host Adresse IPv4 validée.
     * @param int $port Port DTLS.
     * @param callable $logger Journaliseur.
     * @return array<string,mixed> Instantané en lecture seule, ou lève l'exception.
     */
    private function probeReadOnlyFallback($host, $port, $logger)
    {
        LocalThingsDiscovery::checkpoint(true);
        $transport = new LocalThingsDtlsClient($this->openssl, $host, $port,
            self::sourcePort($host), '', '', '', $this->rootCaPath, null, true);
        $session = new LocalThingsSession($transport);
        $diagnostic = LocalThingsOcfOnboardingDiagnostic::inspect($session, $host, $logger,
            function ($connectedSession) use ($host, $port) {
                return $this->readSnapshot($host, $port, 5.0, true,
                    array('auth_mode' => self::AUTH_READ_ONLY), $connectedSession);
            });
        if (isset($diagnostic['snapshot'])) {
            $this->log('info', '[Discovery] États métier reçus ; création en lecture seule sans réassociation');
            return $diagnostic['snapshot'];
        }
        if (!empty($diagnostic['connected'])) {
            throw new RuntimeException(__('Connexion DTLS sans certificat client réussie, mais aucun état exploitable obtenu ; ', __FILE__)
                . __('équipement non créé. ', __FILE__) . ($diagnostic['access_hint'] ?? __('Consulter les lignes [OCF lecture seule].', __FILE__)));
        }
        throw new RuntimeException(__('Connexion DTLS sans certificat client échouée', __FILE__));
    }

    /**
     * Exécute la détection après acquisition du verrou propre à l'hôte.
     *
     * Lorsque plusieurs ports DTLS répondent sans préférence claire, chaque
     * port candidat est testé individuellement : lecture authentifiée par
     * certificat, puis lecture sans certificat client si le serveur répond
     * `unknown_ca`. Le premier port fournissant des états exploitables est retenu.
     *
     * @param string $host Adresse IPv4 validée.
     * @param int|null $preferredPort Port prioritaire.
     * @param bool $exhaustive Essaie tous les ports connus.
     * @return array<string,mixed> Instantané complet de l'appareil.
     */
    private function probeUnlocked($host, $preferredPort, $exhaustive)
    {
        $logger = function ($level, $message) { $this->log($level, $message); };
        $public = new LocalThingsOcfDiagnostic($host);
        $advertised = $public->discoverPorts($logger);
        $ports = self::buildProbeOrder($advertised, $preferredPort, true);
        $results = LocalThingsDtlsProbe::scan($host, $ports, $this->openssl, 2.0, $this->ownerPskCredential($host) !== null);
        foreach ($results as $port => $result) {
            $this->log('info', '[DTLS probe] port=' . $port . ' ; réponse=' . $result['kind']
                . (isset($result['responder_port']) ? ' ; port source=' . $result['responder_port'] : '')
                . (isset($result['alert']) ? ' ; alerte=' . $result['alert'] : '')
                . ' ; ClientHello initiaux=' . $result['attempts'] . ' ; cookie non renvoyé');
        }
        // Une préférence enregistrée ou un unique endpoint annoncé départage les
        // réponses ; l'ordre d'arrivée des datagrammes ne décide jamais du port.
        $selectionPreference = $preferredPort;
        if ($selectionPreference === null && count($advertised) === 1) {
            $selectionPreference = $advertised[0];
        }
        return $this->probeCandidates($host, $results, $selectionPreference, $exhaustive);
    }

    /** Détection seule, appelée sous le verrou d'hôte par le comparateur. */
    public function certificateDiagnosticPort($host, $preferredPort = null, $psk = false)
    {
        $host = $this->validateHost($host);
        $public = new LocalThingsOcfDiagnostic($host);
        $advertised = $public->discoverPorts(function ($level, $message) { $this->log($level, $message); });
        $results = LocalThingsDtlsProbe::scan($host,
            self::buildProbeOrder($advertised, $preferredPort, true), $this->openssl, 2.0, $psk);
        return LocalThingsDtlsProbe::select($results, $preferredPort ?: (count($advertised) === 1 ? $advertised[0] : null));
    }

    /** Read-only research: state inspection and PSK first-flight evidence, never OTM. */
    public function ownerPskDiagnostic($host)
    {
        $host = $this->validateHost($host);
        return $this->withHostLockFor($host, function () use ($host) {
            $port = $this->certificateDiagnosticPort($host, null, true);
            $carrier = LocalThingsOwnerPskTransport::probeCarrier($host, $port, 3.0);
            $installed = $this->ownerPskCredential($host) !== null;
            // Carrier PSK prouvé : aucun handshake certificat, même en lecture seule,
            // car il peut wedger un appareil PSK-only (H4, upstream #504/#852).
            if (($carrier['carrier'] ?? 'unknown') === 'psk') {
                $this->log('info', '[OwnerPSK] port=' . $port . ' ; carrier=psk (' . ($carrier['outcome'] ?? '?')
                    . ') ; clé installée=' . ($installed ? 'oui' : 'non') . ' ; aucun handshake certificat ; aucune écriture OCF');
                return array('port' => $port, 'owned' => null, 'operational' => null, 'oxm' => null,
                    'psk_probe' => 'carrier_psk', 'psk_carrier' => 'psk',
                    'psk_carrier_outcome' => $carrier['outcome'] ?? null,
                    'credential_installed' => $installed, 'association_available' => false,
                    'message' => $installed
                        ? 'Transport PSK détecté ; une clé OwnerPSK est déjà enregistrée pour cet hôte. Aucun propriétaire modifié.'
                        : __('Transport PSK détecté : une clé OwnerPSK permet cet accès, mais le certificat peut aussi fonctionner. Utilisez « Comparer les certificats » pour le vérifier. Aucun propriétaire modifié.', __FILE__));
            }
            $transport = new LocalThingsDtlsClient($this->openssl, $host, $port, self::sourcePort($host),
                '', '', '', $this->rootCaPath, null, true);
            $inspection = LocalThingsOcfOnboardingDiagnostic::inspect(new LocalThingsSession($transport), $host,
                function ($level, $message) { $this->log($level, $message); });
            $doxm = $inspection['security']['/oic/sec/doxm'] ?? array();
            $pstat = $inspection['security']['/oic/sec/pstat'] ?? array();
            $probe = LocalThingsDtlsProbe::scan($host, array($port), $this->openssl, 2.0, true);
            $kind = $probe[$port]['kind'] ?? 'no_response';
            $result = array('port' => $port, 'owned' => $doxm['owned'] ?? null,
                'operational' => $pstat['isop'] ?? null, 'oxm' => $doxm['oxmsel'] ?? null,
                'psk_probe' => $kind, 'psk_carrier' => $carrier['carrier'] ?? 'unknown',
                'psk_carrier_outcome' => $carrier['outcome'] ?? null,
                'credential_installed' => $installed,
                'association_available' => false,
                'message' => 'Autorisation constructeur requise : le parcours d’association Samsung de ce modèle n’est pas disponible dans le plugin. Aucun propriétaire modifié.');
            $this->log('info', '[OwnerPSK] port=' . $port . ' ; sonde PSK=' . $kind
                . ' ; carrier=' . ($carrier['carrier'] ?? 'unknown') . ' (' . ($carrier['outcome'] ?? '?') . ')'
                . ' ; association automatique indisponible ; aucune écriture OCF');
            return $result;
        });
    }

    /** Verify an already provisioned key; publish it only after identity and business reads succeed. */
    public function importOwnerPsk($host, array $credential, $preferredPort = null)
    {
        $host = $this->validateHost($host);
        $credential = LocalThingsOwnerPsk::validate($credential);
        if ($preferredPort === '' || $preferredPort === null || (int) $preferredPort === 0) {
            $preferredPort = null;
        } else {
            $preferredPort = filter_var($preferredPort, FILTER_VALIDATE_INT,
                array('options' => array('min_range' => 1, 'max_range' => 65535)));
            if ($preferredPort === false) {
                throw new InvalidArgumentException(__('Port DTLS OwnerPSK invalide', __FILE__));
            }
        }
        return $this->withHostLockFor($host, function () use ($host, $credential, $preferredPort) {
            // Deux tentatives bornées : un port annoncé périmé (dport mobile après
            // reboot/re-add) ou une association résiduelle ne doit pas survivre au
            // retry. Chaque tentative re-découvre /oic/res et ouvre une association
            // PSK fraîche (port source éphémère). Seuls les timeouts sont rejoués ;
            // un refus d'identité/clé ou l'absence de service échoue immédiatement.
            $attempts = 2;
            $lastError = new RuntimeException(__('Session OwnerPSK fermée', __FILE__));
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                $port = null;
                $session = null;
                try {
                    $port = $this->certificateDiagnosticPort($host, $preferredPort, true);
                    $session = new LocalThingsSession(new LocalThingsOwnerPskTransport($host, $port, $credential));
                    $session->connect(12.0);
                    list($code, $payload) = $session->get('/oic/sec/doxm', 8.0);
                    $doxm = $code === 69 ? LocalThingsCbor::decode($payload) : array();
                    // Liaison d'identité obligatoire : di de l'appareil + état owned.
                    // devowneruuid n'est qu'un indice (upstream #435 décision 4) : un
                    // credential pairwise-peer (Frame/RF23/soundbar) garde Samsung owner.
                    // La clé est prouvée par le handshake PSK + les lectures métier.
                    if (!is_array($doxm) || ($doxm['owned'] ?? false) !== true
                        || ($doxm['deviceuuid'] ?? '') !== $credential['device_uuid']) {
                        throw new RuntimeException(__('Identité de l’appareil OwnerPSK non confirmée', __FILE__));
                    }
                    $credential['profile'] = (($doxm['devowneruuid'] ?? '') === $credential['owner_uuid']) ? 'owner' : 'peer';
                    list($code, $payload) = $session->get('/oic/sec/pstat', 8.0);
                    $pstat = $code === 69 ? LocalThingsCbor::decode($payload) : array();
                    if (!is_array($pstat) || ($pstat['isop'] ?? false) !== true) {
                        throw new RuntimeException(__('Association OwnerPSK non finalisée : appareil non opérationnel', __FILE__));
                    }
                    $resources = $this->readOnlyResources($session, 60.0);
                    $business = $this->mapper->map(array_filter($resources, function ($rep, $href) {
                        return self::isBusinessResource($href, $rep);
                    }, ARRAY_FILTER_USE_BOTH));
                    if (!$business['entities']) { throw new RuntimeException(__('OwnerPSK : aucun état métier lisible, clé non enregistrée', __FILE__)); }
                    (new LocalThingsOwnerPsk($this->certificateStore->dataDirectory()))->saveVerified($host, $credential);
                    $this->log('info', '[OwnerPSK] Identités et lecture métier vérifiées ; clé enregistrée localement');
                    return array('verified' => true, 'port' => $port, 'message' => 'Clé vérifiée et enregistrée. Vous pouvez utiliser Ajouter par IP.');
                } catch (Throwable $error) {
                    $lastError = $error;
                    $this->log('warning', '[OwnerPSK] Échec hôte=' . $host . ' port=' . ($port ?? '?')
                        . ' tentative=' . $attempt . '/' . $attempts . ' : ' . $error->getMessage());
                    $kind = self::connectionFailureKind($error);
                    if ($attempt >= $attempts || !self::isRetryableOwnerPskImportFailure($kind)) {
                        throw $error;
                    }
                    $this->log('info', '[OwnerPSK] Échec transitoire ; re-découverte du port annoncé et nouvelle association à port source frais');
                } finally {
                    if ($session !== null) { $session->close(); }
                }
            }
            throw $lastError;
        });
    }

    private function ownerPskCredential($host)
    {
        if (!$this->certificateStore) { return null; }
        return (new LocalThingsOwnerPsk($this->certificateStore->dataDirectory()))->load($host);
    }

    /** Chaque endpoint prouvé est essayé une seule fois, y compris en cas d'échec du repli. */
    private function probeCandidates($host, $results, $selectionPreference, $exhaustive)
    {
        // Seule la sélection des endpoints peut déclencher le parcours multiport.
        // Une erreur d'authentification ou de lecture n'est pas une ambiguïté.
        $candidatePorts = LocalThingsDtlsProbe::livePorts($results);
        if (!$candidatePorts) {
            // Pas de DTLS : distinguer la famille legacy pré-DTLS (8888 ouvert,
            // bascule dédiée) d'un appareil sans interface locale (cloud-only).
            $legacyOpen = LocalThingsLegacyProbe::tcpPortOpen($host, LocalThingsLegacyProbe::LEGACY_PORT);
            if ($legacyOpen) {
                $this->log('info', '[Discovery] Aucun DTLS mais port legacy 8888 ouvert ; tentative famille pré-DTLS');
                return $this->probeLegacyDevice($host);
            }
            throw new RuntimeException(LocalThingsLegacyProbe::noLocalApiMessage($host));
        }
        try {
            $selected = LocalThingsDtlsProbe::select($results, $selectionPreference);
            $candidatePorts = array_merge(array($selected), array_values(array_diff($candidatePorts, array($selected))));
        } catch (RuntimeException $selectionError) {
            $this->log('info', '[Discovery] Plusieurs endpoints DTLS distincts ; un essai par endpoint');
        }
        $lastError = null;
        foreach ($candidatePorts as $port) {
            $this->log('info', '[Discovery] Service DTLS détecté sur le port ' . $port
                . ' ; authentification et accès aux ressources à vérifier');
            try {
                return $this->probePort($host, $port, 2.0, $exhaustive);
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Exception $error) {
                $lastError = $error;
                if (count($candidatePorts) > 1) {
                    $this->log('info', '[Discovery] Endpoint ' . $port . ' non exploitable : ' . $error->getMessage());
                }
            }
        }
        // Le worker publie une seule erreur finale pour cet hôte.
        throw $lastError;
    }

    /**
     * Bascule legacy pré-DTLS (upstream #168/#257/#887) : aucun DTLS détecté mais
     * port 8888 ouvert. Mint un certificat client, obtient un jeton d'appareil via
     * le callback 8889, lit /devices/0 et traduit vers des ressources OCF-like.
     * Additif : n'altère pas le chemin DTLS des appareils déjà supportés.
     *
     * LIMITE : nécessite TLS 1.0 (OpenSSL récent l'a retiré) ; le refresh périodique
     * des appareils legacy n'est pas encore routé vers ce transport (découverte +
     * lecture initiale seulement). Non validé sur matériel réel.
     *
     * @param string $host Adresse IPv4.
     * @return array<string,mixed> Instantané compatible probeCandidates.
     */
    protected function probeLegacyDevice($host)
    {
        if (!LocalThingsLegacyClient::tls10Available()) {
            throw new RuntimeException(LocalThingsLegacyClient::tls10UnsupportedMessage());
        }
        $certId = 'legacy-' . substr(hash('sha256', (string) $host), 0, 16);
        list($certPem, $keyPem) = $this->legacyClientCert($certId);
        $this->log('info', '[Legacy] ' . $host . ' : obtention du jeton d’appareil via callback 8889');
        $token = LocalThingsLegacyToken::obtain($host, LocalThingsLegacyClient::LEGACY_PORT, $certPem, $keyPem, $this->logger);
        if ($token === null || $token === '') {
            throw new RuntimeException(__('Aucun jeton d’appareil legacy obtenu (appareil endormi ou callback 8889 injoignable). Un jeton peut être importé manuellement.', __FILE__));
        }
        $snapshot = $this->readLegacySnapshot($host, $certPem, $keyPem, $token);
        // N1 : le jeton et le cert_id vont dans le coffre privé (dataPath), pas dans
        // la configuration eqLogic ni l'instantané IPC.
        $this->legacySecretStore()->save($snapshot['device']['device_id'], $token, $certId);
        return $snapshot;
    }

    /**
     * Refresh d'un appareil legacy connu (auth_mode legacy_token) : lecture seule
     * via le pont 8888, sans passer par le chemin DTLS/CoAP (D1 revue P3). Le jeton
     * persisté est réutilisé ; un nouveau jeton n'est demandé que s'il est absent.
     *
     * @param string $host
     * @param array<string,mixed> $knownDevice
     * @return array<string,mixed>
     */
    protected function refreshLegacy($host, $knownDevice)
    {
        if (!LocalThingsLegacyClient::tls10Available()) {
            throw new RuntimeException(LocalThingsLegacyClient::tls10UnsupportedMessage());
        }
        $deviceId = trim((string) ($knownDevice['device_id'] ?? ''));
        $secret = $deviceId !== '' ? $this->legacySecretStore()->load($deviceId) : null;
        // O1 : réutiliser le cert_id de la découverte pour que le même certificat
        // client accompagne le même jeton (évite un 401 si le pont lie les deux).
        $certId = ($secret !== null && $secret['cert_id'] !== '') ? $secret['cert_id'] : $deviceId;
        if ($certId === '') {
            $certId = 'legacy-' . substr(hash('sha256', (string) $host), 0, 16);
        }
        list($certPem, $keyPem) = $this->legacyClientCert($certId);
        $token = ($secret !== null) ? $secret['token'] : '';
        if ($token === '') {
            $token = LocalThingsLegacyToken::obtain($host, LocalThingsLegacyClient::LEGACY_PORT, $certPem, $keyPem, $this->logger);
            if ($token !== null && $token !== '' && $deviceId !== '') {
                $this->legacySecretStore()->save($deviceId, $token, $certId);
            }
        }
        if ($token === null || $token === '') {
            throw new RuntimeException(__('Aucun jeton d’appareil legacy disponible pour le rafraîchissement ; appairage requis.', __FILE__));
        }
        return $this->readLegacySnapshot($host, $certPem, $keyPem, $token, $knownDevice);
    }

    /**
     * Mint (ou réutilise) le certificat client legacy pour un identifiant donné.
     *
     * @param string $certId
     * @return array{0:string,1:string} PEM cert + clé.
     */
    private function legacyClientCert($certId)
    {
        list($certificatePath, $caChainPath, $keyPath) = $this->certificateStore->mintLeafForProfile(
            $certId,
            LocalThingsCertificateStore::PROFILE_AC14K_M
        );
        $certPem = (string) @file_get_contents($certificatePath);
        $keyPem = (string) @file_get_contents($keyPath);
        if ($certPem === '' || $keyPem === '') {
            throw new RuntimeException(__('Certificat client legacy introuvable.', __FILE__));
        }
        return array($certPem, $keyPem);
    }

    /**
     * Coffre privé des jetons legacy (dataPath), même pattern que OwnerPSK.
     *
     * @return LocalThingsLegacySecret
     */
    private function legacySecretStore()
    {
        return new LocalThingsLegacySecret($this->certificateStore->dataDirectory());
    }

    /**
     * Lit un appareil legacy et construit un instantané en LECTURE SEULE : identité
     * stable fondée sur le série/modèle (D3), entités sans action writable (le
     * contrat d'écriture POST legacy n'est pas porté), jeton conservé pour le refresh.
     *
     * @param string $host
     * @param string $certPem
     * @param string $keyPem
     * @param string $token
     * @param array<string,mixed> $knownDevice
     * @return array<string,mixed>
     */
    private function readLegacySnapshot($host, $certPem, $keyPem, $token, $knownDevice = array())
    {
        $client = new LocalThingsLegacyClient($host, LocalThingsLegacyClient::LEGACY_PORT, $certPem, $keyPem, $token, $this->logger);
        $resources = $client->readDevice(0);
        $information = isset($resources['/information/vs/0']) ? $resources['/information/vs/0'] : array();
        $model = trim((string) ($information['x.com.samsung.da.modelNum'] ?? ''));
        $serial = trim((string) ($information['x.com.samsung.da.serialNum'] ?? ''));
        $deviceId = trim((string) ($knownDevice['device_id'] ?? ''));
        if ($deviceId === '') {
            $deviceId = LocalThingsLegacyClient::stableDeviceId($serial, $model, $host);
        }
        $deviceType = $this->mapper->deviceType($resources, array('model' => $model));
        $mapped = $this->mapper->map($resources);
        $entities = LocalThingsLegacyClient::readOnlyEntities($mapped['entities']);
        $this->log('info', '[Legacy] ' . $host . ' : appareil lu (lecture seule), type=' . $deviceType
            . ', ressources=' . count($resources) . ', entités=' . count($entities));
        return array(
            'device' => array(
                'device_id' => $deviceId,
                'ocf_di' => '',
                'di_verified' => false,
                'host' => $host,
                'port' => LocalThingsLegacyClient::LEGACY_PORT,
                'auth_mode' => 'legacy_token',
                'serial' => $serial,
                'name' => $model !== '' ? $model : __('Appareil legacy', __FILE__),
                'manufacturer' => 'Samsung',
                'model' => $model,
                'device_type' => $deviceType,
                'connected' => true,
                'last_update' => time(),
                'last_error' => '',
                'parent_device_id' => '',
                'subdevice_uuid' => '',
            ),
            'entities' => $entities,
            'states' => $mapped['states'],
            'resources' => $resources,
            'subdevices' => array(),
        );
    }

    /**
     * Relit l'état complet d'un appareil connu.
     *
     * @param string $host Adresse IPv4 cible.
     * @param int $port Port DTLS.
     * @param array<string,mixed> $knownDevice Métadonnées déjà enregistrées dans Jeedom.
     * @return array<string,mixed> Instantané courant.
     */
    public function refresh($host, $port, $knownDevice = array())
    {
        $host = $this->validateHost($host);
        if (($knownDevice['auth_mode'] ?? '') === 'legacy_token') {
            return $this->withHostLock($host, function () use ($host, $knownDevice) {
                return $this->refreshLegacy($host, $knownDevice);
            });
        }
        return $this->withHostLock($host, function () use ($host, $port, $knownDevice) {
            $readOnly = ($knownDevice['auth_mode'] ?? '') === self::AUTH_READ_ONLY;
            $key = $this->sessionCacheKey($host, (int) $port, $readOnly);
            $usedCachedSession = $this->cachedSession($key) !== null;
            try {
                return $this->readSnapshot($host, (int) $port, 12.0, false, $knownDevice);
            } catch (LocalThingsDiscoveryCancelled | LocalThingsOperationDeadlineExceeded $stop) {
                throw $stop;
            } catch (Throwable $error) {
                if (!$usedCachedSession) {
                    return $this->recoverRefreshEndpoint($host, (int) $port, $knownDevice, $error);
                }
                $this->log('info', '[Session] ' . $host . ':' . (int) $port
                    . ' session maintenue invalide ; nouvelle négociation unique');
                try {
                    return $this->readSnapshot($host, (int) $port, 12.0, false, $knownDevice);
                } catch (LocalThingsDiscoveryCancelled | LocalThingsOperationDeadlineExceeded $stop) {
                    throw $stop;
                } catch (Throwable $retryError) {
                    $this->logReconnectDiagnostic($host, (int) $port, $error, $retryError);
                    return $this->recoverRefreshEndpoint($host, (int) $port, $knownDevice, $error);
                }
            }
        });
    }

    /**
     * Rafraîchit l'inventaire complet (identité + ressources + sous-équipements) afin
     * de matérialiser en grow-only les ressources/sous-équipements apparus en cours de
     * route (upstream #851). Budget borné ; l'appelant retombe sur un refresh léger en
     * cas d'échec. Les personnalisations sont préservées par syncCommands/registerSnapshot.
     */
    public function refreshInventory($host, $port, $knownDevice = array())
    {
        $host = $this->validateHost($host);
        if (($knownDevice['auth_mode'] ?? '') === 'legacy_token') {
            return $this->withHostLock($host, function () use ($host, $knownDevice) {
                return $this->refreshLegacy($host, $knownDevice);
            });
        }
        return $this->withHostLock($host, function () use ($host, $port, $knownDevice) {
            return $this->readSnapshot($host, (int) $port, 12.0, true, $knownDevice, null, 45.0, false);
        });
    }

    /** Une annonce multicast est un indice : vérifier le parent sur sa nouvelle adresse avant sauvegarde. */
    public function readMovedDevice($host, $port, array $knownDevice)
    {
        $host = $this->validateHost($host);
        $di = trim((string) ($knownDevice['ocf_di'] ?? ''));
        $mode = $knownDevice['auth_mode'] ?? 'certificate';
        if (self::normalizeIdentifier($di) === '' || !empty($knownDevice['subdevice_uuid'])
            || !in_array($mode, array('certificate', 'owner_psk', self::AUTH_READ_ONLY), true)) {
            return null;
        }
        $previous = $mode === 'owner_psk' ? $this->validateHost($knownDevice['previous_host'] ?? $host) : $host;
        $verify = function () use ($host, $port, $knownDevice, $di, $mode, $previous) {
            LocalThingsOperationDeadline::checkpoint();
            $readOnly = $mode === self::AUTH_READ_ONLY;
            $move = false;
            if ($mode === 'owner_psk') {
                // Exclusivement l'association locale de ce module. Le transport vérifie
                // son UUID avant d'autoriser la lecture. Pas d'essai par certificat.
                $store = new LocalThingsOwnerPsk($this->certificateStore->dataDirectory());
                $credential = $store->load($host);
                if ($credential === null && $previous !== $host) {
                    $credential = $store->load($previous);
                    $move = true;
                }
                if (($credential['device_uuid'] ?? '') !== $di) { return null; }
                $session = $this->createOwnerPskSession($host, (int) $port, $credential);
            } else {
                if ($this->sessionAuthMode($host, $readOnly) !== $mode) { return null; }
                $session = $this->createSession($host, (int) $port, $readOnly);
            }
            try {
                $snapshot = $this->readSnapshot($host, (int) $port, 5.0, true, $knownDevice, $session, 15.0, true, $mode);
                LocalThingsOperationDeadline::checkpoint();
                LocalThingsDiscovery::checkpoint(true);
                if ($move && !$store->moveVerified($previous, $host, $credential)) { return null; }
                return $snapshot;
            } finally {
                $session->close();
            }
        };
        if ($previous === $host) { return $this->withHostLock($host, $verify); }
        // Même ordre pour deux changements de bail simultanés, même dans le sens inverse.
        $hosts = array($previous, $host);
        sort($hosts, SORT_STRING);
        return $this->withHostLock($hosts[0], function () use ($hosts, $verify) {
            return $this->withHostLock($hosts[1], $verify);
        });
    }

    /** Retrouve un endpoint annoncé publiquement après l'échec du port mémorisé. */
    private function recoverRefreshEndpoint($host, $stalePort, $knownDevice, Throwable $initialError)
    {
        $logger = function ($level, $message) { $this->log($level, $message); };
        $expectedDi = trim((string) ($knownDevice['ocf_di'] ?? ''));
        $advertised = array();
        // Deux piles OCF peuvent partager l'IP (upstream #540) : préférer la
        // découverte multicast sélectionnée par di quand l'identité est connue.
        if ($expectedDi !== '') {
            try {
                $advertised = (new LocalThingsOcfDiagnostic($host))->discoverPortsForIdentity($expectedDi, $logger);
            } catch (LocalThingsDiscoveryCancelled $cancel) {
                throw $cancel;
            } catch (Throwable $multicastError) {
                $advertised = array();
            }
        }
        if (!$advertised) {
            try {
                $advertised = (new LocalThingsOcfDiagnostic($host))->discoverPorts($logger);
            } catch (LocalThingsDiscoveryCancelled $cancel) {
                throw $cancel;
            } catch (Throwable $discoveryError) {
                $this->log('info', '[Reconnect] Redécouverte publique impossible : ' . $discoveryError->getMessage());
                return $this->recoverOwnerPskEndpoint($host, $stalePort, $knownDevice, $initialError);
            }
        }
        $ports = self::recoveryPorts($advertised, $stalePort);
        if (!$ports) {
            $this->log('info', '[Reconnect] Aucun nouveau port DTLS annoncé pour ' . $host);
            return $this->recoverOwnerPskEndpoint($host, $stalePort, $knownDevice, $initialError);
        }
        foreach ($ports as $port) {
            $this->log('info', '[Reconnect] Port DTLS redécouvert pour ' . $host . ' : '
                . (int) $stalePort . ' -> ' . $port);
            try {
                $snapshot = $this->readSnapshot($host, $port, 12.0, true, $knownDevice, null, 30.0, true);
                $isSubdevice = trim((string) ($knownDevice['subdevice_uuid'] ?? '')) !== '';
                if (!self::recoveryIdentityAccepted($snapshot['device'] ?? array(), $expectedDi, $isSubdevice)) {
                    $this->log('info', '[Reconnect] Endpoint ' . $host . ':' . $port
                        . ' : identité di non vérifiée ou différente de l’appareil connu ; ignoré (pile OCF co-localisée)');
                    continue;
                }
                return $snapshot;
            } catch (Throwable $recoveryError) {
                $this->log('info', '[Reconnect] Endpoint annoncé ' . $host . ':' . $port
                    . ' non exploitable : ' . self::connectionFailureKind($recoveryError));
            }
        }
        throw $initialError;
    }

    /** Dernier recours en lecture seule : un service PSK peut répondre sur un port non annoncé. */
    private function recoverOwnerPskEndpoint($host, $stalePort, $knownDevice, Throwable $initialError)
    {
        // Ne change ni les certificats, ni les refus d'authentification, ni les
        // erreurs métier. Une clé existante reste l'unique moyen de s'authentifier.
        if (($knownDevice['auth_mode'] ?? '') !== 'owner_psk'
            || !in_array(self::connectionFailureKind($initialError), array('dtls_handshake_timeout', 'udp_refused', 'dtls_refused'), true)
            || $this->ownerPskCredential($host) === null) {
            throw $initialError;
        }
        try {
            LocalThingsOperationDeadline::checkpoint();
            // Une seule sonde sans cookie sur le point d'entrée ; jamais de scan
            // de plage, de credential jetable ou de négociation par certificat.
            $ports = self::recoveryPorts(LocalThingsDtlsProbe::livePorts(
                $this->scanDtlsDiagnostic($host, 5684)
            ), $stalePort);
            LocalThingsOperationDeadline::checkpoint();
        } catch (LocalThingsDiscoveryCancelled $cancel) {
            throw $cancel;
        } catch (LocalThingsOperationDeadlineExceeded $deadline) {
            throw $deadline;
        } catch (Throwable $probeError) {
            $this->log('info', '[Reconnect] Sonde DTLS OwnerPSK non concluante pour ' . $host);
            throw $initialError;
        }
        if (count($ports) !== 1) {
            throw $initialError;
        }
        $port = $ports[0];
        $this->log('info', '[Reconnect] Candidat DTLS OwnerPSK détecté pour ' . $host
            . ' via 5684 : ' . (int) $stalePort . ' -> ' . $port . ' ; vérification authentifiée');
        try {
            // La sonde ne prouve aucune autorisation. Le transport vérifie le di
            // avec la clé conservée ; on réutilise ensuite les gardes de lecture.
            $snapshot = $this->readSnapshot($host, $port, 12.0, true, $knownDevice, null, 30.0, true);
            LocalThingsOperationDeadline::checkpoint();
            $isSubdevice = trim((string) ($knownDevice['subdevice_uuid'] ?? '')) !== '';
            if (!self::recoveryIdentityAccepted($snapshot['device'] ?? array(),
                trim((string) ($knownDevice['ocf_di'] ?? '')), $isSubdevice)) {
                throw new RuntimeException('Identité OCF du candidat non confirmée');
            }
            $business = array_filter($snapshot['resources'], function ($rep, $href) {
                return self::isBusinessResource($href, $rep);
            }, ARRAY_FILTER_USE_BOTH);
            if (!$this->mapper->map($business)['entities']) {
                throw new RuntimeException('Aucun état métier lisible sur le candidat');
            }
            LocalThingsOperationDeadline::checkpoint();
            $this->log('info', '[Reconnect] Endpoint OwnerPSK validé pour ' . $host . ':' . $port);
            return $snapshot;
        } catch (Throwable $recoveryError) {
            // readSnapshot peut avoir mis en cache une lecture refusée ensuite
            // par la garde d'identité ou métier : ne pas conserver cette session.
            $key = $this->sessionCacheKey($host, $port, false);
            $session = $this->cachedSession($key);
            $this->dropCachedSession($key);
            if ($session !== null) { $session->close(); }
            if ($recoveryError instanceof LocalThingsDiscoveryCancelled
                || $recoveryError instanceof LocalThingsOperationDeadlineExceeded) {
                throw $recoveryError;
            }
            $this->log('info', '[Reconnect] Candidat OwnerPSK non validé pour ' . $host . ':' . $port
                . ' ; panne=' . self::connectionFailureKind($recoveryError));
            throw $initialError;
        }
    }

    /**
     * Garde d'identité de reconnexion (upstream #540/#447). Un port retrouvé n'est
     * acceptable que si /oic/d a réellement été relu (di_verified) et correspond au
     * di connu. La valeur de repli knownDevice.ocf_di ne prouve rien : sans lecture
     * fraîche, on rejette. Les sous-équipements partagent l'identité du parent déjà
     * vérifiée ; la garde ne s'applique pas à eux.
     */
    private static function recoveryIdentityAccepted(array $device, $expectedDi, $isSubdevice)
    {
        $expectedDi = trim((string) $expectedDi);
        if ($expectedDi === '' || $isSubdevice) {
            return true;
        }
        if (empty($device['di_verified'])) {
            return false;
        }
        return trim((string) ($device['ocf_di'] ?? '')) === $expectedDi;
    }

    /**
     * Exécute une recette d'écriture sous verrou réseau.
     *
     * @param string $host Adresse IPv4 cible.
     * @param int $port Port DTLS.
     * @param array<string,mixed> $recipe Recette produite par le mappeur.
     * @param mixed $value Valeur demandée par Jeedom.
     * @param bool $bypassRemoteControl Ignore le contrôle Smart Control.
     * @return array<string,mixed> Résultat et nouveaux états mappés.
     */
    public function execute($host, $port, $recipe, $value, $bypassRemoteControl = false)
    {
        $host = $this->validateHost($host);
        return $this->withHostLock(
            $host,
            function () use ($host, $port, $recipe, $value, $bypassRemoteControl) {
                return $this->executeUnlocked(
                    $host,
                    $port,
                    $recipe,
                    $value,
                    $bypassRemoteControl
                );
            }
        );
    }

    /**
     * Écrit une valeur, la vérifie puis remappe les ressources actualisées.
     *
     * @param string $host Adresse IPv4 validée.
     * @param int $port Port DTLS.
     * @param array<string,mixed> $recipe Recette d'écriture.
     * @param mixed $value Valeur demandée.
     * @param bool $bypassRemoteControl Ignore le verrou Smart Control.
     * @return array<string,mixed>
     * @throws LocalThingsCommandRejectedException Si l'appareil refuse l'action.
     */
    private function executeUnlocked($host, $port, $recipe, $value, $bypassRemoteControl)
    {
        $this->log(
            'info',
            sprintf(__('[Command] Connexion à %1$s:%2$d', __FILE__), $host, (int) $port)
        );
        $authMode = $this->sessionAuthMode($host, false);
        if (($recipe['auth_mode'] ?? '') === 'owner_psk' && $authMode !== 'owner_psk') {
            throw new RuntimeException(__('Identité de l’appareil OwnerPSK non confirmée', __FILE__));
        }
        $sessionKey = $this->sessionCacheKey($host, (int) $port, false);
        $sessionDi = '';
        $session = $this->cachedSession($sessionKey);
        $sessionSource = $session === null ? 'new' : 'cached';
        if ($session === null) {
            $session = $this->createSession($host, (int) $port);
        }
        $this->log('info', '[Session] host=' . $host . ' port=' . (int) $port
            . ' localPort=' . $session->localPort()
            . ' source=' . $sessionSource . ' mode=' . $this->sessionAuthMode($host, false) . ' command=yes');
        $keepAlive = false;
        try {
            if ($session->isConnected()) {
                $this->log('info', '[Session] host=' . $host . ' port=' . (int) $port
                    . ' négociation omise, session maintenue réutilisée pour la commande');
            } else {
                $session->connect(12.0);
            }
            $sessionDi = $this->checkSessionIdentity($session, $sessionKey, $recipe['expected_di'] ?? '');
            $subdeviceUuid = strtolower(trim((string) ($recipe['subdevice_uuid'] ?? '')));
            if ($subdeviceUuid !== ''
                && !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $subdeviceUuid)) {
                throw new InvalidArgumentException(__('UUID de sous-équipement invalide', __FILE__));
            }
            $resources = $subdeviceUuid === ''
                ? $this->readResources($session)
                : $this->readResources($session, array($subdeviceUuid, 'device', '0'));
            $remoteControlEnabled = $this->mapper->remoteControlEnabled($resources);
            $this->log(
                'debug',
                sprintf(
                    __('[Command] Smart Control=%1$s, contournement=%2$s', __FILE__),
                    $remoteControlEnabled ? __('activé', __FILE__) : __('désactivé', __FILE__),
                    $bypassRemoteControl ? __('activé', __FILE__) : __('désactivé', __FILE__)
                )
            );
            if (!$bypassRemoteControl && !$remoteControlEnabled) {
                throw new LocalThingsCommandRejectedException(__('Smart Control est désactivé sur l’appareil', __FILE__));
            }
            $write = $this->mapper->buildWrite($recipe, $value, $resources);
            $href = '/' . implode('/', $write['path']);
            $wirePath = $write['path'];
            if ($subdeviceUuid !== '') {
                array_unshift($wirePath, $subdeviceUuid);
            }
            $wireHref = '/' . implode('/', $wirePath);
            $writeMethod = strtolower((string) ($write['method'] ?? 'post'));
            $this->log(
                'info',
                '[Command] ' . strtoupper($writeMethod) . ' ' . $wireHref
                    . ' body=' . $this->jsonForLog($write['body'])
            );
            $writeResult = $this->writeCommand(
                $session,
                $writeMethod,
                $write['path'],
                $subdeviceUuid,
                $write['body']
            );
            $code = $writeResult['code'];
            $response = $writeResult['response'];
            $wirePath = $writeResult['wire_path'];
            if (($code >> 5) !== 2) {
                throw new LocalThingsCommandRejectedException(sprintf(
                    __('Écriture CoAP refusée (%s)', __FILE__),
                    LocalThingsCoap::formatCode($code)
                ));
            }
            $responseRepresentation = $this->decodeRepresentation($response);
            if ($responseRepresentation !== null) {
                $this->log(
                    'debug',
                    sprintf(
                        __('[Command] Réponse %1$s %2$s', __FILE__),
                        LocalThingsCoap::formatCode($code),
                        $this->jsonForLog($responseRepresentation)
                    )
                );
            }

            // Samsung peut acquitter CoAP tout en refusant la commande métier.
            // Ne pas transformer ce refus en succès si la consigne était déjà
            // présente, ni rejouer l'écriture ou invalider la session DTLS.
            $controlResponse = is_array($responseRepresentation)
                ? ($responseRepresentation['controlResponse'] ?? null) : null;
            if (is_array($controlResponse) && ($controlResponse['result'] ?? null) === false) {
                $errorCode = $controlResponse['errorCode'] ?? null;
                $reason = is_string($errorCode) && preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $errorCode)
                    ? ' (' . $errorCode . ')' : '';
                throw new LocalThingsCommandRejectedException(sprintf(
                    __('Commande refusée par l’appareil sur %1$s : controlResponse.result=false%2$s', __FILE__),
                    $href,
                    $reason
                ));
            }

            $verification = $this->verifyWrite(
                $session,
                $wirePath,
                $write['body']
            );
            if ($verification['matched'] !== true) {
                throw new LocalThingsCommandRejectedException(sprintf(
                    $verification['matched'] === false
                        ? __('Commande acquittée mais non appliquée par l’appareil sur %s', __FILE__)
                        : __('Commande acquittée mais impossible à vérifier sur %s', __FILE__),
                    $href
                ));
            }

            // A program change can update several resources at once (temperature,
            // rinses, drying, remaining time). Refresh the complete snapshot now.
            $resources = $subdeviceUuid === ''
                ? $this->readResources($session)
                : $this->readResources($session, array($subdeviceUuid, 'device', '0'));
            $mapped = $this->mapper->map($resources);
            if ($subdeviceUuid !== '') {
                self::decorateSubdeviceActions($mapped['entities'], $subdeviceUuid);
            }
            $keepAlive = true;
            return array(
                'success' => true,
                'code' => LocalThingsCoap::formatCode($code),
                'response_size' => strlen($response),
                'resources' => $resources,
                'entities' => $mapped['entities'],
                'states' => $mapped['states'],
            );
        } catch (LocalThingsCommandRejectedException $exception) {
            // Un refus métier n'invalide pas la session DTLS établie.
            $keepAlive = $session->isConnected();
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            // Une valeur rejetée avant émission ne doit ni fermer une session
            // valide ni faire passer l'équipement hors ligne.
            $keepAlive = $session->isConnected();
            throw new LocalThingsCommandRejectedException($exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->dropCachedSession($sessionKey);
            throw $exception;
        } finally {
            if ($keepAlive) {
                $this->cacheSession($sessionKey, $session, $sessionDi);
            } else {
                $this->dropCachedSession($sessionKey);
                $session->close();
            }
        }
    }

    /**
     * Relit une ressource après stabilisation pour confirmer l'écriture.
     *
     * @param LocalThingsSession $session Session CoAP active.
     * @param string[] $path Chemin écrit.
     * @param array<string,mixed> $expected Valeurs attendues.
     * @return array{matched:bool|null,representation:array<string,mixed>|null}
     */
    private function verifyWrite(LocalThingsSession $session, $path, $expected)
    {
        $this->log(
            'debug',
            sprintf(
                __('[Command] Stabilisation pendant %s s avant vérification', __FILE__),
                $this->formatDelaySeconds(self::WRITE_SETTLE_DELAY_US)
            )
        );
        LocalThingsOperationDeadline::sleepMicros(self::WRITE_SETTLE_DELAY_US);

        try {
            list($code, $payload) = $session->get($path, 10.0);
            if (($code >> 5) !== 2) {
                $this->log(
                    'warning',
                    sprintf(
                        __('[Command] Vérification GET refusée : %s', __FILE__),
                        LocalThingsCoap::formatCode($code)
                    )
                );
                return array('matched' => null, 'representation' => null);
            }
            $representation = $this->decodeRepresentation($payload);
            if (!is_array($representation)) {
                $this->log(
                    'warning',
                    __('[Command] Réponse de vérification CBOR invalide', __FILE__)
                );
                return array('matched' => null, 'representation' => null);
            }
            $matched = $this->representationContains($representation, $expected);
            $this->log(
                $matched ? 'info' : 'warning',
                sprintf(
                    __('[Command] Vérification /%1$s applied=%2$s expected=%3$s actual=%4$s', __FILE__),
                    implode('/', $path),
                    $matched ? 'yes' : 'no',
                    $this->jsonForLog($expected),
                    $this->jsonForLog($representation)
                )
            );
            if ($matched) {
                return array('matched' => true, 'representation' => $representation);
            }
        } catch (Exception $exception) {
            $this->log(
                'warning',
                __('[Command] Vérification indisponible : ', __FILE__) . $exception->getMessage()
            );
            return array('matched' => null, 'representation' => null);
        }

        $this->log(
            'warning',
            sprintf(
                __('[Command] Écriture non appliquée après stabilisation; expected=%1$s actual=%2$s', __FILE__),
                $this->jsonForLog($expected),
                $this->jsonForLog($representation)
            )
        );
        return array('matched' => false, 'representation' => $representation);
    }

    /**
     * Formate une durée en microsecondes pour les journaux.
     *
     * @param int $microseconds Durée en microsecondes.
     * @return string Durée en secondes sans zéros superflus.
     */
    private function formatDelaySeconds($microseconds)
    {
        return rtrim(rtrim(number_format(((int) $microseconds) / 1000000, 1, '.', ''), '0'), '.');
    }

    /**
     * Décode une représentation CBOR seulement lorsqu'elle est associative.
     *
     * @param string $payload Charge utile CBOR.
     * @return array<string,mixed>|null
     */
    private function decodeRepresentation($payload)
    {
        if (!is_string($payload) || $payload === '') {
            return null;
        }
        try {
            $decoded = LocalThingsCbor::decode($payload);
            return is_array($decoded) ? $decoded : null;
        } catch (Exception $exception) {
            return null;
        }
    }

    /**
     * Vérifie qu'une représentation contient toutes les valeurs attendues.
     *
     * @param mixed $actual Représentation relue.
     * @param mixed $expected Sous-ensemble attendu.
     * @return bool
     */
    private function representationContains($actual, $expected)
    {
        if (!is_array($actual) || !is_array($expected)) {
            return false;
        }
        foreach ($expected as $field => $value) {
            if (!array_key_exists($field, $actual) || !$this->valuesEquivalent($actual[$field], $value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compare récursivement deux valeurs en tolérant les formes du firmware.
     *
     * @param mixed $actual Valeur reçue.
     * @param mixed $expected Valeur attendue.
     * @return bool
     */
    private function valuesEquivalent($actual, $expected)
    {
        if (is_array($expected)) {
            if (!is_array($actual)) {
                return false;
            }
            if ($this->isList($expected)) {
                foreach ($expected as $item) {
                    $found = false;
                    foreach ($actual as $actualItem) {
                        if ($this->valuesEquivalent($actualItem, $item)) {
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        return false;
                    }
                }
                return true;
            }
            return $this->representationContains($actual, $expected);
        }
        if (is_bool($actual) || is_bool($expected)) {
            return filter_var($actual, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                === filter_var($expected, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        if (is_numeric($actual) && is_numeric($expected)) {
            return abs((float) $actual - (float) $expected) < 0.000001;
        }
        return (string) $actual === (string) $expected;
    }

    /**
     * Indique si une valeur est une liste PHP à clés consécutives.
     *
     * @param mixed $value Valeur à tester.
     * @return bool
     */
    private function isList($value)
    {
        if (!is_array($value)) {
            return false;
        }
        if (count($value) === 0) {
            return true;
        }
        return array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * Encode une valeur en JSON compact et sûr pour le journal.
     *
     * @param mixed $value Valeur à encoder.
     * @return string
     */
    private function jsonForLog($value)
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return '[unserializable]';
        }
        return strlen($json) > 480 ? substr($json, 0, 477) . '...' : $json;
    }

    /**
     * Recherche un binaire OpenSSL compatible avec le transport requis.
     *
     * @return string Chemin exécutable, ou chaîne vide.
     */
    public static function findOpenSsl()
    {
        $configured = '';
        if (class_exists('config')) {
            $configured = trim((string) config::byKey('openssl_path', 'localthings', ''));
        }
        foreach (array($configured, '/usr/bin/openssl', '/usr/local/bin/openssl', '/opt/homebrew/bin/openssl') as $candidate) {
            if (
                $candidate !== ''
                && is_executable($candidate)
                && self::supportsDtls($candidate)
            ) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * Vérifie les options DTLS nécessaires sur un binaire OpenSSL.
     *
     * @param string $openssl Chemin de l'exécutable.
     * @return bool
     */
    public static function supportsDtls($openssl)
    {
        if (!is_executable($openssl) || !function_exists('proc_open')) {
            return false;
        }
        $descriptor = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $pipes = array();
        $process = @proc_open(
            array($openssl, 's_client', '-help'),
            $descriptor,
            $pipes,
            null,
            null,
            array('bypass_shell' => true, 'suppress_errors' => true)
        );
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return strpos($output, '-dtls1_2') !== false
            && strpos($output, '-cert_chain') !== false
            && strpos($output, '-bind') !== false;
    }

    /**
     * Clé d'indexation d'une session maintenue.
     *
     * @param string $host
     * @param int $port
     * @param bool $readOnly
     * @return string
     */
    private function sessionAuthMode($host, $readOnly)
    {
        if ($readOnly) {
            return self::AUTH_READ_ONLY;
        }
        return $this->ownerPskCredential($host) !== null ? 'owner_psk' : 'certificate';
    }

    private function sessionCacheKey($host, $port, $readOnly)
    {
        return $host . ':' . (int) $port . ':' . $this->sessionAuthMode($host, $readOnly);
    }

    /**
     * Retourne une session maintenue encore valide, ou `null`.
     *
     * Une entrée dont le processus de transport n'est plus actif est oubliée.
     *
     * @param string $key
     * @return LocalThingsSession|null
     */
    private function cachedSession($key)
    {
        if (!isset($this->sessionCache[$key])) {
            return null;
        }
        $entry = $this->sessionCache[$key];
        $session = $entry['session'];
        if (!$session->isConnected()) {
            unset($this->sessionCache[$key]);
            $session->close();
            return null;
        }
        return $session;
    }

    /** Une IP réattribuée peut répondre normalement. L'identité vaut pour la session, pas pour l'IP. */
    private function checkSessionIdentity(LocalThingsSession $session, $key, $expectedDi)
    {
        $expectedDi = self::normalizeIdentifier($expectedDi);
        if ($expectedDi === '') { return ''; }
        $actual = ($this->sessionCache[$key]['session'] ?? null) === $session
            ? ($this->sessionCache[$key]['di'] ?? '') : '';
        if ($actual === '') {
            $device = $this->getOptional($session, array('oic', 'd'), 4.0);
            $actual = trim((string) ($device['di'] ?? ''));
        }
        if ($actual !== $expectedDi) {
            throw new RuntimeException(__('Identité OCF de l’appareil non confirmée', __FILE__));
        }
        return $actual;
    }

    /** Mémorise une session pour les prochaines requêtes du démon. */
    private function cacheSession($key, LocalThingsSession $session, $di = '')
    {
        $existing = $this->sessionCache[$key]['session'] ?? null;
        if ($existing !== null && $existing !== $session) {
            $existing->close();
        }
        $this->sessionCache[$key] = array(
            'session' => $session,
            'di' => $di !== '' ? $di : ($existing === $session ? ($this->sessionCache[$key]['di'] ?? '') : ''),
            'last_used' => microtime(true),
        );
    }

    /** Oublie une session sans la refermer une seconde fois. */
    private function dropCachedSession($key)
    {
        unset($this->sessionCache[$key]);
    }

    /**
     * Sonde sans état l'endpoint après l'échec d'une renégociation immédiate.
     *
     * La sonde utilise un port source éphémère et n'envoie jamais le cookie
     * retourné par le serveur : elle ne crée donc pas une nouvelle session
     * dans la table DTLS de l'appareil.
     *
     * @param string $host
     * @param int $port
     * @return array<int,array<string,mixed>>
     */
    protected function scanDtlsDiagnostic($host, $port)
    {
        return LocalThingsDtlsProbe::scan(
            $host,
            array((int) $port),
            $this->openssl,
            2.0,
            $this->ownerPskCredential($host) !== null
        );
    }

    /** Journalise un diagnostic corrélé sans masquer l'erreur fonctionnelle initiale. */
    private function logReconnectDiagnostic($host, $port, Throwable $initialError, Throwable $retryError)
    {
        $retryKind = self::connectionFailureKind($retryError);
        try {
            $results = $this->scanDtlsDiagnostic($host, (int) $port);
            $result = $results[(int) $port] ?? array('kind' => 'missing_result', 'attempts' => 0);
            $probeKind = (string) ($result['kind'] ?? 'unknown');
            if (in_array($probeKind, array('hello_verify_request', 'server_hello'), true)) {
                $hypothesis = 'fresh_source_responds_after_fixed_source_failure';
            } elseif ($probeKind === 'alert') {
                $hypothesis = 'dtls_service_rejecting';
            } elseif ($probeKind === 'no_response' && in_array($retryKind, array('udp_refused', 'dtls_refused'), true)) {
                $hypothesis = 'service_or_udp_port_unavailable';
            } elseif ($probeKind === 'no_response') {
                $hypothesis = 'service_silent_or_network_loss';
            } else {
                $hypothesis = 'diagnostic_inconclusive';
            }
            $this->log('info', '[DTLS diagnostic] phase=after_reconnect_failure host=' . $host
                . ' port=' . (int) $port
                . ' initial=' . self::connectionFailureKind($initialError)
                . ' reconnect=' . $retryKind
                . ' fresh_source_probe=' . $probeKind
                . ' attempts=' . (int) ($result['attempts'] ?? 0)
                . (isset($result['local_port']) ? ' probe_local_port=' . (int) $result['local_port'] : '')
                . (isset($result['responder_port']) ? ' responder_port=' . (int) $result['responder_port'] : '')
                . (isset($result['alert']) ? ' alert=' . (int) $result['alert'] : '')
                . ' hypothesis=' . $hypothesis);
        } catch (Throwable $probeError) {
            $this->log('info', '[DTLS diagnostic] phase=after_reconnect_failure host=' . $host
                . ' port=' . (int) $port
                . ' initial=' . self::connectionFailureKind($initialError)
                . ' reconnect=' . $retryKind
                . ' fresh_source_probe=unavailable'
                . ' probe_failure=' . self::connectionFailureKind($probeError)
                . ' hypothesis=diagnostic_inconclusive');
        }
    }

    /** Classe une panne réseau sans exposer les détails privés du transport. */
    private static function connectionFailureKind(Throwable $error)
    {
        $message = strtolower($error->getMessage());
        // Codes du transport OwnerPSK : sans eux, tout timeout PSK tombait en « other »
        // et le diagnostic de reconnexion ne distinguait pas la cause réelle.
        if (strpos($message, 'ownerpsk_connect_timeout') !== false) {
            return 'dtls_handshake_timeout';
        }
        if (strpos($message, 'ownerpsk_rpc_timeout') !== false || strpos($message, 'ownerpsk_read_timeout') !== false) {
            return 'coap_timeout';
        }
        if (strpos($message, 'ownerpsk_connect_auth_failed') !== false) {
            return 'dtls_auth_failed';
        }
        if (strpos($message, 'ownerpsk_connect_transient') !== false
            || strpos($message, 'ownerpsk_connect_failed') !== false) {
            // `connect_failed` is the legacy helper code used by 0.9.0/0.9.1.
            // It represented the same cold-handshake interruption observed on
            // MIM-H04EN, so keep one bounded fresh retry during upgrades.
            return 'dtls_transient';
        }
        if (strpos($message, 'errno=111') !== false || strpos($message, 'connection refused') !== false) {
            return 'udp_refused';
        }
        if (strpos($message, 'connexion dtls refusée') !== false) {
            return 'dtls_refused';
        }
        if (strpos($message, 'délai de réponse coap') !== false) {
            return 'coap_timeout';
        }
        if (strpos($message, 'délai de négociation dtls') !== false) {
            return 'dtls_handshake_timeout';
        }
        if (strpos($message, 'aucune représentation métier') !== false) {
            return 'no_business_representation';
        }
        if (strpos($message, 'refus de lecture coap') !== false) {
            return 'coap_access_denied';
        }
        if ($error instanceof LocalThingsDiscoveryCancelled) {
            return 'cancelled';
        }
        return 'other';
    }

    /** Autorise une seule relance fraîche pour les pannes de transport transitoires. */
    private static function isRetryableOwnerPskImportFailure($kind)
    {
        return in_array($kind, array('dtls_handshake_timeout', 'dtls_transient', 'coap_timeout'), true);
    }

    /** Referme toutes les sessions détenues par ce client. */
    public function closeSessions()
    {
        $closed = 0;
        foreach ($this->sessionCache as $key => $entry) {
            $session = $entry['session'];
            if ($session instanceof LocalThingsSession) {
                $session->close();
                $closed++;
            }
            unset($this->sessionCache[$key]);
        }
        return $closed;
    }

    public function __destruct()
    {
        $this->closeSessions();
    }

    /**
     * Construit l'instantané métier d'un appareil à partir de ses ressources.
     *
     * @param string $host Adresse IPv4 validée.
     * @param int $port Port DTLS.
     * @param float $handshakeTimeout Délai du handshake.
     * @param bool $includeIdentity Lit les ressources OCF d'identité pendant une découverte.
     * @param array<string,mixed> $knownDevice Métadonnées conservées lors d'un rafraîchissement léger.
     * @param LocalThingsSession|null $connectedSession Session déjà établie par l'appelant.
     * @return array<string,mixed>
     */
    private function readSnapshot($host, $port, $handshakeTimeout, $includeIdentity = true, $knownDevice = array(), $connectedSession = null, $resourceBudget = null, $recoveryMode = false, $verifiedTransport = null)
    {
        if ((int) $port < 1 || (int) $port > 65535) {
            throw new InvalidArgumentException(__('Port LocalThings invalide', __FILE__));
        }
        $subdeviceUuid = strtolower(trim((string) ($knownDevice['subdevice_uuid'] ?? '')));
        if ($subdeviceUuid !== ''
            && !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $subdeviceUuid)) {
            throw new InvalidArgumentException(__('UUID de sous-équipement invalide', __FILE__));
        }
        $readOnly = ($knownDevice['auth_mode'] ?? '') === self::AUTH_READ_ONLY;
        // Pendant un déplacement DHCP la session est explicite et non mise en cache ;
        // le magasin ne pointe pas encore vers la nouvelle adresse.
        $authMode = $verifiedTransport ?? $this->sessionAuthMode($host, $readOnly);
        $expectedDi = self::normalizeIdentifier($knownDevice['ocf_di'] ?? '');
        if (($knownDevice['auth_mode'] ?? '') === 'owner_psk' && $authMode !== 'owner_psk') {
            throw new RuntimeException(__('Identité de l’appareil OwnerPSK non confirmée', __FILE__));
        }
        $sessionKey = $host . ':' . (int) $port . ':' . $authMode;
        $sessionDi = '';
        $keepAlive = false;
        if ($connectedSession !== null) {
            $session = $connectedSession;
            $sessionSource = 'reused';
        } else {
            $session = $this->cachedSession($sessionKey);
            if ($session !== null) {
                $sessionSource = 'cached';
            } else {
                $session = $this->createSession($host, (int) $port, $readOnly);
                $sessionSource = 'new';
            }
            $keepAlive = true;
        }
        $this->log($sessionSource === 'new' ? 'info' : 'debug', '[Session] host=' . $host . ' port=' . (int) $port
            . ' localPort=' . $session->localPort()
            . ' source=' . $sessionSource
            . ' mode=' . $authMode);
        $started = microtime(true);
        $stage = 'négociation DTLS';
        try {
            if ($session->isConnected()) {
                $this->log('debug', '[Session] host=' . $host . ' port=' . (int) $port
                    . ' négociation omise, session maintenue réutilisée');
            } else {
            $this->log(
                'debug',
                sprintf(
                    __('[DTLS] Négociation avec %1$s:%2$d, timeout=%3$s s', __FILE__),
                    $host,
                    (int) $port,
                    (string) (float) $handshakeTimeout
                )
            );
            $session->connect($handshakeTimeout);
            $this->log('info', '[Refresh] host=' . $host . ' port=' . (int) $port
                . ' localPort=' . $session->localPort()
                . ' session_duration=' . $this->durationMs($started) . ' ms');
            }
            if (!$includeIdentity && $connectedSession === null && $expectedDi !== '') {
                $sessionDi = $this->checkSessionIdentity($session, $sessionKey, $expectedDi);
            }
            $stage = $subdeviceUuid !== ''
                ? 'lecture du sous-équipement UUID'
                : ($readOnly ? 'lecture des ressources OCF annoncées' : 'lecture CoAP /device/0');
            $individualFallback = false;
            $resourceStart = microtime(true);
            if ($subdeviceUuid !== '') {
                $resources = $this->readResources($session, array($subdeviceUuid, 'device', '0'));
            } elseif ($readOnly) {
                $resources = $this->readOnlyResources($session, $resourceBudget ?? ($includeIdentity ? 240.0 : 25.0));
            } else {
                try {
                    $resources = $this->readResources($session);
                } catch (LocalThingsDiscoveryCancelled $error) {
                    throw $error;
                } catch (Throwable $error) {
                    $failureKind = self::connectionFailureKind($error);
                    if ($sessionSource === 'cached' && $failureKind === 'coap_timeout') {
                        $this->log('info', '[Session] host=' . $host . ' port=' . (int) $port
                            . ' absence de réponse CoAP sur la session maintenue ; repli OCF ignoré');
                        throw $error;
                    }
                    $this->log('info', '[DTLS diagnostic] phase=device_read session_source=' . $sessionSource
                        . ' failure=' . $failureKind
                        . ' next=individual_resources_same_session');
                    $fallbackPhase = '[Refresh]';
                    if ($includeIdentity) {
                        $fallbackPhase = '[Discovery]';
                    }
                    $this->log('info', $fallbackPhase
                        . ' Lecture /device/0 échouée ; lecture authentifiée des ressources individuelles sur la même session');
                    $individualFallback = true;
                    $resources = $this->readOnlyResources($session, $resourceBudget ?? ($includeIdentity ? 240.0 : 25.0), true);
                }
            }
            $this->log($individualFallback ? 'info' : 'debug', '[Refresh] host=' . $host . ' port=' . (int) $port
                . ' stage=' . ($individualFallback ? 'individual_fallback' : 'direct')
                . ' resources=' . count($resources)
                . ' duration=' . $this->durationMs($resourceStart) . ' ms');
            $stage = 'identité et commandes';
            $identity = array();
            if ($includeIdentity && $subdeviceUuid === '') {
                usleep(200000);
                $identity = $this->readIdentity($session, $recoveryMode ? 4.0 : 10.0);
                $sessionDi = trim((string) ($identity['raw']['/oic/d']['di'] ?? ''));
                if ($expectedDi !== '' && $sessionDi !== $expectedDi) {
                    throw new RuntimeException(__('Identité OCF de l’appareil non confirmée', __FILE__));
                }
            }
            $information = $resources['/information/vs/0'] ?? array();
            $serial = self::normalizeIdentifier(
                $information['x.com.samsung.da.serialNum'] ?? ''
            );
            if ($serial === '') {
                $serial = self::normalizeIdentifier($knownDevice['serial'] ?? '');
            }
            $ocfDeviceId = self::normalizeIdentifier($identity['device_id'] ?? '');
            $knownDeviceId = self::normalizeIdentifier($knownDevice['device_id'] ?? '');
            if ($subdeviceUuid !== '') {
                $parentDeviceId = self::normalizeIdentifier($knownDevice['parent_device_id'] ?? $knownDeviceId);
                if ($parentDeviceId === '') {
                    throw new RuntimeException(__('Identité de la passerelle parente absente', __FILE__));
                }
                $deviceId = $parentDeviceId . ':' . $subdeviceUuid;
            } else {
                $parentDeviceId = '';
                $deviceId = $serial !== ''
                    ? $serial
                    : ($ocfDeviceId !== ''
                        ? $ocfDeviceId
                        : ($knownDeviceId !== '' ? $knownDeviceId : $host . ':' . $port));
            }
            $typeIdentity = $identity;
            if (empty($typeIdentity['model']) && !empty($knownDevice['model'])) {
                $typeIdentity['model'] = $knownDevice['model'];
            }
            $deviceType = $this->mapper->deviceType($resources, $typeIdentity);
            if ($deviceType === 'unknown' && !empty($knownDevice['device_type'])) {
                $deviceType = (string) $knownDevice['device_type'];
            }
            $model = trim(explode('|', (string) ($identity['model'] ?? ''), 2)[0]);
            if ($model === '') {
                $model = explode('|', (string) ($information['x.com.samsung.da.modelNum'] ?? ''), 2)[0];
            }
            if ($model === '') {
                $model = trim((string) ($knownDevice['model'] ?? ''));
            }
            $name = trim((string) ($identity['name'] ?? ''));
            if ($name === '') {
                $name = explode('/', (string) ($information['x.com.samsung.da.description'] ?? ''), 2)[0];
            }
            if ($name === '') {
                $name = trim((string) ($knownDevice['name'] ?? ''));
            }
            if ($name === '') {
                $name = 'Samsung ' . str_replace('_', ' ', $deviceType);
            }
            $mapped = $this->mapper->map($resources);
            if ($subdeviceUuid !== '') {
                self::decorateSubdeviceActions($mapped['entities'], $subdeviceUuid);
            }
            if (($individualFallback || $verifiedTransport !== null) && !$this->mapper->map(array_filter($resources, function ($rep, $href) {
                return self::isBusinessResource($href, $rep);
            }, ARRAY_FILTER_USE_BOTH))['entities']) {
                throw new RuntimeException(__('Connexion DTLS réussie mais aucun état métier lisible via /device/0 ou /oic/res', __FILE__));
            }
            if ($readOnly) {
                foreach ($mapped['entities'] as &$entity) { $entity['actions'] = array(); }
                unset($entity);
                $businessResources = array_filter($resources, function ($rep, $href) {
                    return self::isBusinessResource($href, $rep);
                }, ARRAY_FILTER_USE_BOTH);
                $business = $this->mapper->map($businessResources);
                if (!$business['entities']) {
                    throw new RuntimeException(__('Session DTLS établie mais aucun état de fonctionnement reconnu ; les informations réseau et de maintenance ne suffisent pas', __FILE__));
                }
                $this->log('info', '[OCF lecture seule] ressources=' . count($resources)
                    . ' ; états reconnus=' . count($mapped['states']) . ' ; actions désactivées');
            }
            $snapshotLog = $includeIdentity
                ? __('[Discovery] Identité reçue : modèle=%1$s, type=%2$s, série=%3$s, identifiant=%4$s, ressources=%5$d, commandes=%6$d', __FILE__)
                : __('[Refresh] État reçu : modèle=%1$s, type=%2$s, série=%3$s, identifiant=%4$s, ressources=%5$d, commandes=%6$d', __FILE__);
            $this->log(
                $includeIdentity ? 'info' : 'debug',
                sprintf(
                    $snapshotLog,
                    $model !== '' ? $model : __('inconnu', __FILE__),
                    $deviceType,
                    $serial !== '' ? $this->redactIdentifier($serial) : __('non communiquée', __FILE__),
                    $this->redactIdentifier($deviceId),
                    count($resources),
                    count($mapped['entities'])
                )
            );
            $snapshot = array(
                'device' => array(
                    'device_id' => $deviceId,
                    'ocf_di' => (string) ($identity['raw']['/oic/d']['di'] ?? ($knownDevice['ocf_di'] ?? '')),
                    'di_verified' => trim((string) ($identity['raw']['/oic/d']['di'] ?? '')) !== '',
                    'host' => $host,
                    'port' => (int) $port,
                    'auth_mode' => $authMode,
                    'serial' => $serial,
                    'name' => $name,
                    'manufacturer' => trim((string) (
                        $identity['manufacturer']
                        ?? ($knownDevice['manufacturer'] ?? 'Samsung')
                    )) ?: 'Samsung',
                    'model' => $model,
                    'device_type' => $deviceType,
                    'connected' => true,
                    'last_update' => time(),
                    'last_error' => '',
                    'parent_device_id' => $parentDeviceId,
                    'subdevice_uuid' => $subdeviceUuid,
                ),
                'entities' => $mapped['entities'],
                'states' => $mapped['states'],
                'resources' => $resources,
            );
            $subdevices = array();
            if ($verifiedTransport !== null && $subdeviceUuid === '' && $knownDeviceId !== '') {
                // Ne pas changer la racine des identifiants de zone pendant le déplacement.
                $deviceId = $knownDeviceId;
                $snapshot['device']['device_id'] = $deviceId;
            }
            if ($includeIdentity && $subdeviceUuid === '' && (!$recoveryMode || $verifiedTransport !== null)) {
                $ids = self::subdeviceIds($resources, $identity['raw']['/oic/res'] ?? array());
                foreach ($ids as $uuid) {
                    try {
                        LocalThingsOperationDeadline::checkpoint();
                        $subdevices[] = $this->readSnapshot($host, $port, 12.0, false, array(
                            'device_id' => $deviceId,
                            'parent_device_id' => $deviceId,
                            'subdevice_uuid' => $uuid,
                            'auth_mode' => $snapshot['device']['auth_mode'],
                            'manufacturer' => $snapshot['device']['manufacturer'],
                        ), $session, null, false, $verifiedTransport);
                    } catch (LocalThingsDiscoveryCancelled | LocalThingsOperationDeadlineExceeded $stop) {
                        throw $stop;
                    } catch (Throwable $subdeviceError) {
                        $this->log('info', '[Subdevice] UUID ' . $this->redactIdentifier($uuid)
                            . ' non matérialisé : ' . self::connectionFailureKind($subdeviceError));
                    }
                }
            }
            $snapshot['subdevices'] = $subdevices;
            self::disambiguateSnapshotNames($snapshot);
            return $snapshot;
        } catch (Throwable $exception) {
            $this->log('info', '[Diagnostic] ' . $host . ':' . $port
                . ' ; étape en échec=' . $stage . ' ; ' . $exception->getMessage());
            if ($connectedSession === null) {
                $this->dropCachedSession($sessionKey);
            }
            $keepAlive = false;
            throw $exception;
        } finally {
            $this->log('debug', '[Refresh] host=' . $host . ' port=' . (int) $port
                . ' total_duration=' . $this->durationMs($started) . ' ms');
            if ($connectedSession !== null) {
                // La session appartient à l'appelant (diagnostic ou passerelle racine).
            } elseif ($keepAlive) {
                $this->cacheSession($sessionKey, $session, $sessionDi);
            } else {
                $session->close();
            }
        }
    }

    /**
     * Lit et indexe les représentations annoncées par `/device/0`.
     * Les passerelles EHS peuvent ne renvoyer que des liens : dans ce cas les
     * représentations sont relues individuellement sur la même session DTLS.
     *
     * @param LocalThingsSession $session Session CoAP active.
     * @return array<string,array<string,mixed>> Ressources indexées par URI canonique.
     */
    private function readResources(LocalThingsSession $session, $path = array('device', '0'))
    {
        $path = array_values((array) $path);
        $href = '/' . implode('/', $path);
        list($code, $payload) = $session->get($path, 35.0);
        $this->log(
            ($code >> 5) === 2 ? 'debug' : 'info',
            '[CoAP] GET ' . $href . ' -> ' . LocalThingsCoap::formatCode($code)
            . ', ' . strlen($payload) . ' octets'
        );
        if (($code >> 5) !== 2 || $payload === '') {
            throw new RuntimeException(sprintf(
                __('GET %1$s a répondu %2$s', __FILE__),
                $href,
                LocalThingsCoap::formatCode($code)
            ));
        }
        $decoded = LocalThingsCbor::decode($payload);
        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf(__('La réponse %s est invalide', __FILE__), $href));
        }

        $namespace = isset($path[0])
            && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', (string) $path[0])
            ? '/' . strtolower((string) $path[0])
            : '';
        $resources = array();
        $stubs = array();
        $entries = isset($decoded['links']) ? (array) $decoded['links'] : $decoded;
        foreach (array_slice((array) $entries, 0, 128) as $entry) {
            if (!is_array($entry)) { continue; }
            $links = isset($entry['links']) ? (array) $entry['links'] : array($entry);
            foreach (array_slice($links, 0, 128) as $link) {
                if (!is_array($link)) { continue; }
                $wireHref = (string) ($link['href'] ?? '');
                if (!preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+$~D', $wireHref)) { continue; }
                if ($namespace !== '' && strpos(strtolower($wireHref), $namespace . '/') !== 0) {
                    $wireHref = $namespace . $wireHref;
                }
                $canonicalHref = $namespace !== '' && strpos(strtolower($wireHref), $namespace . '/') === 0
                    ? substr($wireHref, strlen($namespace))
                    : $wireHref;
                if ($canonicalHref === '/device/0' || strpos($canonicalHref, '/oic/') === 0) { continue; }
                $types = (array) ($link['rt'] ?? array());
                if (self::isTechnicalResource($canonicalHref, array('rt' => $types))) { continue; }
                if (isset($link['rep']) && is_array($link['rep']) && $link['rep']) {
                    $resources[$canonicalHref] = $link['rep'];
                    if (!isset($resources[$canonicalHref]['rt']) && $types) {
                        $resources[$canonicalHref]['rt'] = $types;
                    }
                    unset($stubs[$canonicalHref]);
                } elseif (!isset($resources[$canonicalHref])) {
                    $stubs[$canonicalHref] = array('wire_href' => $wireHref, 'rt' => $types);
                }
            }
        }

        foreach ($stubs as $canonicalHref => $stub) {
            try {
                list($resourceCode, $resourcePayload) = $session->get($stub['wire_href'], 4.5);
                if (($resourceCode >> 5) !== 2 || $resourcePayload === '' || strlen($resourcePayload) > 65536) {
                    continue;
                }
                $representation = LocalThingsCbor::decode($resourcePayload);
                if (!is_array($representation) || !$representation) { continue; }
                if (!isset($representation['rt']) && $stub['rt']) {
                    $representation['rt'] = $stub['rt'];
                }
                $resources[$canonicalHref] = $representation;
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                $this->log('debug', '[CoAP] Ressource liée non lisible ; référence='
                    . substr(hash('sha256', $canonicalHref), 0, 12)
                    . ' ; cause=' . self::connectionFailureKind($error));
            }
        }

        if (count($resources) === 0) {
            throw new RuntimeException(sprintf(__('La réponse %s ne contient aucune ressource', __FILE__), $href));
        }
        $this->log(
            'debug',
            sprintf(__('[CBOR] %1$s décodé : %2$d ressources', __FILE__), $href, count($resources))
        );
        return $resources;
    }

    /** Identifiants UUID de sous-équipements annoncés par la racine. */
    public static function subdeviceIds($resources, $oicRes)
    {
        $ids = array();
        $listed = $resources['/subdevices/vs/0']['x.com.samsung.da.subdeviceIdList'] ?? array();
        foreach (is_array($listed) ? $listed : array() as $candidate) {
            self::appendSubdeviceId($ids, $candidate);
        }
        foreach ((array) $oicRes as $entry) {
            if (!is_array($entry)) { continue; }
            $links = isset($entry['links']) ? (array) $entry['links'] : array($entry);
            foreach ($links as $link) {
                $href = is_array($link) ? (string) ($link['href'] ?? '') : '';
                if (preg_match('~^/([0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12})/~D', $href, $matches)) {
                    self::appendSubdeviceId($ids, $matches[1]);
                }
            }
        }
        return array_values($ids);
    }

    /** Rend distincts les noms identiques d'une passerelle et de ses sous-équipements. */
    private static function disambiguateSnapshotNames(&$snapshot)
    {
        $devices = array();
        if (isset($snapshot['device']) && is_array($snapshot['device'])) {
            $devices[] =& $snapshot['device'];
        }
        if (isset($snapshot['subdevices']) && is_array($snapshot['subdevices'])) {
            foreach ($snapshot['subdevices'] as &$subdevice) {
                if (isset($subdevice['device']) && is_array($subdevice['device'])) {
                    $devices[] =& $subdevice['device'];
                }
            }
            unset($subdevice);
        }

        $counts = array();
        foreach ($devices as &$device) {
            $name = trim((string) ($device['name'] ?? ''));
            if ($name === '') { continue; }
            $key = strtolower($name);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        unset($device);

        $ordinals = array();
        foreach ($devices as &$device) {
            $name = trim((string) ($device['name'] ?? ''));
            $key = strtolower($name);
            if ($name === '' || ($counts[$key] ?? 0) < 2) { continue; }
            $ordinals[$key] = ($ordinals[$key] ?? 0) + 1;
            $device['name'] = $name . ' ' . $ordinals[$key];
        }
        unset($device);
    }

    /** Écrit sur l'href réel avec la méthode déclarée par le mapper. */
    private function writeCommand(
        LocalThingsSession $session,
        $method,
        $canonicalPath,
        $subdeviceUuid,
        $body
    ) {
        $canonicalPath = array_values((array) $canonicalPath);
        $wirePath = $canonicalPath;
        if ($subdeviceUuid !== '') { array_unshift($wirePath, $subdeviceUuid); }
        if ($method === 'put') {
            list($code, $response) = $session->put($wirePath, $body, 15.0);
        } else {
            list($code, $response) = $session->post($wirePath, $body, 15.0);
        }

        return array('code' => $code, 'response' => $response, 'wire_path' => $wirePath);
    }

    private static function appendSubdeviceId(&$ids, $candidate)
    {
        $candidate = strtolower(trim((string) $candidate));
        if (preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $candidate)) {
            $ids[$candidate] = $candidate;
        }
    }

    /** Ajoute le namespace physique aux recettes, sans modifier les clés Jeedom canoniques. */
    private static function decorateSubdeviceActions(&$entities, $subdeviceUuid)
    {
        foreach ($entities as &$entity) {
            if (!isset($entity['actions']) || !is_array($entity['actions'])) {
                continue;
            }
            foreach ($entity['actions'] as &$action) {
                if (isset($action['extra']['recipe']) && is_array($action['extra']['recipe'])) {
                    $action['extra']['recipe']['subdevice_uuid'] = $subdeviceUuid;
                }
            }
            unset($action);
        }
        unset($entity);
    }

    /** Lit les représentations annoncées, avec repli borné si /device/0 ne les agrège pas. */
    private function readOnlyResources(LocalThingsSession $session, $budget = 25.0, $skipAggregate = false)
    {
        $resources = array();
        $stubs = array();
        $denied = 0;
        $timeouts = 0;
        $skipped = 0;
        $truncated = false;
        $deadline = microtime(true) + max(1.0, min(240.0, (float) $budget));
        $this->log('info', '[OCF lecture seule] inventaire des ressources ; budget=' . (int) $budget . ' s');
        foreach (($skipAggregate ? array('/oic/res') : array('/device/0', '/oic/res')) as $directoryPath) {
            LocalThingsDiscovery::checkpoint();
            try {
                list($code, $payload) = $session->get($directoryPath, min(12.0, max(1.0, $deadline - microtime(true))));
                $this->log('info', '[OCF lecture seule] GET ' . $directoryPath . ' : CoAP '
                    . LocalThingsCoap::formatCode($code) . ' ; octets=' . strlen($payload));
                if ($code === 129 || $code === 131) { $denied++; }
                if (($code >> 5) !== 2 || strlen($payload) > 262144) { continue; }
                $decoded = LocalThingsCbor::decode($payload);
                if (!is_array($decoded)) { continue; }
                $entries = isset($decoded['links']) ? $decoded['links'] : $decoded;
                if (count((array) $entries) > 128) { $truncated = true; }
                foreach (array_slice((array) $entries, 0, 128) as $entry) {
                    if (!is_array($entry)) { continue; }
                    $links = isset($entry['links']) ? $entry['links'] : array($entry);
                    if (count((array) $links) > 128) { $truncated = true; }
                    foreach (array_slice((array) $links, 0, 128) as $link) {
                        if (!is_array($link)) { continue; }
                        $href = $link['href'] ?? '';
                        if (!is_string($href) || strlen($href) > 160
                            || !preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+$~D', $href)
                            || strpos($href, '/oic/') === 0 || $href === '/device/0') { continue; }
                        if (count($resources) + count($stubs) >= 128 && !isset($resources[$href]) && !isset($stubs[$href])) {
                            $truncated = true;
                            continue;
                        }
                        $types = $link['rt'] ?? array();
                        if (in_array('x.com.samsung.provisioninginfo', (array) $types, true)
                            || self::isTechnicalResource($href, array('rt' => $types))) {
                            $skipped++;
                            continue;
                        }
                        if (isset($link['rep']) && is_array($link['rep']) && $link['rep']) {
                            $resources[$href] = $link['rep'];
                            if (!isset($resources[$href]['rt'])) { $resources[$href]['rt'] = $types; }
                            unset($stubs[$href]);
                        } elseif (!isset($resources[$href])) {
                            $stubs[$href] = array('rt' => $types);
                        }
                    }
                }
                if ($resources && !$stubs) { break; }
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                $this->log('info', '[OCF lecture seule] répertoire non exploitable : '
                    . LocalThingsOcfOnboardingDiagnostic::failureKind($error));
            }
        }
        // Read likely appliance states first, rather than the first 40 directory entries.
        uksort($stubs, function ($left, $right) use ($stubs) {
            return (int) self::isBusinessResource($right, $stubs[$right])
                <=> (int) self::isBusinessResource($left, $stubs[$left]);
        });
        $index = 0;
        $attempted = array();
        foreach ($stubs as $href => $unused) {
            if (isset($resources[$href])) { continue; }
            if (microtime(true) >= $deadline) { break; }
            LocalThingsDiscovery::checkpoint();
            $index++;
            $attempted[$href] = true;
            try {
                list($code, $payload) = $session->get($href, min(4.5, max(1.0, $deadline - microtime(true))));
                $this->log('debug', '[OCF lecture seule] ressource #' . $index
                    . ' ; référence=' . substr(hash('sha256', $href), 0, 12)
                    . ' ; types=' . self::resourceTypeSummary($unused['rt'] ?? array()) . ' : CoAP '
                    . LocalThingsCoap::formatCode($code) . ' ; octets=' . strlen($payload));
                if ($code === 129 || $code === 131) { $denied++; }
                if (($code >> 5) === 2 && strlen($payload) <= 65536) {
                    $rep = LocalThingsCbor::decode($payload);
                    if (is_array($rep) && $rep) {
                        if (!isset($rep['rt'])) { $rep['rt'] = $unused['rt'] ?? array(); }
                        $resources[$href] = $rep;
                    }
                }
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                $timeouts++;
                $this->log('debug', '[OCF lecture seule] ressource #' . $index . ' non lisible ; '
                    . LocalThingsOcfOnboardingDiagnostic::failureKind($error));
            }
        }
        $untested = count(array_diff_key($stubs, $resources, $attempted));
        $this->log('info', '[OCF lecture seule] représentations reçues=' . count($resources)
            . ' ; ressources individuelles testées=' . $index
            . ' ; refus d’accès=' . $denied . ' ; lectures en échec=' . $timeouts
            . ' ; ressources techniques ignorées=' . $skipped
            . ' ; individuelles non testées=' . $untested
            . ' ; inventaire=' . (($untested || $truncated) ? 'partiel' : 'complet')
            . ($truncated ? ' ; limite de 128 ressources atteinte' : '')
            );
        if (!$resources) {
            throw new RuntimeException($denied > 0
                ? __('Appareil joignable ; refus de lecture CoAP 4.01/4.03 ; aucun état reçu', __FILE__)
                    . (($untested || $timeouts || $truncated) ? __(' ; certaines ressources restent non vérifiées', __FILE__) : '')
                : __('Aucune représentation métier accessible en lecture seule', __FILE__));
        }
        return $resources;
    }

    /** Les informations réseau ne prouvent pas l’accès aux fonctions de l’appareil. */
    private static function isTechnicalResource($href, $rep)
    {
        $metadata = $href . ' ' . implode(' ', (array) ($rep['rt'] ?? array())) . ' ' . implode(' ', array_keys($rep));
        return (bool) preg_match('/(?:accesspoint|selfhealing|provisioning|credential|wifi|ssid|information|network|firmware|certificate)/i', $metadata);
    }

    private static function isBusinessResource($href, $rep)
    {
        if (!is_array($rep) || self::isTechnicalResource($href, $rep)) { return false; }
        $metadata = $href . ' ' . implode(' ', (array) ($rep['rt'] ?? array())) . ' ' . implode(' ', array_keys($rep));
        return (bool) preg_match('/(?:power|temperature|thermostat|setpoint|heating|cooling|operation|fanspeed|airflow|humidity|consumption|energy|mode(?![a-z])|switch|contact|door|lock|alarm|remainingtime|progress)/i', $metadata);
    }

    private static function resourceTypeSummary($types)
    {
        $safe = array();
        foreach (array_slice((array) $types, 0, 8) as $type) {
            if (is_string($type) && strlen($type) <= 90
                && preg_match('/^(?:oic\.r\.|x\.com\.samsung\.)[a-zA-Z0-9_.-]+$/D', $type)
                && !preg_match('/[a-f0-9]{12,}/i', $type)) { $safe[] = $type; }
        }
        return $safe ? implode(',', $safe) : 'non standard ou absent';
    }

    /**
     * Lit les ressources OCF facultatives décrivant l'appareil.
     *
     * @param LocalThingsSession $session Session CoAP active.
     * @return array<string,mixed>
     */
    private function readIdentity(LocalThingsSession $session, $identityTimeout = 10.0)
    {
        $profile = $this->getOptional($session, array('oic', 'p'), $identityTimeout);
        usleep(200000);
        $device = $this->getOptional($session, array('oic', 'd'), $identityTimeout);
        usleep(200000);
        $links = $this->getOptional($session, array('oic', 'res'), $identityTimeout);
        $types = $device['rt'] ?? array();
        if (is_string($types)) {
            $types = array($types);
        }
        return array(
            'manufacturer' => (string) ($profile['mnmn'] ?? 'Samsung'),
            'model' => (string) ($profile['mnmo'] ?? ''),
            'name' => (string) ($device['n'] ?? ''),
            'device_id' => (string) ($device['di'] ?? ($device['piid'] ?? '')),
            'device_types' => is_array($types) ? array_values($types) : array(),
            'raw' => array('/oic/p' => $profile, '/oic/d' => $device, '/oic/res' => $links),
        );
    }

    /**
     * Lit une ressource OCF facultative sans faire échouer la découverte.
     *
     * @param LocalThingsSession $session Session CoAP active.
     * @param string[] $path Chemin de la ressource.
     * @return array<string,mixed>
     */
    private function getOptional(LocalThingsSession $session, $path, $timeout = 10.0)
    {
        try {
            list($code, $payload) = $session->get($path, $timeout);
            if (($code >> 5) === 2 && $payload !== '') {
                $decoded = LocalThingsCbor::decode($payload);
                return is_array($decoded) ? $decoded : array();
            }
        } catch (LocalThingsDiscoveryCancelled $exception) {
            throw $exception;
        } catch (LocalThingsOperationDeadlineExceeded $exception) {
            throw $exception;
        } catch (Exception $exception) {
            // Identity endpoints vary by firmware and are optional.
        }
        return array();
    }

    /**
     * Écarte les numéros de série absents ou factices envoyés par Samsung.
     *
     * @param mixed $value Identifiant brut.
     * @return string Identifiant exploitable, ou chaîne vide.
     */
    private static function normalizeIdentifier($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $compact = strtolower(preg_replace('/[^a-z0-9]/i', '', $value));
        if (
            $compact === ''
            || in_array($compact, array('nothing', 'none', 'null', 'unknown', 'undefined'), true)
            || preg_match('/^f+$/', $compact)
            || preg_match('/^0+$/', $compact)
        ) {
            return '';
        }
        return $value;
    }

    protected function createOwnerPskSession($host, $port, array $credential)
    {
        return new LocalThingsSession(new LocalThingsOwnerPskTransport($host, $port, $credential), $this->logger);
    }

    /**
     * Crée une session CoAP/DTLS munie du certificat propre à l'hôte.
     *
     * @param string $host Adresse IPv4 cible.
     * @param int $port Port DTLS.
     * @return LocalThingsSession
     */
    protected function createSession($host, $port, $readOnly = false)
    {
        if (!$readOnly) {
            $credential = $this->ownerPskCredential($host);
            if ($credential !== null) {
                return $this->createOwnerPskSession($host, $port, $credential);
            }
        }
        list($certificatePath, $keyPath) = $readOnly ? array('', '') : $this->certificateStore->mintLeaf('host:' . $host);
        $transport = new LocalThingsDtlsClient(
            $this->openssl,
            $host,
            $port,
            self::sourcePort($host),
            $certificatePath,
            $readOnly ? '' : $this->certificateStore->caCertificatePath(),
            $keyPath,
            $this->rootCaPath,
            $this->logger,
            $readOnly
        );
        return new LocalThingsSession($transport, $readOnly ? null : $this->logger);
    }

    /**
     * Valide et normalise une adresse IPv4.
     *
     * @param string $host Adresse à valider.
     * @return string
     */
    private function validateHost($host)
    {
        $host = trim((string) $host);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException(__('Adresse IPv4 invalide', __FILE__));
        }
        return $host;
    }

    /**
     * Calcule un port UDP source stable à partir de l'adresse cible.
     *
     * @param string $host Adresse IPv4 cible.
     * @return int Port compris entre 40000 et 59999.
     */
    private static function sourcePort($host)
    {
        $long = ip2long($host);
        if ($long === false) {
            $offset = hexdec(substr(hash('sha256', $host), 0, 4));
        } else {
            $offset = $long & 0xFFFF;
        }
        return 40000 + ($offset % 20000);
    }

    /**
     * Construit l'ordre unique des ports à sonder.
     *
     * @param int[] $detectedPorts Ports détectés par UDP.
     * @param int|null $preferredPort Port mémorisé par l'équipement.
     * @param bool $exhaustive Ajoute tous les ports connus.
     * @return int[]
     */
    public static function buildProbeOrder($detectedPorts, $preferredPort = null, $exhaustive = false)
    {
        $ports = array();
        if ($preferredPort !== null && (int) $preferredPort > 0 && (int) $preferredPort <= 65535) {
            $ports[] = (int) $preferredPort;
        }
        foreach ((array) $detectedPorts as $port) {
            if ((int) $port > 0 && (int) $port <= 65535) {
                $ports[] = (int) $port;
            }
        }
        if ($exhaustive) {
            $ports = array_merge($ports, self::PROBE_PORTS);
        }
        return array_values(array_unique($ports));
    }

    /**
     * Normalise les ports annoncés pour une récupération, sans rejouer le port en échec.
     *
     * @param mixed $advertisedPorts
     * @param int $stalePort
     * @return int[]
     */
    public static function recoveryPorts($advertisedPorts, $stalePort)
    {
        $ports = array();
        foreach ((array) $advertisedPorts as $port) {
            $port = (int) $port;
            if ($port < 1 || $port > 65535 || $port === (int) $stalePort) {
                continue;
            }
            $ports[$port] = $port;
        }
        return array_values($ports);
    }

    /**
     * Exécute un traitement sous le verrou de port de l'hôte.
     *
     * Un appareil Samsung n'accepte qu'un client DTLS actif : le diagnostic
     * comparatif passe par ce même verrou qu'une découverte ou un rafraîchissement,
     * faute de quoi les deux sessions se concurrenceraient.
     *
     * @param string $host Adresse IPv4 cible.
     * @param callable $callback Traitement à exécuter sous verrou.
     * @return mixed Valeur retournée par le traitement.
     */
    public function withHostLockFor($host, callable $callback)
    {
        $host = $this->validateHost($host);
        return $this->withHostLock($host, $callback);
    }

    /**
     * Sérialise les échanges vers un même hôte : un appareil Samsung n'accepte
     * qu'un client DTLS actif. Le verrou porte sur l'hôte et non sur le port source,
     * car les sessions PSK utilisent désormais un port source éphémère.
     *
     * @param string $host Adresse IPv4 cible.
     * @param callable $callback Traitement à exécuter sous verrou.
     * @return mixed Valeur retournée par le traitement.
     */
    private function withHostLock($host, callable $callback)
    {
        $path = $this->lockDirectory . '/host-' . hash('sha256', $host) . '.lock';
        $handle = fopen($path, 'c');
        if (!is_resource($handle)) {
            throw new RuntimeException(__('Création du verrou LocalThings impossible', __FILE__));
        }
        @chmod($path, 0600);
        $started = microtime(true);
        $deadline = $started + self::HOST_LOCK_WAIT_SECONDS;
        $locked = false;
        $waitLogged = false;
        try {
            do {
                LocalThingsDiscovery::checkpoint();
                $wouldBlock = 0;
                $locked = @flock($handle, LOCK_EX | LOCK_NB, $wouldBlock);
                if (!$locked) {
                    if (!$wouldBlock) {
                        throw new RuntimeException(__('Impossible de prendre le verrou LocalThings (échec de flock)', __FILE__));
                    }
                    if (!$waitLogged && microtime(true) - $started >= 10.0) {
                        $this->log('info', '[Verrou] Hôte ' . $host
                            . ' occupé ; attente de la fin de l’échange précédent');
                        $waitLogged = true;
                    }
                    usleep(100000);
                }
            } while (!$locked && microtime(true) < $deadline);
            if (!$locked) {
                throw new RuntimeException(__('Un autre échange LocalThings est déjà en cours', __FILE__)
                    . ' (hôte ' . $host . ', attente de '
                    . self::HOST_LOCK_WAIT_SECONDS . ' s)');
            }
            if ($waitLogged) {
                $this->log('info', '[Verrou] Hôte ' . $host
                    . ' libéré après ' . (int) round(microtime(true) - $started) . ' s');
            }
            return call_user_func($callback);
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }

    /**
     * Transmet un message nettoyé au journaliseur injecté.
     *
     * @param string $level Niveau de journalisation.
     * @param string $message Message à écrire.
     * @return void
     */
    private function log($level, $message)
    {
        if ($this->logger === null) {
            return;
        }
        $message = preg_replace('/[\r\n]+/', ' ', (string) $message);
        call_user_func($this->logger, (string) $level, substr($message, 0, 1800));
    }

    /**
     * Calcule la durée écoulée depuis un instant haute résolution.
     *
     * @param float $started Valeur initiale de `microtime(true)`.
     * @return int Durée arrondie en millisecondes.
     */
    private function durationMs($started)
    {
        return (int) round((microtime(true) - (float) $started) * 1000);
    }

    /**
     * Masque un identifiant sensible avant journalisation.
     *
     * @param mixed $value Identifiant brut.
     * @return string
     */
    private function redactIdentifier($value)
    {
        $value = (string) $value;
        if ($value === '' || strpos($value, ':') !== false) {
            return $value !== '' ? $value : 'inconnu';
        }
        return strlen($value) <= 6
            ? str_repeat('*', strlen($value))
            : substr($value, 0, 3) . '…' . substr($value, -3);
    }
}

/** Arrêt coopératif demandé depuis l'interface Jeedom. */
class LocalThingsDiscoveryCancelled extends RuntimeException {}

/**
 * Valide les cibles et pilote la découverte réseau asynchrone.
 */
class LocalThingsDiscovery
{
    private const MAX_NETWORKS = 8;
    private const MAX_HOSTS = 1024;
    private const PING_WORKERS = 48;
    private const STATUS_KEY = 'localthings::discovery::status';
    private const JOB_PREFIX = 'localthings::discovery::job::';
    private const CACHE_TTL = 86400;
    private static $activeJob = null;
    private static $lastCheckpoint = 0.0;

    /**
     * Valide et canonicalise les réseaux IPv4 autorisés pour la découverte.
     *
     * @param string[] $values Réseaux au format CIDR.
     * @return string[] Réseaux uniques et normalisés.
     */
    public static function validateNetworks($values)
    {
        $networks = array();
        $hostCount = 0;
        foreach (array_slice((array) $values, 0, self::MAX_NETWORKS) as $value) {
            $value = trim((string) $value);
            if (!preg_match('#^([0-9.]+)/([0-9]{1,2})$#', $value, $matches)) {
                throw new InvalidArgumentException(__('Réseau CIDR invalide : ', __FILE__) . $value);
            }
            if (filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                throw new InvalidArgumentException(__('Adresse de réseau invalide : ', __FILE__) . $value);
            }
            $prefix = (int) $matches[2];
            if ($prefix < 22 || $prefix > 30) {
                throw new InvalidArgumentException(__('Utilisez un réseau IPv4 compris entre /22 et /30 : ', __FILE__) . $value);
            }
            $network = self::canonicalNetwork($matches[1], $prefix);
            $networks[] = $network . '/' . $prefix;
            $hostCount += (1 << (32 - $prefix)) - 2;
        }
        $networks = array_values(array_unique($networks));
        if (count($networks) === 0) {
            throw new InvalidArgumentException(__('Aucun réseau de découverte configuré', __FILE__));
        }
        if ($hostCount > self::MAX_HOSTS) {
            throw new InvalidArgumentException(__('La découverte est limitée à ', __FILE__) . self::MAX_HOSTS . ' adresses');
        }
        return $networks;
    }

    /** Limite le suivi DHCP aux hôtes des réseaux configurés, sans lancer de recherche. */
    public static function includesHost($host, array $networks)
    {
        return in_array($host, self::expandNetworks(self::validateNetworks($networks)), true);
    }

    /**
     * Valide une liste d'adresses IPv4 locales ciblées directement.
     *
     * @param string[] $values Adresses à valider.
     * @return string[] Adresses uniques.
     */
    public static function validateHosts($values)
    {
        $hosts = array();
        foreach ((array) $values as $value) {
            $value = trim((string) $value);
            if (
                filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                || strpos($value, '127.') === 0
                || $value === '0.0.0.0'
            ) {
                throw new InvalidArgumentException(__('Adresse IPv4 locale invalide : ', __FILE__) . $value);
            }
            $hosts[] = $value;
        }
        $hosts = array_values(array_unique($hosts));
        if (count($hosts) > self::MAX_HOSTS) {
            throw new InvalidArgumentException(__('La découverte est limitée à ', __FILE__) . self::MAX_HOSTS . ' adresses');
        }
        return $hosts;
    }

    /** Prépare les paramètres en cache et lance un worker identifié par un jeton. */
    public static function start($workerPath, $networks = array(), $hosts = array(), $logPath = null, $leaseToken = '')
    {
        if (!function_exists('exec') || !function_exists('proc_open')) {
            throw new RuntimeException(__('exec et proc_open sont nécessaires à la découverte', __FILE__));
        }
        $leaseToken = trim((string) $leaseToken);
        if ($leaseToken !== '' && !preg_match('/^[a-f0-9]{48}$/D', $leaseToken)) {
            throw new InvalidArgumentException(__('Bail de découverte invalide', __FILE__));
        }
        $hosts = count($hosts) > 0 ? self::validateHosts($hosts) : array();
        $networks = count($hosts) === 0 ? self::validateNetworks($networks) : array();
        $php = self::phpCli();
        return self::withStateLock(function () use ($workerPath, $networks, $hosts, $logPath, $php, $leaseToken) {
            if (!empty(self::recoverStatus()['running'])) {
                throw new RuntimeException(__('Une découverte LocalThings est déjà en cours', __FILE__));
            }
            $jobId = bin2hex(random_bytes(16));
            cache::set(self::JOB_PREFIX . $jobId, array('hosts' => $hosts, 'networks' => $networks), 900);
            $status = self::newStatus(true);
            $status['job_id'] = $jobId;
            self::storeStatus($status);
            $command = escapeshellarg($php) . ' ' . escapeshellarg((string) $workerPath)
                . ' --job ' . escapeshellarg($jobId)
                . ($leaseToken !== '' ? ' --lease ' . escapeshellarg($leaseToken) : '')
                . ($logPath ? ' >> ' . escapeshellarg((string) $logPath) : ' > /dev/null')
                . ' 2>&1 & echo $!';
            $output = array();
            $exitCode = 0;
            try {
                exec($command, $output, $exitCode);
                $pid = count($output) > 0 ? (int) trim((string) end($output)) : 0;
                if ($exitCode !== 0 || $pid <= 0) {
                    throw new RuntimeException(__('Le processus PHP de découverte n’a pas démarré', __FILE__));
                }
                $status['worker_pid'] = $pid;
                self::storeStatus($status);
                return $status;
            } catch (Throwable $error) {
                cache::delete(self::JOB_PREFIX . $jobId);
                $status['running'] = false;
                $status['finished'] = time();
                $status['errors'][] = $error->getMessage();
                self::storeStatus($status);
                throw $error;
            }
        });
    }

    /**
     * Exécute une tâche de découverte et actualise le cache Jeedom.
     *
     * @param string $jobId Jeton de la tâche conservée en cache.
     * @param callable $probe Sonde appelée pour chaque adresse candidate.
     * @param callable|null $logger Journaliseur facultatif.
     * @return void
     */
    public static function run($jobId, callable $probe, $logger = null)
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', (string) $jobId)) {
            throw new InvalidArgumentException(__('Tâche de découverte invalide', __FILE__));
        }
        $job = self::withStateLock(function () use ($jobId) {
            $job = cache::byKey(self::JOB_PREFIX . $jobId)->getValue(null);
            $status = self::rawStatus();
            if (!is_array($job) || ($status['job_id'] ?? '') !== $jobId || empty($status['running'])
                || !empty($status['claimed'])) {
                throw new RuntimeException(__('Tâche de découverte absente, expirée ou déjà démarrée', __FILE__));
            }
            $status['claimed'] = true;
            $status['worker_pid'] = getmypid();
            $status['heartbeat'] = time();
            self::storeStatus($status);
            cache::delete(self::JOB_PREFIX . $jobId);
            return $job;
        });
        self::$activeJob = $jobId;
        self::$lastCheckpoint = 0.0;
        try {
            $directHosts = self::validateHosts($job['hosts'] ?? array());
            self::log(
                $logger,
                'info',
                sprintf(
                    __('[Discovery] Tâche PHP démarrée, mode=%s', __FILE__),
                    count($directHosts) > 0 ? __('adresse directe', __FILE__) : __('réseau', __FILE__)
                )
            );
            self::checkpoint();
            if (count($directHosts) > 0) {
                $candidates = $directHosts;
            } else {
                $networks = self::validateNetworks($job['networks'] ?? array());
                self::log(
                    $logger,
                    'info',
                    sprintf(__('[Discovery] Réseaux analysés : %s', __FILE__), implode(', ', $networks))
                );
                $allHosts = self::expandNetworks($networks);
                $neighbours = array_values(array_intersect(self::neighbourHosts(), $allHosts));
                $reachable = self::reachableHosts(array_values(array_diff($allHosts, $neighbours)));
                // The ping sweep populates ARP/NDP even when an IoT device
                // deliberately ignores ICMP echo requests.
                $neighboursAfterSweep = array_values(array_intersect(
                    self::neighbourHosts(),
                    $allHosts
                ));
                $candidates = array_values(array_unique(array_merge(
                    $neighbours,
                    $reachable,
                    $neighboursAfterSweep
                )));
                self::log(
                    $logger,
                    'debug',
                    sprintf(
                        __('[Discovery] Détection réseau : voisins avant=%1$d, ping=%2$d, voisins après=%3$d', __FILE__),
                        count($neighbours),
                        count($reachable),
                        count($neighboursAfterSweep)
                    )
                );
            }
            sort($candidates, SORT_NATURAL);
            self::log(
                $logger,
                'info',
                sprintf(
                    __('[Discovery] %d adresse(s) candidate(s) après détection réseau', __FILE__),
                    count($candidates)
                )
            );
            $status = self::rawStatus();
            $status['candidates'] = count($candidates);
            $status['progress'] = 25;
            self::publish($status);

            $total = max(1, count($candidates));
            foreach ($candidates as $index => $host) {
                self::checkpoint(true);
                $status['current_host'] = $host;
                self::publish($status);
                self::log(
                    $logger,
                    'info',
                    sprintf(
                        __('[Discovery] Hôte %1$d/%2$d : %3$s', __FILE__),
                        $index + 1,
                        count($candidates),
                        $host
                    )
                );
                try {
                    $snapshot = call_user_func($probe, $host, count($directHosts) > 0);
                    $status['found'][] = $snapshot['device'] ?? array('host' => $host);
                    self::log(
                        $logger,
                        'info',
                        sprintf(__('[Discovery] %s enregistré dans Jeedom', __FILE__), $host)
                    );
                } catch (LocalThingsDiscoveryCancelled $exception) {
                    throw $exception;
                } catch (Exception $exception) {
                    self::log(
                        $logger,
                        count($directHosts) > 0 ? 'warning' : 'debug',
                        sprintf(
                            __('[Discovery] %1$s ignoré : %2$s', __FILE__),
                            $host,
                            $exception->getMessage()
                        )
                    );
                    if (count($directHosts) > 0) {
                        $status['errors'][] = $host . ' : ' . $exception->getMessage();
                    }
                }
                $status['tested'] = $index + 1;
                $status['progress'] = 25 + (int) floor((($index + 1) * 74) / $total);
                self::publish($status);
            }
            $status['running'] = false;
            $status['current_host'] = '';
            $status['finished'] = time();
            $status['progress'] = 100;
            self::publish($status);
            self::log(
                $logger,
                'info',
                sprintf(
                    __('[Discovery] Tâche terminée : %1$d appareil(s) trouvé(s), %2$d erreur(s)', __FILE__),
                    count($status['found']),
                    count($status['errors'])
                )
            );
        } catch (Throwable $exception) {
            $status = self::rawStatus();
            $status['running'] = false;
            $status['finished'] = time();
            $status['progress'] = 100;
            $status['cancelled'] = $exception instanceof LocalThingsDiscoveryCancelled;
            $status['current_host'] = '';
            if (!$status['cancelled']) {
                $status['errors'][] = $exception->getMessage();
            }
            self::publish($status);
            self::log(
                $logger,
                $status['cancelled'] ? 'info' : 'error',
                __('[Discovery] Tâche interrompue : ', __FILE__) . $exception->getMessage()
                . ' ; ' . basename($exception->getFile()) . ':' . $exception->getLine()
            );
        } finally {
            self::$activeJob = null;
            cache::delete(self::JOB_PREFIX . $jobId);
        }
    }

    /** État partagé, avec récupération d'une tâche morte ou sans heartbeat. */
    public static function readStatus()
    {
        return self::withStateLock(function () { return self::recoverStatus(); });
    }

    /** Demande l'arrêt du job affiché ; un ancien onglet ne peut arrêter le suivant. */
    public static function stop($jobId)
    {
        return self::withStateLock(function () use ($jobId) {
            $status = self::recoverStatus();
            if (!empty($status['running']) && ($status['job_id'] ?? '') === (string) $jobId) {
                $status['stop_requested'] = true;
                self::storeStatus($status);
            }
            return $status;
        });
    }

    /** Contrôle d'annulation borné, appelé dans les attentes réseau du worker. */
    public static function checkpoint($force = false)
    {
        if (self::$activeJob === null || (!$force && microtime(true) - self::$lastCheckpoint < 0.25)) {
            return;
        }
        self::$lastCheckpoint = microtime(true);
        self::withStateLock(function () {
            $status = self::rawStatus();
            if (($status['job_id'] ?? '') !== self::$activeJob || empty($status['running'])
                || !empty($status['stop_requested'])) {
                throw new LocalThingsDiscoveryCancelled(__('Découverte arrêtée à la demande de l’utilisateur ou tâche expirée', __FILE__));
            }
            if (time() - (int) ($status['heartbeat'] ?? 0) >= 2) {
                $status['heartbeat'] = time();
                self::storeStatus($status);
            }
        });
    }

    /** Écriture protégée contre les retours tardifs et les demandes d'arrêt concurrentes. */
    private static function publish($status)
    {
        self::withStateLock(function () use ($status) {
            $current = self::rawStatus();
            if (($current['job_id'] ?? '') !== self::$activeJob || empty($current['running'])) {
                return;
            }
            $status['stop_requested'] = !empty($current['stop_requested']);
            $status['worker_pid'] = $current['worker_pid'];
            $status['claimed'] = true;
            $status['heartbeat'] = time();
            if (!$status['running'] && $status['stop_requested']) {
                $status['cancelled'] = true;
            }
            self::storeStatus($status);
        });
    }

    private static function rawStatus()
    {
        $status = cache::byKey(self::STATUS_KEY)->getValue(null);
        return is_array($status) ? $status : self::newStatus(false);
    }

    private static function storeStatus($status)
    {
        cache::set(self::STATUS_KEY, $status, self::CACHE_TTL);
    }

    /** N'envoie aucun signal à un PID susceptible d'avoir été réutilisé. */
    private static function recoverStatus()
    {
        $status = self::rawStatus();
        if (!empty($status['running'])) {
            $age = time() - (int) ($status['heartbeat'] ?? $status['started']);
            $dead = false;
            $pid = (int) ($status['worker_pid'] ?? 0);
            if ($age > 10 && $pid > 0 && is_dir('/proc')) {
                $command = @file_get_contents('/proc/' . $pid . '/cmdline');
                $dead = $command === false || strpos($command, 'discover.php') === false
                    || strpos($command, (string) $status['job_id']) === false;
            }
            if ($dead || $age > 180) {
                $status['running'] = false;
                $status['finished'] = time();
                $status['current_host'] = '';
                $status['cancelled'] = !empty($status['stop_requested']);
                if (!$status['cancelled']) {
                    $status['errors'][] = 'Le processus de découverte est arrêté ou ne répond plus.';
                }
                cache::delete(self::JOB_PREFIX . ($status['job_id'] ?? ''));
                self::storeStatus($status);
            }
        }
        return $status;
    }

    /** Seul un verrou vide reste sur disque : cache::set n'est pas un verrou atomique. */
    private static function withStateLock(callable $callback)
    {
        $directory = __DIR__ . '/../../data';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException(__('Répertoire privé de découverte inaccessible', __FILE__));
        }
        $handle = fopen($directory . '/discovery.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException(__('Verrou de découverte inaccessible', __FILE__));
        }
        @chmod($directory . '/discovery.lock', 0600);
        try {
            $deadline = microtime(true) + 3;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException(__('La découverte est occupée, réessayez dans quelques secondes', __FILE__));
                }
                usleep(10000);
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Teste en parallèle les hôtes répondant à ICMP.
     *
     * @param string[] $hosts Adresses à tester.
     * @return string[] Adresses joignables.
     */
    private static function reachableHosts($hosts)
    {
        $queue = array_values($hosts);
        $running = array();
        $reachable = array();
        try {
            while (count($queue) > 0 || count($running) > 0) {
                self::checkpoint();
                while (count($queue) > 0 && count($running) < self::PING_WORKERS) {
                    $host = array_shift($queue);
                    $descriptor = array(
                        0 => array('file', '/dev/null', 'r'),
                        1 => array('file', '/dev/null', 'w'),
                        2 => array('file', '/dev/null', 'w'),
                    );
                    $pipes = array();
                    $process = @proc_open(
                        array('ping', '-n', '-c', '1', '-W', '1', $host),
                        $descriptor,
                        $pipes,
                        null,
                        null,
                        array('bypass_shell' => true, 'suppress_errors' => true)
                    );
                    if (is_resource($process)) {
                        $running[] = array('host' => $host, 'process' => $process);
                    }
                }
                foreach ($running as $index => $item) {
                    $status = proc_get_status($item['process']);
                    if ($status['running']) {
                        continue;
                    }
                    if ((int) $status['exitcode'] === 0) {
                        $reachable[] = $item['host'];
                    }
                    proc_close($item['process']);
                    unset($running[$index]);
                }
                $running = array_values($running);
                if (count($running) > 0) {
                    usleep(20000);
                }
            }
        } finally {
            foreach ($running as $item) {
                if (is_resource($item['process'])) {
                    proc_terminate($item['process']);
                    proc_close($item['process']);
                }
            }
        }
        return array_values(array_unique($reachable));
    }

    /**
     * Extrait les voisins IPv4 connus des tables ARP ou `ip neigh`.
     *
     * @return string[]
     */
    private static function neighbourHosts()
    {
        $hosts = array();
        foreach (array(array('ip', 'neigh', 'show'), array('arp', '-an')) as $command) {
            $descriptor = array(
                0 => array('file', '/dev/null', 'r'),
                1 => array('pipe', 'w'),
                2 => array('file', '/dev/null', 'w'),
            );
            $pipes = array();
            $process = @proc_open(
                $command,
                $descriptor,
                $pipes,
                null,
                null,
                array('bypass_shell' => true, 'suppress_errors' => true)
            );
            if (!is_resource($process)) {
                continue;
            }
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);
            foreach (preg_split('/[\r\n]+/', (string) $output) as $line) {
                if (preg_match('/\b(?:FAILED|INCOMPLETE)\b|\(incomplete\)/i', $line)) {
                    continue;
                }
                if (
                    preg_match('/\b((?:\d{1,3}\.){3}\d{1,3})\b/', $line, $matches)
                    && filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                ) {
                    $hosts[] = $matches[1];
                }
            }
            if (count($hosts) > 0) {
                break;
            }
        }
        return array_values(array_unique($hosts));
    }

    /**
     * Développe des réseaux CIDR en adresses hôtes utilisables.
     *
     * @param string[] $networks Réseaux validés.
     * @return string[]
     */
    private static function expandNetworks($networks)
    {
        $hosts = array();
        foreach ($networks as $network) {
            list($address, $prefix) = explode('/', $network, 2);
            $prefix = (int) $prefix;
            $start = self::unsignedIp($address);
            $count = 1 << (32 - $prefix);
            for ($offset = 1; $offset < $count - 1; $offset++) {
                $hosts[] = long2ip($start + $offset);
            }
        }
        return array_values(array_unique($hosts));
    }

    /**
     * Calcule l'adresse réseau canonique d'un préfixe IPv4.
     *
     * @param string $address Adresse IPv4 quelconque du réseau.
     * @param int $prefix Longueur du préfixe.
     * @return string
     */
    private static function canonicalNetwork($address, $prefix)
    {
        $value = self::unsignedIp($address);
        $mask = $prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
        return long2ip($value & $mask);
    }

    /**
     * Convertit une IPv4 en entier non signé portable.
     *
     * @param string $address Adresse IPv4.
     * @return int
     */
    private static function unsignedIp($address)
    {
        $value = ip2long($address);
        if ($value === false) {
            throw new InvalidArgumentException(__('Adresse IPv4 invalide', __FILE__));
        }
        return (int) sprintf('%u', $value);
    }

    /**
     * Crée la structure stable d'un état de découverte.
     *
     * @param bool $running Indique si la tâche est active.
     * @return array<string,mixed>
     */
    private static function newStatus($running)
    {
        return array(
            'running' => (bool) $running,
            'started' => $running ? time() : 0,
            'finished' => 0,
            'progress' => 0,
            'candidates' => 0,
            'tested' => 0,
            'found' => array(),
            'errors' => array(),
            'worker_pid' => 0,
            'job_id' => '',
            'current_host' => '',
            'stop_requested' => false,
            'cancelled' => false,
            'heartbeat' => time(),
        );
    }

    /**
     * Recherche un interpréteur PHP CLI exécutable.
     *
     * @return string
     */
    private static function phpCli()
    {
        $phpCli = self::findPhpCli();
        if ($phpCli !== '') {
            return $phpCli;
        }
        throw new RuntimeException(__('Interpréteur PHP CLI introuvable', __FILE__));
    }

    /**
     * Recherche un interpréteur PHP CLI sans lever d'exception.
     *
     * @return string Chemin exécutable, ou chaîne vide.
     */
    public static function findPhpCli()
    {
        $candidates = array('/usr/bin/php', PHP_BINDIR . '/php', PHP_BINARY);
        foreach ($candidates as $candidate) {
            if (
                is_executable($candidate)
                && stripos(basename($candidate), 'php-fpm') === false
            ) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * Transmet un message nettoyé au journaliseur de la tâche.
     *
     * @param callable|null $logger Journaliseur facultatif.
     * @param string $level Niveau de journalisation.
     * @param string $message Message à écrire.
     * @return void
     */
    private static function log($logger, $level, $message)
    {
        if (!is_callable($logger)) {
            return;
        }
        $message = preg_replace('/[\r\n]+/', ' ', (string) $message);
        call_user_func($logger, (string) $level, substr($message, 0, 1800));
    }
}
