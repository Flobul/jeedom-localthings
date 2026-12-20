<?php

/** Lecture seule des ressources OCF publiques, sans identifiant ni clé dans les logs. */
class LocalThingsOcfDiagnostic
{
    private const PATHS = array('/oic/res', '/oic/sec/doxm', '/oic/sec/pstat', '/oic/p');
    private $host;
    private $port;
    private $directoryPorts = array();
    private $received = 0;
    private $matched = 0;
    private $echoes = 0;
    private $nonResponses = 0;
    private $stage = 'transport';
    private $session;
    private $provisioningPaths = array();

    public function __construct($host, $port = 5683, $session = null)
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException(__('Adresse OCF invalide', __FILE__));
        }
        if ($session !== null && !($session instanceof LocalThingsSession)) {
            throw new InvalidArgumentException(__('Session de diagnostic OCF invalide', __FILE__));
        }
        $this->session = $session;
        $this->host = $host;
        $this->port = (int) $port;
    }

    /** Trois lectures bornées pour préciser un échec de découverte ou d'authentification. */
    public function inspect(callable $logger)
    {
        $fields = array();
        foreach (array('/oic/sec/doxm', '/oic/sec/pstat', '/oic/p') as $path) {
            LocalThingsDiscovery::checkpoint(true);
            try {
                $result = $this->read($path);
                $fields[$path] = $result['fields'];
                $detail = 'CoAP ' . LocalThingsCoap::formatCode($result['code']);
                if ($result['fields']) {
                    $detail .= ' ' . json_encode($result['fields'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                } elseif (($result['code'] >> 5) === 2) {
                    $detail .= ' ; aucun champ de diagnostic reconnu';
                }
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                // Ne jamais reprendre une réponse distante brute ou une erreur de décodage.
                $detail = 'non disponible ; étape=' . $this->stage;
            }
            $logger('info', '[OCF public] GET ' . $path . ' : ' . $detail
                . $this->counters());
        }
        return $fields;
    }

    /** Compteurs uniquement : aucune charge utile, adresse ou identité distante. */
    private function counters()
    {
        if ($this->session !== null) { return ' ; réponses CoAP validées=' . $this->matched; }
        return ' ; datagrammes reçus=' . $this->received . ', corrélés=' . $this->matched
            . ', messages sans code de réponse=' . $this->nonResponses
            . ', échos exacts de requête=' . $this->echoes;
    }

    /** Découvre les ports annoncés sans suivre une adresse fournie par un autre hôte. */
    public function discoverPorts(callable $logger)
    {
        $deadline = microtime(true) + 3.0;
        $ports = array();
        foreach (array(array(), array('rt=oic.r.doxm')) as $query) {
            if (microtime(true) >= $deadline) { break; }
            try {
                $result = $this->read('/oic/res', $query, $deadline - microtime(true));
                $logger('info', '[OCF public] GET /oic/res' . ($query ? '?rt=oic.r.doxm' : '')
                    . ' : CoAP ' . LocalThingsCoap::formatCode($result['code'])
                    . ' ' . json_encode($result['fields']) . $this->counters());
                $ports = $this->directoryPorts;
                if ($ports || ($result['code'] >> 5) !== 2) { break; }
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                $logger('info', '[OCF public] GET /oic/res : non disponible ; étape=' . $this->stage
                    . $this->counters());
                break;
            }
        }
        return $ports;
    }

    /** GET uniquement, réponse corrélée, Block2 borné et délai total plafonné à trois secondes. */
    public function read($path, $query = array(), $timeout = 2.0)
    {
        if (!in_array($path, self::PATHS, true) && !in_array($path, $this->provisioningPaths, true)) {
            throw new InvalidArgumentException(__('Ressource de diagnostic non autorisée', __FILE__));
        }
        if ($query && ($path !== '/oic/res' || !in_array($query, array(array('rt=oic.r.doxm'), array('rt=x.com.samsung.provisioninginfo')), true))) {
            throw new InvalidArgumentException(__('Filtre OCF non autorisé', __FILE__));
        }
        $this->received = $this->matched = $this->echoes = $this->nonResponses = 0;
        $this->stage = 'transport';
        $this->directoryPorts = array();
        if ($this->session !== null) {
            $this->stage = 'lecture CoAP sécurisée';
            list($code, $payload) = $this->session->get($path, $timeout, $query);
            if (!in_array($code >> 5, array(2, 4, 5), true)) {
                throw new RuntimeException(__('Code CoAP sans réponse valide', __FILE__));
            }
            $this->matched = 1;
            if (($code >> 5) !== 2) { return array('code' => $code, 'fields' => array()); }
            $this->stage = 'décodage';
            if (strlen($payload) > 65536) { throw new RuntimeException(__('Réponse OCF trop volumineuse', __FILE__)); }
            $consumed = 0;
            $decoded = null;
            try {
                $candidate = LocalThingsCbor::decode($payload, $consumed);
                if ($consumed === strlen($payload)) { $decoded = $candidate; }
            } catch (Throwable $error) { /* Un serveur peut aussi proposer JSON. */ }
            if (!is_array($decoded)) { $decoded = json_decode($payload, true, 32); }
            if (!is_array($decoded)) { throw new RuntimeException(__('Contenu OCF invalide', __FILE__)); }
            return array('code' => $code, 'fields' => $this->summarize($path, $decoded));
        }
        $socket = @stream_socket_server('udp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND);
        $target = $this->host . ':' . $this->port;
        $pinned = null;
        if ($socket === false) {
            throw new RuntimeException(__('Service OCF inaccessible', __FILE__));
        }
        stream_set_blocking($socket, false);
        $deadline = microtime(true) + max(0.01, min(3.0, $timeout));
        $token = random_bytes(4);
        $payload = '';
        $szx = 6;
        $etag = null;
        try {
            for ($block = 0; $block < 64; $block++) {
                $options = array();
                foreach (explode('/', trim($path, '/')) as $segment) {
                    $options[] = array(LocalThingsCoap::OPTION_URI_PATH, $segment);
                }
                foreach ($query as $filter) { $options[] = array(LocalThingsCoap::OPTION_URI_QUERY, $filter); }
                $options[] = array(LocalThingsCoap::OPTION_BLOCK2, LocalThingsCoap::blockValue($block, false, $szx));
                $mid = random_int(0, 65535);
                $request = LocalThingsCoap::build(LocalThingsCoap::TYPE_CON, LocalThingsCoap::METHOD_GET, $mid, $token, $options);
                $packet = null;
                $blockValue = null;
                $nextSend = 0;
                $acknowledged = false;
                while (microtime(true) < $deadline) {
                    LocalThingsDiscovery::checkpoint();
                    if (!$acknowledged && microtime(true) >= $nextSend) {
                        if (@stream_socket_sendto($socket, $request, 0, $target) !== strlen($request)) {
                            throw new RuntimeException(__('Envoi CoAP impossible', __FILE__));
                        }
                        $nextSend = microtime(true) + 1.0;
                    }
                    $read = array($socket);
                    $write = $except = null;
                    if (@stream_select($read, $write, $except, 0, 100000) <= 0) {
                        continue;
                    }
                    $peer = '';
                    $bytes = @stream_socket_recvfrom($socket, 16385, 0, $peer);
                    $this->received++;
                    if (substr($peer, 0, strrpos($peer, ':')) !== $this->host || ($pinned !== null && $peer !== $pinned)) { continue; }
                    $this->stage = 'corrélation CoAP';
                    if ($bytes === false || strlen($bytes) > 16384) {
                        throw new RuntimeException(__('Réception CoAP impossible', __FILE__));
                    }
                    try {
                        $response = LocalThingsCoap::parse($bytes);
                    } catch (Throwable $error) {
                        continue;
                    }
                    if ($peer === $target && $response['message_id'] === $mid && $response['code'] === 0
                        && $response['token'] === '' && !$response['options'] && $response['payload'] === '') {
                        if ($response['type'] === LocalThingsCoap::TYPE_RST) {
                            throw new RuntimeException(__('Requête CoAP refusée', __FILE__));
                        }
                        if ($response['type'] === LocalThingsCoap::TYPE_ACK) {
                            $acknowledged = true;
                        }
                        continue;
                    }
                    // Un GET renvoyé (même MID/token) n'est pas une réponse.
                    // Ne pas l'acquitter, épingler son port ou arrêter l'attente.
                    if (!in_array($response['code'] >> 5, array(2, 4, 5), true)) {
                        $this->nonResponses++;
                        if (hash_equals($request, $bytes)) { $this->echoes++; }
                        continue;
                    }
                    if (!hash_equals($token, $response['token']) || $response['type'] === LocalThingsCoap::TYPE_RST
                        || ($response['type'] === LocalThingsCoap::TYPE_ACK && $response['message_id'] !== $mid)) {
                        continue;
                    }
                    if ($response['type'] === LocalThingsCoap::TYPE_CON) {
                        @stream_socket_sendto($socket, LocalThingsCoap::build(LocalThingsCoap::TYPE_ACK, 0, $response['message_id'], ''), 0, $peer);
                    }
                    $blocks = LocalThingsCoap::optionValues($response, LocalThingsCoap::OPTION_BLOCK2);
                    $blockValue = $blocks ? LocalThingsCoap::uintOption($blocks[0]) : null;
                    if ($blockValue !== null && ($blockValue >> 4) !== $block) {
                        continue;
                    }
                    $this->matched++;
                    $this->stage = 'assemblage Block2';
                    $pinned = $target = $peer;
                    $packet = $response;
                    break;
                }
                if ($packet === null) {
                    throw new RuntimeException(__('Délai CoAP dépassé', __FILE__));
                }
                if (($packet['code'] >> 5) !== 2) {
                    return array('code' => $packet['code'], 'fields' => array());
                }
                $tags = LocalThingsCoap::optionValues($packet, 4);
                $currentTag = $tags ? $tags[0] : null;
                if ($block > 0 && $currentTag !== $etag) {
                    throw new RuntimeException(__('Représentation OCF modifiée entre deux blocs', __FILE__));
                }
                $etag = $currentTag;
                if ($blockValue !== null) {
                    $nextSzx = $blockValue & 7;
                    if ($nextSzx > 6 || ($block > 0 && $nextSzx !== $szx)) {
                        throw new RuntimeException(__('Taille de bloc OCF inattendue', __FILE__));
                    }
                    $szx = $nextSzx;
                } elseif ($block > 0) {
                    throw new RuntimeException(__('Réponse OCF fragmentée incomplète', __FILE__));
                }
                $payload .= $packet['payload'];
                if (strlen($payload) > 65536) {
                    throw new RuntimeException(__('Réponse OCF trop volumineuse', __FILE__));
                }
                if ($blockValue === null || ($blockValue & 8) === 0) {
                    $formats = LocalThingsCoap::optionValues($packet, LocalThingsCoap::OPTION_CONTENT_FORMAT);
                    $format = $formats ? LocalThingsCoap::uintOption($formats[0]) : 60;
                    if (!in_array($format, array(50, 60, 10000), true)) {
                        throw new RuntimeException(__('Format OCF non pris en charge', __FILE__));
                    }
                    $this->stage = 'décodage';
                    $consumed = 0;
                    $decoded = $format === 50 ? json_decode($payload, true, 32) : LocalThingsCbor::decode($payload, $consumed);
                    if (!is_array($decoded) || ($format !== 50 && $consumed !== strlen($payload))) {
                        throw new RuntimeException(__('Contenu OCF invalide', __FILE__));
                    }
                    $summary = $this->summarize($path, $decoded);
                    return array('code' => $packet['code'], 'fields' => $summary);
                }
                if (strlen($packet['payload']) !== (1 << ($szx + 4))) {
                    throw new RuntimeException(__('Bloc OCF incomplet', __FILE__));
                }
            }
            throw new RuntimeException(__('Trop de blocs OCF', __FILE__));
        } finally {
            fclose($socket);
        }
    }

    /** Ne lit que les ressources de provisioning réellement annoncées par la cible. */
    public function inspectProvisioning(callable $logger)
    {
        $result = array();
        if (!$this->provisioningPaths) {
            try {
                $directory = $this->read('/oic/res', array('rt=x.com.samsung.provisioninginfo'), 3.0);
                $logger('info', '[OCF provisioning] répertoire filtré : CoAP '
                    . LocalThingsCoap::formatCode($directory['code']) . ' ' . json_encode($directory['fields']) . $this->counters());
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                $logger('info', '[OCF provisioning] répertoire indisponible ; étape=' . $this->stage . $this->counters());
            }
        }
        foreach ($this->provisioningPaths as $index => $path) {
            LocalThingsDiscovery::checkpoint(true);
            try {
                $response = $this->read($path);
                $result[] = $response['fields'];
                $detail = 'CoAP ' . LocalThingsCoap::formatCode($response['code']) . ' ' . json_encode($response['fields']);
            } catch (LocalThingsDiscoveryCancelled $error) {
                throw $error;
            } catch (Throwable $error) {
                $detail = 'non disponible ; étape=' . $this->stage;
            }
            // L'URI annoncée peut contenir un identifiant : journaliser son rang.
            $logger('info', '[OCF provisioning] ressource #' . ($index + 1) . ' : ' . $detail . $this->counters());
        }
        if (!$this->provisioningPaths) {
            $logger('info', '[OCF provisioning] aucune ressource de provisioning annoncée et exploitable');
        }
        return $result;
    }

    private function summarize($path, $decoded)
    {
        if ($path === '/oic/res') { return $this->directory($decoded); }
        return self::safeFields(in_array($path, $this->provisioningPaths, true) ? '@provisioning' : $path, $decoded);
    }

    /** Résumé borné du répertoire ; les URI et UUID ne quittent pas cette méthode. */
    private function directory($data)
    {
        $containers = array_keys($data) === range(0, count($data) - 1) ? $data : array($data);
        $links = array();
        foreach ($containers as $container) {
            if (!is_array($container)) { continue; }
            $candidates = isset($container['links']) && is_array($container['links'])
                ? $container['links'] : (isset($container['href']) ? array($container) : array());
            foreach ($candidates as $link) {
                if (count($links) >= 256) { throw new RuntimeException(__('Répertoire OCF trop volumineux', __FILE__)); }
                if (is_array($link)) { $links[] = $link; }
            }
        }
        $ports = array();
        $ipv6 = 0;
        foreach ($links as $link) {
            $types = $link['rt'] ?? array();
            $types = is_string($types) ? array($types) : $types;
            $href = $link['href'] ?? '';
            if (is_array($types) && in_array('x.com.samsung.provisioninginfo', $types, true)
                && is_string($href) && strlen($href) <= 160
                && preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+$~D', $href)
                && count($this->provisioningPaths) < 2 && !in_array($href, self::PATHS, true)
                && !in_array($href, $this->provisioningPaths, true)) {
                $this->provisioningPaths[] = $href;
            }
            foreach (array_slice(is_array($link['eps'] ?? null) ? $link['eps'] : array(), 0, 32) as $endpoint) {
                $uri = is_array($endpoint) ? ($endpoint['ep'] ?? '') : '';
                if (!is_string($uri) || strlen($uri) > 512) { continue; }
                $parsed = parse_url($uri);
                if (!$parsed || ($parsed['scheme'] ?? '') !== 'coaps' || isset($parsed['user'])
                    || isset($parsed['query']) || isset($parsed['fragment']) || !in_array($parsed['path'] ?? '', array('', '/'), true)) { continue; }
                $host = $parsed['host'] ?? '';
                if (strpos($host, '[') === 0) { $ipv6++; continue; } // Pas de conversion d'une adresse IPv6 ou de son scope en IPv4.
                if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                    || inet_pton($host) !== inet_pton($this->host)) { continue; }
                $port = $parsed['port'] ?? 5684;
                if (is_int($port) && $port > 0 && $port <= 65535) { $ports[] = $port; }
            }
            $legacy = $link['p'] ?? array();
            if (is_array($legacy) && ($legacy['sec'] ?? false) === true) {
                $port = $link['port'] ?? ($legacy['port'] ?? null);
                if (is_int($port) && $port > 0 && $port <= 65535) { $ports[] = $port; }
            }
        }
        $this->directoryPorts = array_slice(array_values(array_unique($ports)), 0, 8);
        return array('ressources' => count($links), 'ports_dtls' => $this->directoryPorts,
            'endpoints_ipv6_non_pris_en_charge' => $ipv6,
            'ressources_provisioning' => count($this->provisioningPaths));
    }

    /** Liste fermée de champs : aucun UUID, propriétaire, nonce, numéro de série ou credential. */
    public static function safeFields($path, $data)
    {
        if (!is_array($data)) {
            return array();
        }
        $fields = array();
        if ($path === '@provisioning') {
            $prefix = 'x.com.samsung.provisioning.';
            $mask = $data[$prefix . 'otmsupportfeature'] ?? null;
            if (is_int($mask) && $mask >= 0 && $mask <= 0x7fffffff) {
                $fields['otm_support_mask'] = $mask;
                $fields['confirmation_serie_0x4000'] = ($mask & 0x4000) !== 0;
                $fields['confirmation_reset_0x8000'] = ($mask & 0x8000) !== 0;
            }
            $additional = $data[$prefix . 'additionalauthrequired'] ?? null;
            if (is_bool($additional)) { $fields['autorisation_supplementaire'] = $additional; }
            $nonce = $data[$prefix . 'nonce'] ?? null;
            $fields['nonce_present'] = is_string($nonce) && strlen($nonce) > 0;
            $fields['nonce_hex_4_octets'] = is_string($nonce) && preg_match('/^[a-fA-F0-9]{8}$/D', $nonce) === 1;
            return $fields;
        }
        $allowed = $path === '/oic/sec/doxm' ? array('oxms', 'oxmsel', 'sct', 'owned')
            : ($path === '/oic/sec/pstat' ? array('isop', 'cm', 'tm', 'om', 'sm') : array());
        foreach ($allowed as $key) {
            $value = $data[$key] ?? null;
            if (is_bool($value) || (is_int($value) && $value >= 0 && $value <= 65535)) {
                $fields[$key] = $value;
            } elseif (is_array($value) && count($value) <= 16
                && count(array_filter($value, function ($item) { return is_int($item) && $item >= 0 && $item <= 65535; })) === count($value)) {
                $fields[$key] = array_values($value);
            }
        }
        if ($path === '/oic/sec/pstat' && isset($data['dos']['s']) && is_int($data['dos']['s'])
            && $data['dos']['s'] >= 0 && $data['dos']['s'] <= 255) {
            $fields['dos_state'] = $data['dos']['s'];
        }
        if ($path === '/oic/p') {
            foreach (array('mnmo', 'mnfv', 'mnhw') as $key) {
                if (isset($data[$key]) && is_string($data[$key]) && preg_match('/^[a-zA-Z0-9 ._+()\/-]{1,80}$/D', $data[$key])) {
                    $fields[$key] = $data[$key];
                }
            }
        }
        return $fields;
    }

    /**
     * Découverte multicast OCF avec sélection par identité di (upstream #540).
     * Deux piles OCF peuvent partager une IP ; l'unicast /oic/res peut être répondu
     * par la mauvaise pile. Le multicast (224.0.1.187:5683) joint les deux piles ;
     * chaque répondeur est démultiplexé par port source, son /oic/d est lu pour di,
     * et seuls les ports du répondeur dont di correspond sont retenus. di n'est
     * jamais journalisé. Retourne vide si aucun répondeur ne correspond (l'appelant
     * retombe alors sur la découverte unicast existante).
     * @return array<int,int>
     */
    public function discoverPortsForIdentity($expectedDi, callable $logger, $target = '224.0.1.187:5683', $timeout = 3.0)
    {
        $expectedDi = trim((string) $expectedDi);
        if ($expectedDi === '' || strlen($expectedDi) > 255) {
            return array();
        }
        $timeout = max(0.5, min(10.0, (float) $timeout));
        try {
            $responders = $this->multicastResponders($target, $timeout, $expectedDi);
        } catch (LocalThingsDiscoveryCancelled $error) {
            throw $error;
        } catch (Throwable $error) {
            $logger('info', '[OCF multicast] ' . $this->host . ' indisponible ; étape=' . $this->stage);
            return array();
        }
        $ports = self::selectPortsForDi($responders, $expectedDi);
        $logger('info', '[OCF multicast] ' . $this->host . ' : répondeurs=' . count($responders)
            . ' ; di correspondant=' . ($ports ? 'oui' : 'non') . ' ; ports_dtls=' . count($ports));
        return $ports;
    }

    /**
     * Suivi d'adresse DHCP par identité di (upstream #469/#647) : redécouvre l'appareil
     * sur le LAN quelle que soit son IP source (multicast toute IPv4), lit son di et
     * retourne sa nouvelle adresse + ports DTLS si le di correspond. di jamais journalisé.
     * Retourne null si l'appareil n'est pas retrouvé (l'appelant marque alors offline).
     * @return array{ip:string,ports:array<int,int>}|null
     */
    public function discoverHostByDi($expectedDi, callable $logger, $target = '224.0.1.187:5683', $timeout = 4.0)
    {
        $expectedDi = trim((string) $expectedDi);
        if ($expectedDi === '' || strlen($expectedDi) > 255) {
            return null;
        }
        $timeout = max(0.5, min(10.0, (float) $timeout));
        try {
            $responders = $this->multicastResponders($target, $timeout, $expectedDi, true);
        } catch (LocalThingsDiscoveryCancelled $error) {
            throw $error;
        } catch (Throwable $error) {
            $logger('info', '[OCF suivi IP] multicast indisponible ; étape=' . $this->stage);
            return null;
        }
        foreach ($responders as $responder) {
            if ((string) ($responder['di'] ?? '') === $expectedDi && !empty($responder['ip'])) {
                $ports = isset($responder['ports']) ? (array) $responder['ports'] : array();
                $logger('info', '[OCF suivi IP] appareil retrouvé par di ; répondeurs=' . count($responders)
                    . ' ; ports_dtls=' . count($ports));
                return array('ip' => (string) $responder['ip'], 'ports' => $ports);
            }
        }
        $logger('info', '[OCF suivi IP] di non retrouvé ; répondeurs=' . count($responders));
        return null;
    }

    /** Pur : retient les ports du ou des répondeurs dont di correspond exactement. */
    public static function selectPortsForDi(array $responders, $expectedDi)
    {
        $expectedDi = trim((string) $expectedDi);
        $ports = array();
        foreach ($responders as $responder) {
            if (!is_array($responder) || (string) ($responder['di'] ?? '') !== $expectedDi) {
                continue;
            }
            foreach ((array) ($responder['ports'] ?? array()) as $port) {
                $port = (int) $port;
                if ($port > 0 && $port <= 65535) {
                    $ports[$port] = $port;
                }
            }
        }
        return array_values($ports);
    }

    /** Extrait les ports coaps annoncés pour cet hôte (sans effet de bord provisioning). */
    private static function extractCoapsPorts(array $decoded, $host)
    {
        $containers = array_keys($decoded) === range(0, count($decoded) - 1) ? $decoded : array($decoded);
        $links = array();
        foreach ($containers as $container) {
            if (!is_array($container)) { continue; }
            $candidates = isset($container['links']) && is_array($container['links'])
                ? $container['links'] : (isset($container['href']) ? array($container) : array());
            foreach ($candidates as $link) {
                if (count($links) >= 256) { break; }
                if (is_array($link)) { $links[] = $link; }
            }
        }
        $ports = array();
        foreach ($links as $link) {
            foreach (array_slice(is_array($link['eps'] ?? null) ? $link['eps'] : array(), 0, 32) as $endpoint) {
                $uri = is_array($endpoint) ? ($endpoint['ep'] ?? '') : '';
                if (!is_string($uri) || strlen($uri) > 512) { continue; }
                $parsed = parse_url($uri);
                if (!$parsed || ($parsed['scheme'] ?? '') !== 'coaps' || isset($parsed['user'])
                    || isset($parsed['query']) || isset($parsed['fragment'])
                    || !in_array($parsed['path'] ?? '', array('', '/'), true)) { continue; }
                $endpointHost = $parsed['host'] ?? '';
                if (strpos($endpointHost, '[') === 0) { continue; }
                if (filter_var($endpointHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                    || @inet_pton($endpointHost) !== @inet_pton($host)) { continue; }
                $port = $parsed['port'] ?? 5684;
                if (is_int($port) && $port > 0 && $port <= 65535) { $ports[] = $port; }
            }
            $legacy = $link['p'] ?? array();
            if (is_array($legacy) && ($legacy['sec'] ?? false) === true) {
                $port = $link['port'] ?? ($legacy['port'] ?? null);
                if (is_int($port) && $port > 0 && $port <= 65535) { $ports[] = $port; }
            }
        }
        return array_slice(array_values(array_unique($ports)), 0, 8);
    }

    /**
     * Envoie un GET /oic/res multicast et collecte les répertoires de chaque pile
     * répondante (démultiplexage par port source, Block2 par répondeur), puis lit
     * /oic/d de chaque répondeur pour obtenir di. Aucun di n'est journalisé.
     * @return array<int,array{di:string,ports:array<int,int>,port:int}>
     */
    private function multicastResponders($target, $timeout, $expectedDi = '', $anyHost = false)
    {
        $colon = strrpos($target, ':');
        $address = $colon === false ? $target : substr($target, 0, $colon);
        $targetPort = $colon === false ? 5683 : (int) substr($target, $colon + 1);
        $socket = @stream_socket_server('udp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND);
        if (!is_resource($socket)) {
            throw new RuntimeException(__('Service OCF multicast inaccessible', __FILE__));
        }
        stream_set_blocking($socket, false);
        $token = random_bytes(4);
        $deadline = microtime(true) + $timeout;
        $peers = array();
        // RFC 7252 §8.1 : le GET de groupe est NON ; les lectures unicast restent CON.
        $initial = $this->buildGet('oic/res', $token, 0, 6, LocalThingsCoap::TYPE_NON);
        $nextSend = microtime(true) + 1.0;
        try {
            if (@stream_socket_sendto($socket, $initial, 0, $address . ':' . $targetPort) !== strlen($initial)) {
                throw new RuntimeException(__('Envoi CoAP multicast impossible', __FILE__));
            }
            $this->stage = 'collecte multicast';
            while (microtime(true) < $deadline) {
                LocalThingsDiscovery::checkpoint();
                // Retransmission bornée (motif du read() existant) : un datagramme
                // perdu ne doit pas éliminer une pile ; réémet tant qu'aucune pile
                // n'a terminé son répertoire.
                if (microtime(true) >= $nextSend && (!$peers || !$this->allRespondersDone($peers))) {
                    @stream_socket_sendto($socket, $initial, 0, $address . ':' . $targetPort);
                    $nextSend = microtime(true) + 1.0;
                }
                $read = array($socket);
                $write = $except = null;
                if (@stream_select($read, $write, $except, 0, 100000) <= 0) {
                    // Collecter jusqu'au délai : une pile co-localisée peut répondre
                    // tardivement (upstream #540). Sortie anticipée uniquement quand
                    // le di recherché est trouvé (ci-dessous).
                    continue;
                }
                $peer = '';
                $bytes = @stream_socket_recvfrom($socket, 16385, 0, $peer);
                if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 16384) { continue; }
                $peerHost = substr($peer, 0, strrpos($peer, ':'));
                if ($anyHost) {
                    // Suivi DHCP : accepter tout répondeur IPv4 du LAN (upstream #469/#647).
                    if (strpos($peerHost, '[') !== false
                        || filter_var($peerHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { continue; }
                } elseif (strpos($peerHost, '[') !== false || $peerHost !== $this->host) { continue; }
                $peerPort = (int) substr(strrchr($peer, ':'), 1);
                try {
                    $response = LocalThingsCoap::parse($bytes);
                } catch (Throwable $error) {
                    continue;
                }
                if (!in_array($response['code'] >> 5, array(2, 4, 5), true)) { continue; }
                if (!hash_equals($token, $response['token']) || $response['type'] === LocalThingsCoap::TYPE_RST) { continue; }
                if (!isset($peers[$peer])) {
                    $peers[$peer] = array('blocks' => array(), 'next' => 0, 'done' => false,
                        'links' => array(), 'port' => $peerPort, 'ip' => $peerHost);
                }
                if ($response['type'] === LocalThingsCoap::TYPE_ACK && $response['code'] === 0) { continue; }
                if ($response['type'] === LocalThingsCoap::TYPE_CON) {
                    @stream_socket_sendto($socket, LocalThingsCoap::build(LocalThingsCoap::TYPE_ACK, 0, $response['message_id'], ''), 0, $peer);
                }
                if (($response['code'] >> 5) !== 2) {
                    $peers[$peer]['done'] = true;
                    continue;
                }
                $blocks = LocalThingsCoap::optionValues($response, LocalThingsCoap::OPTION_BLOCK2);
                $blockValue = $blocks ? LocalThingsCoap::uintOption($blocks[0]) : null;
                $num = $blockValue === null ? 0 : ($blockValue >> 4);
                $more = $blockValue !== null && ($blockValue & 8) !== 0;
                if ($num !== $peers[$peer]['next'] || $num >= 64) { continue; }
                $peers[$peer]['blocks'][$num] = $response['payload'];
                $peers[$peer]['next'] = $num + 1;
                if ($more) {
                    $next = $this->buildGet('oic/res', $token, $num + 1, 6);
                    @stream_socket_sendto($socket, $next, 0, $peer);
                    continue;
                }
                ksort($peers[$peer]['blocks']);
                $payload = implode('', $peers[$peer]['blocks']);
                $peers[$peer]['done'] = true;
                if (strlen($payload) > 65536) { continue; }
                $formats = LocalThingsCoap::optionValues($response, LocalThingsCoap::OPTION_CONTENT_FORMAT);
                $format = $formats ? LocalThingsCoap::uintOption($formats[0]) : 60;
                $consumed = 0;
                $decoded = null;
                try {
                    $decoded = $format === 50 ? json_decode($payload, true, 32) : LocalThingsCbor::decode($payload, $consumed);
                } catch (Throwable $error) {
                    $decoded = null;
                }
                if (is_array($decoded)) {
                    $peers[$peer]['links'] = $decoded;
                    // Lire di dès que le répertoire est complet ; sortie anticipée
                    // si le di recherché est trouvé, sinon collecte jusqu'au délai.
                    $peers[$peer]['di'] = $this->readDiUnicast($peerPort, min(2.0, $timeout), $peerHost);
                    if ($expectedDi !== '' && $peers[$peer]['di'] === $expectedDi) { break; }
                }
            }
            $this->stage = 'identité par répondeur';
            $responders = array();
            foreach ($peers as $state) {
                if (!$state['links']) { continue; }
                $responderHost = $anyHost ? $state['ip'] : $this->host;
                $ports = self::extractCoapsPorts($state['links'], $responderHost);
                $di = array_key_exists('di', $state) ? $state['di'] : $this->readDiUnicast($state['port'], min(2.0, $timeout), $responderHost);
                $responders[] = array('di' => $di, 'ports' => $ports, 'port' => $state['port'], 'ip' => $responderHost);
            }
            return $responders;
        } finally {
            fclose($socket);
        }
    }

    private function allRespondersDone(array $peers)
    {
        foreach ($peers as $state) {
            if (!$state['done']) { return false; }
        }
        return true;
    }

    /** Construit un GET avec URI-Path et Block2. */
    private function buildGet($path, $token, $blockNum, $szx, $type = LocalThingsCoap::TYPE_CON)
    {
        $options = array();
        foreach (explode('/', trim($path, '/')) as $segment) {
            $options[] = array(LocalThingsCoap::OPTION_URI_PATH, $segment);
        }
        $options[] = array(LocalThingsCoap::OPTION_BLOCK2, LocalThingsCoap::blockValue($blockNum, false, $szx));
        return LocalThingsCoap::build($type, LocalThingsCoap::METHOD_GET, random_int(0, 65535), $token, $options);
    }

    /** Lit /oic/d en unicast vers un port répondeur et retourne di (usage interne, jamais journalisé). */
    private function readDiUnicast($port, $timeout, $host = null)
    {
        $targetHost = $host === null ? $this->host : $host;
        $socket = @stream_socket_server('udp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND);
        if (!is_resource($socket)) { return ''; }
        stream_set_blocking($socket, false);
        $target = $targetHost . ':' . (int) $port;
        $token = random_bytes(4);
        $deadline = microtime(true) + max(0.2, min(3.0, $timeout));
        $payload = '';
        $next = 0;
        try {
            $request = $this->buildGet('oic/d', $token, 0, 6);
            if (@stream_socket_sendto($socket, $request, 0, $target) !== strlen($request)) { return ''; }
            $nextSend = microtime(true) + 1.0;
            while (microtime(true) < $deadline) {
                LocalThingsDiscovery::checkpoint();
                if (microtime(true) >= $nextSend) {
                    @stream_socket_sendto($socket, $request, 0, $target);
                    $nextSend = microtime(true) + 1.0;
                }
                $read = array($socket);
                $write = $except = null;
                if (@stream_select($read, $write, $except, 0, 100000) <= 0) { continue; }
                $peer = '';
                $bytes = @stream_socket_recvfrom($socket, 16385, 0, $peer);
                if (!is_string($bytes) || $bytes === '' || substr($peer, 0, strrpos($peer, ':')) !== $targetHost) { continue; }
                try {
                    $response = LocalThingsCoap::parse($bytes);
                } catch (Throwable $error) {
                    continue;
                }
                if (!in_array($response['code'] >> 5, array(2, 4, 5), true)
                    || !hash_equals($token, $response['token']) || $response['type'] === LocalThingsCoap::TYPE_RST) { continue; }
                if ($response['type'] === LocalThingsCoap::TYPE_ACK && $response['code'] === 0) { continue; }
                if ($response['type'] === LocalThingsCoap::TYPE_CON) {
                    @stream_socket_sendto($socket, LocalThingsCoap::build(LocalThingsCoap::TYPE_ACK, 0, $response['message_id'], ''), 0, $peer);
                }
                if (($response['code'] >> 5) !== 2) { return ''; }
                $blocks = LocalThingsCoap::optionValues($response, LocalThingsCoap::OPTION_BLOCK2);
                $blockValue = $blocks ? LocalThingsCoap::uintOption($blocks[0]) : null;
                $num = $blockValue === null ? 0 : ($blockValue >> 4);
                $more = $blockValue !== null && ($blockValue & 8) !== 0;
                if ($num !== $next || $num >= 16) { continue; }
                $payload .= $response['payload'];
                $next = $num + 1;
                if (strlen($payload) > 16384) { return ''; }
                if ($more) {
                    $request = $this->buildGet('oic/d', $token, $num + 1, 6);
                    @stream_socket_sendto($socket, $request, 0, $target);
                    $nextSend = microtime(true) + 1.0;
                    continue;
                }
                $consumed = 0;
                $decoded = null;
                try {
                    $decoded = LocalThingsCbor::decode($payload, $consumed);
                } catch (Throwable $error) {
                    $decoded = json_decode($payload, true, 32);
                }
                return is_array($decoded) ? trim((string) ($decoded['di'] ?? '')) : '';
            }
            return '';
        } finally {
            fclose($socket);
        }
    }
}
