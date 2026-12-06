<?php

/**
 * Stocke l'autorité LocalThings et génère les certificats clients par appareil.
 */
class LocalThingsCertificateStore
{
    private const SAMSUNG_CLOUD_HOST = 'connect-v2.samsungiotcloud.com';
    private const DEFAULT_BUNDLE_URL = 'https://raw.githubusercontent.com/brayStorm/samsung-appliance-token/72c2a947363c6b50dee3e071a7b87a5784b7dc0c/cert.pem';
    private const DEFAULT_BUNDLE_SHA256 = 'eaf6f4cd10e79d8dae437ad9db31a839e5ecacd84f5fb3d220f73954d06aa67d';
    private const MAX_BUNDLE_SIZE = 524288;
    private const CERTIFICATE_ACCESS_TTL = 600;

    /**
     * Profils de certificat client essayés par le diagnostic comparatif.
     *
     * `ac14k_m` signe la feuille avec l'autorité installée et lui adjoint la
     * chaîne remontée. `self_signed` signe la feuille avec sa propre clé : la
     * documentation de SmartThings-Local indique que l'appareil tested compare
     * l'identifiant porté par le sujet sans valider le signataire. Aucun de
     * ces profils n'est présumé correct pour un modèle non testé.
     */
    public const PROFILE_AC14K_M = 'ac14k_m';
    public const PROFILE_SELF_SIGNED = 'self_signed';

    private $root;
    private $certificateDirectory;
    private $deviceDirectory;
    private $caCertificatePath;
    private $caKeyPath;
    private $uuidPath;
    private $logger;

    /**
     * Initialise l'arborescence privée des certificats.
     *
     * @param string $dataDirectory Répertoire persistant du plugin.
     * @param callable|null $logger Journaliseur facultatif.
     * @throws InvalidArgumentException Lorsque le chemin est vide.
     */
    public function __construct($dataDirectory, $logger = null)
    {
        $this->root = rtrim((string) $dataDirectory, '/');
        if ($this->root === '') {
            throw new InvalidArgumentException(__('Répertoire de certificats invalide', __FILE__));
        }
        $this->certificateDirectory = $this->root . '/certificates';
        $this->deviceDirectory = $this->root . '/devices';
        $this->caCertificatePath = $this->certificateDirectory . '/ca-chain.pem';
        $this->caKeyPath = $this->certificateDirectory . '/ca.key';
        $this->uuidPath = $this->certificateDirectory . '/samsung-cloud.uuid';
        $this->logger = is_callable($logger) ? $logger : null;
        $this->ensureDirectory($this->root);
        $this->ensureDirectory($this->certificateDirectory);
        $this->ensureDirectory($this->deviceDirectory);
    }

    /** Record a successful protected read with the normal certificate profile. */
    public function rememberCertificateAccess($host, $port)
    {
        $path = $this->certificateAccessPath($host, $port);
        if ($path === '' || !is_file($this->caCertificatePath)) { return false; }
        $fingerprint = hash_file('sha256', $this->caCertificatePath);
        if (!is_string($fingerprint)) { return false; }
        $payload = json_encode(array('version' => 1, 'host' => $host, 'port' => (int) $port,
            'verified_at' => time(), 'ca_sha256' => $fingerprint));
        if (!is_string($payload)) { return false; }
        $temporary = tempnam($this->certificateDirectory, '.access-');
        if ($temporary === false) { return false; }
        try {
            return chmod($temporary, 0600)
                && file_put_contents($temporary, $payload) === strlen($payload)
                && rename($temporary, $path);
        } finally {
            if (is_file($temporary)) { unlink($temporary); }
        }
    }

    /** A recent certificate success permits skipping the disruptive PSK preflight. */
    public function hasRecentCertificateAccess($host, $port)
    {
        $path = $this->certificateAccessPath($host, $port);
        if ($path === '' || !is_file($path) || !is_file($this->caCertificatePath)) { return false; }
        $proof = json_decode((string) file_get_contents($path), true);
        if (!is_array($proof) || ($proof['version'] ?? null) !== 1
            || ($proof['host'] ?? null) !== $host || ($proof['port'] ?? null) !== (int) $port
            || !is_int($proof['verified_at'] ?? null)
            || $proof['verified_at'] > time() || time() - $proof['verified_at'] >= self::CERTIFICATE_ACCESS_TTL
            || !is_string($proof['ca_sha256'] ?? null)) { return false; }
        $fingerprint = hash_file('sha256', $this->caCertificatePath);
        return is_string($fingerprint) && hash_equals($fingerprint, $proof['ca_sha256']);
    }

    /** Invalidate previous evidence before a fresh comparison. */
    public function clearCertificateAccess($host, $port)
    {
        $path = $this->certificateAccessPath($host, $port);
        if ($path !== '' && is_file($path)) { unlink($path); }
    }

    private function certificateAccessPath($host, $port)
    {
        if (!is_string($host) || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || (int) $port < 1 || (int) $port > 65535) { return ''; }
        return $this->certificateDirectory . '/access-' . hash('sha256', $host . ':' . (int) $port) . '.json';
    }

    /**
     * Vérifie la présence et la cohérence de l'autorité de certification.
     *
     * @return bool
     */
    public function isConfigured()
    {
        if (!is_file($this->caCertificatePath) || !is_file($this->caKeyPath)) {
            return false;
        }
        try {
            $certificate = $this->firstCertificate((string) file_get_contents($this->caCertificatePath));
            $key = openssl_pkey_get_private((string) file_get_contents($this->caKeyPath));
            return $certificate !== null
                && $key !== false
                && openssl_x509_check_private_key($certificate, $key);
        } catch (Exception $exception) {
            return false;
        }
    }

    /**
     * Retourne les informations publiques de l'autorité installée.
     *
     * @return array<string,mixed>
     */
    public function status()
    {
        $result = array(
            'configured' => false,
            'fingerprint' => '',
            'subject' => '',
            'expires' => '',
            'uuid' => '',
        );
        if (!$this->isConfigured()) {
            return $result;
        }
        try {
            $certificate = $this->firstCertificate((string) file_get_contents($this->caCertificatePath));
            $parsed = openssl_x509_parse($certificate, false);
            if (!is_array($parsed)) {
                throw new RuntimeException(__('Lecture du certificat impossible', __FILE__));
            }
            $fingerprint = openssl_x509_fingerprint($certificate, 'sha256');
            $subjectParts = array();
            foreach (($parsed['subject'] ?? array()) as $key => $value) {
                $subjectParts[] = $key . '=' . $value;
            }
            $result['configured'] = true;
            $result['fingerprint'] = strtoupper(implode(':', str_split((string) $fingerprint, 2)));
            $result['subject'] = implode(', ', $subjectParts);
            $result['expires'] = isset($parsed['validTo_time_t'])
                ? gmdate('c', (int) $parsed['validTo_time_t'])
                : '';
            if (is_file($this->uuidPath)) {
                $uuid = trim((string) file_get_contents($this->uuidPath));
                if (self::isUuid($uuid)) {
                    $result['uuid'] = strtolower($uuid);
                }
            }
        } catch (Exception $exception) {
            $result['error'] = $exception->getMessage();
        }
        return $result;
    }

    /**
     * Valide puis installe atomiquement une chaîne et sa clé privée RSA.
     *
     * @param string $certificatePem Chaîne de certificats PEM.
     * @param string $privateKeyPem Clé privée PEM.
     * @return array<string,mixed> Nouvel état du magasin.
     */
    public function install($certificatePem, $privateKeyPem)
    {
        $certificatePem = (string) $certificatePem;
        $privateKeyPem = (string) $privateKeyPem;
        if (strlen($certificatePem) > self::MAX_BUNDLE_SIZE || strlen($privateKeyPem) > self::MAX_BUNDLE_SIZE) {
            throw new InvalidArgumentException(__('Matériel PEM trop volumineux', __FILE__));
        }
        $certificates = $this->certificateBlocks($certificatePem);
        $keys = $this->privateKeyBlocks($privateKeyPem);
        if (count($certificates) === 0) {
            throw new InvalidArgumentException(__('Aucun certificat PEM trouvé', __FILE__));
        }
        if (count($keys) !== 1) {
            throw new InvalidArgumentException(__('La clé privée PEM est absente ou ambiguë', __FILE__));
        }

        $certificate = openssl_x509_read($certificates[0]);
        $key = openssl_pkey_get_private($keys[0]);
        if ($certificate === false || $key === false) {
            throw new InvalidArgumentException(__('Certificat ou clé privée invalide', __FILE__));
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new InvalidArgumentException(__('Le profil Samsung exige une clé privée RSA', __FILE__));
        }
        if (!openssl_x509_check_private_key($certificate, $key)) {
            throw new InvalidArgumentException(__('Le certificat et la clé privée ne correspondent pas', __FILE__));
        }

        $chain = implode("\n", array_map('trim', $certificates)) . "\n";
        $normalizedKey = trim($keys[0]) . "\n";
        $this->atomicWrite($this->caCertificatePath, $chain, 0600);
        $this->atomicWrite($this->caKeyPath, $normalizedKey, 0600);
        $this->removeGeneratedLeaves();
        return $this->status();
    }

    /**
     * Installe un bundle PEM contenant certificats et clé privée.
     *
     * @param string $bundle Bundle PEM complet.
     * @return array<string,mixed> Nouvel état du magasin.
     */
    public function installBundle($bundle)
    {
        $bundle = (string) $bundle;
        if (strlen($bundle) > self::MAX_BUNDLE_SIZE) {
            throw new InvalidArgumentException(__('Le bundle est anormalement volumineux', __FILE__));
        }
        $certificates = $this->certificateBlocks($bundle);
        $keys = $this->privateKeyBlocks($bundle);
        if (count($certificates) === 0 || count($keys) !== 1) {
            throw new InvalidArgumentException(__('Le bundle doit contenir une clé privée et au moins un certificat', __FILE__));
        }
        return $this->install(implode("\n", $certificates), $keys[0]);
    }

    /**
     * Télécharge puis installe le bundle communautaire de certificats.
     *
     * @param string $sourceUrl URL HTTPS du bundle.
     * @return array<string,mixed> Nouvel état du magasin.
     */
    public function bootstrap($sourceUrl = self::DEFAULT_BUNDLE_URL)
    {
        $sourceUrl = trim((string) $sourceUrl);
        if (stripos($sourceUrl, 'https://') !== 0) {
            throw new InvalidArgumentException(__('La source du bundle doit utiliser HTTPS', __FILE__));
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException(__('L’extension PHP cURL est nécessaire', __FILE__));
        }
        $buffer = '';
        $curl = curl_init($sourceUrl);
        curl_setopt_array($curl, array(
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_USERAGENT => 'Jeedom-LocalThings/0.2',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$buffer) {
                if (strlen($buffer) + strlen($chunk) > self::MAX_BUNDLE_SIZE) {
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ));
        $success = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        unset($curl);
        if ($success !== true || $status !== 200) {
            throw new RuntimeException(
                __('Téléchargement du bundle impossible', __FILE__)
                . ($status > 0 ? ' (HTTP ' . $status . ')' : '')
                . ($error !== '' ? ' : ' . $error : '')
            );
        }
        if (
            $sourceUrl === self::DEFAULT_BUNDLE_URL
            && !hash_equals(self::DEFAULT_BUNDLE_SHA256, hash('sha256', $buffer))
        ) {
            throw new RuntimeException(__('L’empreinte du bundle communautaire est invalide', __FILE__));
        }
        return $this->installBundle($buffer);
    }

    /**
     * Obtient l'UUID attendu dans les certificats clients Samsung.
     *
     * @return string UUID Samsung normalisé.
     */
    public function samsungUuid()
    {
        if (is_file($this->uuidPath)) {
            $cached = trim((string) file_get_contents($this->uuidPath));
            if (self::isUuid($cached)) {
                return strtolower($cached);
            }
        }
        try {
            $certificates = $this->samsungPeerCertificates(true);
        } catch (Exception $exception) {
            $this->log(
                'warning',
                __('La validation TLS du certificat Samsung a échoué ; nouvelle tentative en mode compatible sans validation : ', __FILE__)
                . $exception->getMessage()
            );
            $certificates = $this->samsungPeerCertificates(false);
        }

        $subjects = array();
        foreach ($certificates as $certificate) {
            // short_names=false returns "organizationalUnitName", not "OU".
            $parsed = openssl_x509_parse($certificate, false);
            if (!is_array($parsed)) {
                continue;
            }
            $uuid = self::extractSamsungUuid($parsed);
            if ($uuid !== '') {
                $this->atomicWrite($this->uuidPath, $uuid . "\n", 0600);
                return $uuid;
            }
            $subject = self::subjectSummary($parsed);
            if ($subject !== '') {
                $subjects[] = $subject;
            }
        }
        $message = __('UUID Samsung absent du certificat de passerelle', __FILE__);
        if (count($subjects) > 0) {
            $message .= ' ' . sprintf(
                __('(sujets reçus : %s)', __FILE__),
                implode(' | ', array_unique($subjects))
            );
        }
        throw new RuntimeException($message);
    }

    /**
     * Lit la chaîne de certificats présentée par la passerelle Samsung.
     *
     * @param bool $verifyPeer Active la validation de la chaîne et du nom TLS.
     * @return array<int,mixed> Ressources de certificats OpenSSL.
     */
    private function samsungPeerCertificates($verifyPeer)
    {
        $context = stream_context_create(array(
            'ssl' => array(
                'capture_peer_cert' => true,
                'capture_peer_cert_chain' => true,
                'verify_peer' => (bool) $verifyPeer,
                'verify_peer_name' => (bool) $verifyPeer,
                'allow_self_signed' => false,
                'SNI_enabled' => true,
                'peer_name' => self::SAMSUNG_CLOUD_HOST,
            ),
        ));
        $errno = 0;
        $error = '';
        if (function_exists('error_clear_last')) {
            error_clear_last();
        }
        $stream = @stream_socket_client(
            'ssl://' . self::SAMSUNG_CLOUD_HOST . ':443',
            $errno,
            $error,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($stream)) {
            $lastError = error_get_last();
            if ($error === '' && is_array($lastError) && !empty($lastError['message'])) {
                $error = (string) $lastError['message'];
            }
            throw new RuntimeException(
                __('Lecture du certificat Samsung impossible', __FILE__)
                . ($error !== '' ? ' : ' . $error : '')
            );
        }
        $parameters = stream_context_get_params($stream);
        fclose($stream);
        $sslOptions = $parameters['options']['ssl'] ?? array();
        $certificates = array();
        if (isset($sslOptions['peer_certificate'])) {
            $certificates[] = $sslOptions['peer_certificate'];
        }
        foreach (($sslOptions['peer_certificate_chain'] ?? array()) as $certificate) {
            $certificates[] = $certificate;
        }
        if (count($certificates) === 0) {
            throw new RuntimeException(__('Certificat Samsung distant absent', __FILE__));
        }
        return $certificates;
    }

    /**
     * Extrait un UUID Samsung d'un certificat déjà analysé par OpenSSL.
     *
     * @param array<string,mixed> $parsedCertificate Certificat analysé.
     * @return string UUID normalisé, ou chaîne vide.
     */
    public static function extractSamsungUuid(array $parsedCertificate)
    {
        $values = array();
        $subject = $parsedCertificate['subject'] ?? array();
        foreach ((array) $subject as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            if (!in_array($normalizedKey, array('ou', 'organizationalunitname', 'cn', 'commonname'), true)) {
                continue;
            }
            foreach (self::scalarValues($value) as $item) {
                $values[] = $item;
            }
        }
        if (isset($parsedCertificate['name'])) {
            $values[] = (string) $parsedCertificate['name'];
        }

        foreach ($values as $value) {
            if (
                preg_match('/(?:urn:)?uuid\s*[:=]\s*([0-9a-f-]{36})/i', (string) $value, $matches)
                && self::isUuid($matches[1])
            ) {
                return strtolower($matches[1]);
            }
        }
        return '';
    }

    /**
     * Retourne ou génère un certificat client propre à un appareil.
     *
     * @param string $deviceId Identifiant stable de l'appareil.
     * @return array{0:string,1:string} Chemins du certificat complet et de la clé.
     */
    public function mintLeaf($deviceId)
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException(__('Les certificats LocalThings ne sont pas configurés', __FILE__));
        }
        $safeId = substr(hash('sha256', (string) $deviceId), 0, 24);
        $directory = $this->deviceDirectory . '/' . $safeId;
        $certificatePath = $directory . '/client-fullchain.pem';
        $keyPath = $directory . '/client.key';
        if ($this->validLeafPair($certificatePath, $keyPath)) {
            return array($certificatePath, $keyPath);
        }

        $uuid = $this->samsungUuid();
        $caPem = (string) file_get_contents($this->caCertificatePath);
        $caCertificate = $this->firstCertificate($caPem);
        $caKey = openssl_pkey_get_private((string) file_get_contents($this->caKeyPath));
        if ($caCertificate === null || $caKey === false) {
            throw new RuntimeException(__('Autorité de certification LocalThings invalide', __FILE__));
        }
        $leafKey = openssl_pkey_new(array(
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ));
        if ($leafKey === false) {
            throw new RuntimeException(__('Création de la clé cliente impossible', __FILE__));
        }
        $distinguishedName = array(
            'countryName' => 'KR',
            'organizationName' => 'Samsung Electronics',
            'organizationalUnitName' => 'uuid:' . $uuid,
            'commonName' => 'urn:uuid:' . $uuid,
        );
        $csr = openssl_csr_new($distinguishedName, $leafKey, array('digest_alg' => 'sha256'));
        if ($csr === false) {
            throw new RuntimeException(__('Création de la requête de certificat impossible', __FILE__));
        }
        $serial = random_int(1, 0x7FFFFFFF);
        $leafCertificate = openssl_csr_sign(
            $csr,
            $caCertificate,
            $caKey,
            3650,
            array('digest_alg' => 'sha256'),
            $serial
        );
        if ($leafCertificate === false) {
            throw new RuntimeException(__('Signature du certificat client impossible', __FILE__));
        }
        $leafPem = '';
        $leafKeyPem = '';
        if (!openssl_x509_export($leafCertificate, $leafPem) || !openssl_pkey_export($leafKey, $leafKeyPem)) {
            throw new RuntimeException(__('Export du certificat client impossible', __FILE__));
        }
        $this->ensureDirectory($directory);
        $this->atomicWrite($certificatePath, trim($leafPem) . "\n" . ltrim($caPem), 0600);
        $this->atomicWrite($keyPath, trim($leafKeyPem) . "\n", 0600);
        return array($certificatePath, $keyPath);
    }

    /**
     * Retourne ou génère un certificat client pour un profil d'authentification.
     *
     * Le profil `ac14k_m` reproduit la feuille actuelle : signature par
     * l'autorité installée et chaîne complète. Le profil `self_signed` signe la
     * feuille avec sa propre clé et n'embarque qu'un seul certificat, sans
     * autorité : c'est la recette par défaut de SmartThings-Local. Les
     * appareils testés autorisent par l'identifiant du sujet sans valider le
     * signataire. Le choix du profil revient au diagnostic, jamais à la
     * production.
     *
     * @param string $deviceId Identifiant stable de l'appareil.
     * @param string $profile Profil demandé.
     * @return array{0:string,1:string,2:string} Certificat, chaîne et clé.
     */
    public function mintLeafForProfile($deviceId, $profile = self::PROFILE_AC14K_M)
    {
        $profile = (string) $profile;
        if (!in_array($profile, array(self::PROFILE_AC14K_M, self::PROFILE_SELF_SIGNED), true)) {
            throw new InvalidArgumentException(__('Profil de certificat inconnu', __FILE__) . $profile);
        }
        if ($profile === self::PROFILE_AC14K_M) {
            list($certificatePath, $keyPath) = $this->mintLeaf($deviceId);
            return array($certificatePath, $this->caCertificatePath(), $keyPath);
        }
        if (!$this->isConfigured()) {
            // L'identité Samsung reste nécessaire : seul le signataire change.
            throw new RuntimeException(__('Les certificats LocalThings ne sont pas configurés', __FILE__));
        }
        $safeId = substr(hash('sha256', 'self-signed:' . (string) $deviceId), 0, 24);
        $directory = $this->deviceDirectory . '/' . $safeId;
        $certificatePath = $directory . '/client-fullchain.pem';
        $keyPath = $directory . '/client.key';
        if ($this->validLeafPair($certificatePath, $keyPath, true) && $this->isSelfSigned($certificatePath)) {
            return array($certificatePath, '', $keyPath);
        }
        $this->ensureDirectory($directory);
        $uuid = $this->samsungUuid();
        $this->mintSelfSignedLeaf($directory, $uuid);
        if (!$this->validLeafPair($certificatePath, $keyPath, true)) {
            throw new RuntimeException(__('Le certificat autosigné généré est incohérent', __FILE__));
        }
        return array($certificatePath, '', $keyPath);
    }

    /**
     * Génère une feuille autosignée portant l'identifiant Samsung.
     *
     * PHP refuse d'utiliser une CSR comme autorité (`openssl_csr_sign` attend un
     * certificat), la signature est donc confiée au binaire OpenSSL, déjà
     * exigé par le transport DTLS.
     *
     * @param string $directory Répertoire privé de l'appareil.
     * @param string $uuid Identifiant Samsung à porter dans le sujet.
     * @return void
     */
    private function mintSelfSignedLeaf($directory, $uuid)
    {
        $openssl = $this->opensslBinary();
        $keyPath = $directory . '/client.key';
        $certificatePath = $directory . '/client-fullchain.pem';
        $subject = '/C=KR/O=Samsung Electronics/OU=uuid:' . $uuid . '/CN=urn:uuid:' . $uuid;
        $command = escapeshellarg($openssl) . ' req -new -x509 -newkey rsa:2048 -nodes -sha256'
            . ' -days 3650 -subj ' . escapeshellarg($subject)
            . ' -addext ' . escapeshellarg('subjectAltName=URI:urn:uuid:' . $uuid)
            . ' -addext ' . escapeshellarg('basicConstraints=CA:FALSE')
            . ' -addext ' . escapeshellarg('keyUsage=digitalSignature,keyEncipherment')
            . ' -addext ' . escapeshellarg('extendedKeyUsage=clientAuth')
            . ' -keyout ' . escapeshellarg($keyPath)
            . ' -out ' . escapeshellarg($certificatePath) . ' 2>&1';
        $output = array();
        $status = 1;
        exec($command, $output, $status);
        if ($status !== 0 || !is_file($certificatePath) || !is_file($keyPath)) {
            throw new RuntimeException(
                __('Génération du certificat autosigné impossible', __FILE__)
                . ' (openssl ' . $status . ')'
            );
        }
        @chmod($keyPath, 0600);
        @chmod($certificatePath, 0600);
    }

    /**
     * Localise un binaire OpenSSL pour la génération des certificats.
     *
     * @return string Chemin exécutable.
     */
    private function opensslBinary()
    {
        $configured = '';
        if (class_exists('config')) {
            $configured = trim((string) config::byKey('openssl_path', 'localthings', ''));
        }
        foreach (array($configured, '/usr/bin/openssl', '/usr/local/bin/openssl', '/opt/homebrew/bin/openssl') as $candidate) {
            if ($candidate !== '' && is_executable($candidate)) {
                return $candidate;
            }
        }
        throw new RuntimeException(__('Exécutable OpenSSL introuvable', __FILE__));
    }

    /**
     * Indique si une chaîne PEM ne contient qu'un certificat autosigné.
     *
     * @param string $path Chemin du certificat.
     * @return bool
     */
    private function isSelfSigned($path)
    {
        $certificate = $this->firstCertificate((string) file_get_contents($path));
        if ($certificate === null) {
            return false;
        }
        $parsed = openssl_x509_parse($certificate, false);
        if (!is_array($parsed)) {
            return false;
        }
        // Sans chaîne, un signataire distinct du sujet prouverait une feuille
        // signée par une autorité : la comparaison des noms reste le critère.
        $subject = self::subjectSummary($parsed['subject'] ?? array());
        $issuer = self::subjectSummary($parsed['issuer'] ?? array());
        return $subject !== '' && $subject === $issuer;
    }

    /**
     * Retourne le chemin de la chaîne de l'autorité installée.
     *
     * @return string
     */
    public function caCertificatePath()
    {
        return $this->caCertificatePath;
    }

    /**
     * Retourne le répertoire racine du magasin.
     *
     * @return string
     */
    public function dataDirectory()
    {
        return $this->root;
    }

    /**
     * Vérifie qu'une paire cliente est cohérente et encore valide.
     *
     * @param string $certificatePath Chemin du certificat.
     * @param string $keyPath Chemin de la clé privée.
     * @param bool $selfSigned Attend une feuille engageant sa propre clé plutôt
     *        qu'une feuille signée par l'autorité installée.
     * @return bool
     */
    private function validLeafPair($certificatePath, $keyPath, $selfSigned = false)
    {
        if (!is_file($certificatePath) || !is_file($keyPath)) {
            return false;
        }
        $certificate = $this->firstCertificate((string) file_get_contents($certificatePath));
        $key = openssl_pkey_get_private((string) file_get_contents($keyPath));
        if ($certificate === null || $key === false || !openssl_x509_check_private_key($certificate, $key)) {
            return false;
        }
        $parsed = openssl_x509_parse($certificate);
        if (
            !is_array($parsed)
            || (isset($parsed['validFrom_time_t']) && (int) $parsed['validFrom_time_t'] > time())
            || (isset($parsed['validTo_time_t']) && (int) $parsed['validTo_time_t'] <= time() + 86400)
        ) {
            return false;
        }
        if ($selfSigned) {
            // Une feuille autosignée ne peut pas être validée contre l'autorité
            // installée : c'est précisément ce qui distingue ce profil. La
            // vérification exige la clé publique, extraite de la clé privée.
            $details = openssl_pkey_get_details($key);
            $publicKey = is_array($details) && isset($details['key'])
                ? openssl_pkey_get_public($details['key'])
                : false;
            return $publicKey !== false && openssl_x509_verify($certificate, $publicKey) === 1;
        }
        $authority = $this->firstCertificate((string) file_get_contents($this->caCertificatePath));
        if ($authority === null) {
            return false;
        }
        $authorityKey = openssl_pkey_get_public($authority);
        return $authorityKey !== false && openssl_x509_verify($certificate, $authorityKey) === 1;
    }

    /**
     * Supprime les certificats clients dérivés après changement d'autorité.
     *
     * @return void
     */
    private function removeGeneratedLeaves()
    {
        if (!is_dir($this->deviceDirectory)) {
            return;
        }
        foreach (glob($this->deviceDirectory . '/*') ?: array() as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            @unlink($directory . '/client-fullchain.pem');
            @unlink($directory . '/client.key');
            @rmdir($directory);
        }
    }

    /**
     * Extrait les blocs de certificats d'un contenu PEM.
     *
     * @param string $value Contenu PEM.
     * @return string[]
     */
    private function certificateBlocks($value)
    {
        preg_match_all(
            '/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s',
            (string) $value,
            $matches
        );
        return $matches[0] ?? array();
    }

    /**
     * Extrait les blocs de clés privées d'un contenu PEM.
     *
     * @param string $value Contenu PEM.
     * @return string[]
     */
    private function privateKeyBlocks($value)
    {
        preg_match_all(
            '/-----BEGIN (?:RSA |EC |ENCRYPTED )?PRIVATE KEY-----.*?-----END (?:RSA |EC |ENCRYPTED )?PRIVATE KEY-----/s',
            (string) $value,
            $matches
        );
        return $matches[0] ?? array();
    }

    /**
     * Lit le premier certificat d'une chaîne PEM.
     *
     * @param string $value Contenu PEM.
     * @return mixed Certificat OpenSSL ou `null`.
     */
    private function firstCertificate($value)
    {
        $blocks = $this->certificateBlocks($value);
        if (count($blocks) === 0) {
            return null;
        }
        $certificate = openssl_x509_read($blocks[0]);
        return $certificate === false ? null : $certificate;
    }

    /**
     * Remplace un fichier de manière atomique avec les permissions demandées.
     *
     * @param string $path Destination.
     * @param string $data Contenu binaire.
     * @param int $mode Permissions Unix.
     * @return void
     */
    private function atomicWrite($path, $data, $mode)
    {
        $directory = dirname($path);
        $this->ensureDirectory($directory);
        $temporary = tempnam($directory, '.localthings-');
        if ($temporary === false) {
            throw new RuntimeException(__('Création du fichier temporaire impossible', __FILE__));
        }
        $handle = fopen($temporary, 'wb');
        if (!is_resource($handle)) {
            @unlink($temporary);
            throw new RuntimeException(__('Ouverture du fichier temporaire impossible', __FILE__));
        }
        $written = fwrite($handle, $data);
        fflush($handle);
        fclose($handle);
        if ($written !== strlen($data)) {
            @unlink($temporary);
            throw new RuntimeException(__('Écriture du fichier incomplète', __FILE__));
        }
        @chmod($temporary, $mode);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException(__('Installation atomique du fichier impossible', __FILE__));
        }
        @chmod($path, $mode);
    }

    /**
     * Crée un répertoire privé s'il n'existe pas.
     *
     * @param string $path Chemin à créer.
     * @return void
     */
    private function ensureDirectory($path)
    {
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException(__('Création du répertoire impossible : ', __FILE__) . $path);
        }
        @chmod($path, 0700);
    }

    /**
     * Formate le sujet d'un certificat pour le diagnostic.
     *
     * @param array<string,mixed> $parsedCertificate Certificat analysé.
     * @return string
     */
    private static function subjectSummary(array $parsedCertificate)
    {
        $parts = array();
        foreach (($parsedCertificate['subject'] ?? array()) as $key => $value) {
            foreach (self::scalarValues($value) as $item) {
                $parts[] = (string) $key . '=' . $item;
            }
        }
        return implode(', ', $parts);
    }

    /**
     * Aplatit récursivement une valeur OpenSSL en chaînes scalaires.
     *
     * @param mixed $value Valeur à aplatir.
     * @return string[]
     */
    private static function scalarValues($value)
    {
        if (!is_array($value)) {
            return array((string) $value);
        }
        $values = array();
        foreach ($value as $item) {
            foreach (self::scalarValues($item) as $scalar) {
                $values[] = $scalar;
            }
        }
        return $values;
    }

    /**
     * Vérifie qu'une chaîne est un UUID RFC 4122.
     *
     * @param string $value Valeur à vérifier.
     * @return bool
     */
    private static function isUuid($value)
    {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            (string) $value
        ) === 1;
    }

    /**
     * Transmet un message au journaliseur fourni par Jeedom.
     *
     * @param string $level Niveau de journalisation.
     * @param string $message Message à écrire.
     * @return void
     */
    private function log($level, $message)
    {
        if ($this->logger !== null) {
            call_user_func($this->logger, $level, $message);
        }
    }
}

/**
 * Relais de datagrammes chiffrés : certains appareils répondent depuis un port
 * différent du port contacté. OpenSSL conserve un pair fixe sur la boucle locale.
 * Le socket réseau reste non connecté et conserve son port source toute la session.
 */
class LocalThingsUdpRelay
{
    private $network;
    private $loopback;
    private $host;
    private $initialPort;
    private $remotePeer;
    private $clientPeer;
    private $pinned = false;
    private $logger;
    private $sent = 0;
    private $received = 0;
    private $ignored = 0;

    /** Initialise les deux sockets UDP, sans nouvelle dépendance ni service. */
    public function __construct($host, $port, $localPort, $logger = null, $bindHost = '0.0.0.0')
    {
        if (filter_var($bindHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException(__('Adresse d’écoute UDP invalide', __FILE__));
        }
        $this->host = $host;
        $this->initialPort = $port;
        $this->remotePeer = $host . ':' . $port;
        $this->logger = is_callable($logger) ? $logger : null;
        try {
            $this->network = $this->bind($bindHost . ':' . $localPort);
            $this->loopback = $this->bind('127.0.0.1:0');
        } catch (Exception $exception) {
            $this->close();
            throw $exception;
        }
    }

    /** Retourne le point d'entrée local destiné à OpenSSL. */
    public function endpoint()
    {
        return stream_socket_get_name($this->loopback, false);
    }

    /** Retourne les sockets à surveiller avec les tubes OpenSSL. */
    public function streams()
    {
        return array($this->loopback, $this->network);
    }

    /** Nombre de datagrammes effectivement transmis à l'appareil. */
    public function sentCount()
    {
        return $this->sent;
    }

    /** Transfère un nombre borné de datagrammes sans bloquer la boucle CoAP. */
    public function pump()
    {
        foreach ($this->streams() as $socket) {
            for ($count = 0; $count < 64; $count++) {
                $peer = '';
                $packet = @stream_socket_recvfrom($socket, 65535, 0, $peer);
                if ($packet === false) {
                    break;
                }
                if ($socket === $this->loopback) {
                    if ($this->clientPeer === null && strpos($peer, '127.0.0.1:') === 0 && self::isDtls($packet)) {
                        $this->clientPeer = $peer;
                    }
                    if ($peer !== $this->clientPeer || !self::isDtls($packet)) {
                        $this->ignored++;
                        continue;
                    }
                    $this->send($this->network, $packet, $this->remotePeer);
                    $this->sent++;
                    continue;
                }
                $separator = strrpos($peer, ':');
                $sourceHost = $separator === false ? '' : substr($peer, 0, $separator);
                $sourcePort = $separator === false ? 0 : (int) substr($peer, $separator + 1);
                if ($this->clientPeer === null || $sourceHost !== $this->host
                    || $sourcePort < 1 || $sourcePort > 65535 || !self::isDtls($packet)
                    || ($peer !== $this->remotePeer && ($this->pinned || !self::isHelloVerifyRequest($packet)))) {
                    $this->ignored++;
                    if ($this->ignored <= 3) {
                        $this->log('info', '[DTLS/UDP] Datagramme ignoré de ' . $peer
                            . ' (' . strlen($packet) . ' octets) : adresse, port ou format DTLS inattendu');
                    }
                    continue;
                }
                if (!$this->pinned) {
                    $this->log('info', '[DTLS/UDP] Première réponse de ' . $peer
                        . ' : ' . (self::isHelloVerifyRequest($packet) ? 'HelloVerifyRequest' : 'DTLS')
                        . ' (' . strlen($packet) . ' octets)');
                    if ($peer !== $this->remotePeer) {
                        $this->log('info', '[DTLS/UDP] Changement de port accepté : '
                            . $this->initialPort . ' -> ' . $sourcePort
                            . ' ; port source local conservé, vérification du certificat maintenue');
                    }
                    $this->remotePeer = $peer;
                    $this->pinned = true;
                }
                $this->send($this->loopback, $packet, $this->clientPeer);
                $this->received++;
            }
        }
    }

    /** Ferme les sockets et écrit un bilan sans contenu chiffré ni secrets. */
    public function close()
    {
        if (is_resource($this->network)) {
            $this->log('info', '[DTLS/UDP] Bilan ' . $this->host . ':' . $this->initialPort
                . ' ; pair=' . $this->remotePeer . ' ; datagrammes envoyés=' . $this->sent
                . ', reçus=' . $this->received . ', ignorés=' . $this->ignored
                . ($this->received === 0 ? ' ; aucune réponse DTLS acceptée' : ''));
        }
        foreach (array($this->network, $this->loopback) as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
        $this->network = null;
        $this->loopback = null;
    }

    /** Libère les ports même si la préparation du client échoue. */
    public function __destruct()
    {
        $this->close();
    }

    /** Ouvre un socket UDP non connecté et non bloquant. */
    private function bind($address)
    {
        $socket = @stream_socket_server('udp://' . $address, $errno, $error, STREAM_SERVER_BIND);
        if ($socket === false) {
            throw new RuntimeException(__('Relais UDP impossible sur ', __FILE__) . $address . ' : ' . $error . ' (' . $errno . ')');
        }
        stream_set_blocking($socket, false);
        return $socket;
    }

    /** Vérifie la transmission intégrale d'un datagramme. */
    private function send($socket, $packet, $peer)
    {
        if (@stream_socket_sendto($socket, $packet, 0, $peer) !== strlen($packet)) {
            throw new RuntimeException(__('Transmission du relais UDP impossible vers ', __FILE__) . $peer);
        }
    }

    /** Vérifie les limites des enregistrements DTLS 1.0/1.2, sans les déchiffrer. */
    private static function isDtls($packet)
    {
        $length = strlen($packet);
        $offset = 0;
        if ($length < 13) {
            return false;
        }
        while ($offset < $length) {
            if ($length - $offset < 13 || ord($packet[$offset]) < 20 || ord($packet[$offset]) > 23
                || !in_array(substr($packet, $offset + 1, 2), array("\xfe\xff", "\xfe\xfd"), true)) {
                return false;
            }
            $size = unpack('n', substr($packet, $offset + 11, 2))[1];
            $offset += 13 + $size;
        }
        return $offset === $length;
    }

    /** Seul un HelloVerifyRequest complet autorise le changement initial de port. */
    private static function isHelloVerifyRequest($packet)
    {
        if (!self::isDtls($packet) || strlen($packet) < 28 || ord($packet[0]) !== 22
            || substr($packet, 3, 2) !== "\x00\x00" || ord($packet[13]) !== 3
            || substr($packet, 19, 3) !== "\x00\x00\x00"
            || !in_array(substr($packet, 25, 2), array("\xfe\xff", "\xfe\xfd"), true)) {
            return false;
        }
        $bodyLength = 3 + ord($packet[27]);
        $encodedLength = substr(pack('N', $bodyLength), 1);
        return strlen($packet) === 25 + $bodyLength
            && substr($packet, 14, 3) === $encodedLength
            && substr($packet, 22, 3) === $encodedLength;
    }

    /** Transmet uniquement les métadonnées de transport au journal du plugin. */
    private function log($level, $message)
    {
        if ($this->logger !== null) {
            call_user_func($this->logger, $level, $message);
        }
    }
}

/** Le serveur DTLS rejette l'autorité du certificat présenté par Jeedom. */
class LocalThingsClientCertificateRejected extends RuntimeException {}

/**
 * DTLS transport backed by the system OpenSSL executable.
 *
 * PHP has no native dtls:// stream transport. proc_open keeps the encrypted
 * session inside OpenSSL while PHP sends and receives plaintext CoAP frames.
 */
class LocalThingsDtlsClient
{
    private const FRAME_IDLE_SECONDS = 0.05;

    /**
     * Suite utilisée par la production. Elle est constante sur les appareils
     * validés ; le diagnostic peut en essayer une autre sans l'imposer.
     */
    public const DEFAULT_CIPHER = 'ECDHE-ECDSA-AES128-GCM-SHA256:@SECLEVEL=0';

    private $openssl;
    private $host;
    private $port;
    private $localPort;
    private $certificatePath;
    private $certificateChainPath;
    private $keyPath;
    private $rootCaPath;
    private $process;
    private $pipes = array();
    private $stderr = '';
    private $receiveBuffer = '';
    private $lastReceiveAt = 0.0;
    private $closed = false;
    private $logger;
    private $relay;
    private $serverAuthReadOnly;
    private $allowEmptyChain = false;
    private $cipher = self::DEFAULT_CIPHER;

    /**
     * Prépare un transport DTLS piloté par le binaire OpenSSL.
     *
     * @param string $openssl Chemin de l'exécutable OpenSSL.
     * @param string $host Adresse IPv4 distante.
     * @param int $port Port DTLS distant.
     * @param int $localPort Port UDP source.
     * @param string $certificatePath Certificat client.
     * @param string $certificateChainPath Chaîne client.
     * @param string $keyPath Clé privée cliente.
     * @param string $rootCaPath Autorité racine de confiance.
     * @param callable|null $logger Journaliseur facultatif.
     * @param bool $serverAuthReadOnly Diagnostic sans identité cliente, GET/ACK uniquement.
     * @param array<string,mixed> $options Surcharges réservées au diagnostic
     *        (`cipher`, `allowEmptyChain`). La production utilise les valeurs
     *        par défaut, inchangées.
     */
    public function __construct(
        $openssl,
        $host,
        $port,
        $localPort,
        $certificatePath,
        $certificateChainPath,
        $keyPath,
        $rootCaPath,
        $logger = null,
        $serverAuthReadOnly = false,
        array $options = array()
    ) {
        $this->serverAuthReadOnly = (bool) $serverAuthReadOnly;
        $this->openssl = (string) $openssl;
        $this->host = (string) $host;
        $this->port = (int) $port;
        $this->localPort = (int) $localPort;
        $this->certificatePath = (string) $certificatePath;
        $this->certificateChainPath = (string) $certificateChainPath;
        $this->keyPath = (string) $keyPath;
        $this->rootCaPath = (string) $rootCaPath;
        $this->logger = is_callable($logger) ? $logger : null;
        // Une feuille autosignée n'a pas de chaîne à transmettre : le serveur
        // decide seul si ce signataire lui convient.
        $this->allowEmptyChain = !empty($options['allowEmptyChain']);
        $this->cipher = isset($options['cipher']) && $options['cipher'] !== ''
            ? (string) $options['cipher']
            : self::DEFAULT_CIPHER;
        $this->validateConfiguration();
    }

    /** Port UDP source utilisé par ce transport. */
    public function localPort()
    {
        return $this->localPort;
    }

    /**
     * Lance OpenSSL et attend la fin du handshake DTLS.
     *
     * @param float $timeout Délai maximal en secondes.
     * @return void
     */
    public function connect($timeout = 12.0)
    {
        if (is_resource($this->process)) {
            return;
        }
        $this->closed = false;
        $this->stderr = '';
        // Le relais est réservé au service OCF 5684. Les ports historiques
        // gardent le socket connecté OpenSSL, notamment pour recevoir les ICMP.
        $this->relay = $this->port === 5684
            ? new LocalThingsUdpRelay($this->host, $this->port, $this->localPort, $this->logger)
            : null;
        $started = microtime(true);
        $this->log(
            'info',
            '[DTLS] Handshake ' . $this->host . ':' . $this->port
            . ' depuis 0.0.0.0:' . $this->localPort
            . ' avec ' . $this->openssl
            . ($this->relay !== null ? ' (relais UDP)' : ' (transport direct)')
        );
        $command = array(
            $this->openssl,
            's_client',
            '-dtls1_2',
            '-connect',
            $this->relay !== null ? $this->relay->endpoint() : $this->host . ':' . $this->port,
            '-bind',
            $this->relay !== null ? '127.0.0.1:0' : '0.0.0.0:' . $this->localPort,
            '-CAfile',
            $this->rootCaPath,
            '-verify_return_error',
            '-cipher',
            $this->cipher,
            '-mtu',
            '1200',
            '-brief',
            '-state',
            '-quiet',
            '-no_ign_eof',
        );
        if ($this->serverAuthReadOnly) {
            // Profil de lecture expérimentale Samsung : vérification serveur
            // maintenue, aucune identité cliente ni modification OCF autorisée.
            $command = array_merge($command, array('-groups', 'P-256', '-sigalgs',
                'RSA+SHA256:ECDSA+SHA256:RSA+SHA1:ECDSA+SHA1', '-no_ticket'));
        } else {
            $command = array_merge($command, array('-cert', $this->certificatePath, '-key', $this->keyPath));
            // Une chaîne absente est un choix du profil, pas une omission.
            if ($this->certificateChainPath !== '') {
                $command[] = '-cert_chain';
                $command[] = $this->certificateChainPath;
            }
        }
        $descriptor = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $options = array('suppress_errors' => true, 'bypass_shell' => true);
        $this->process = @proc_open($command, $descriptor, $this->pipes, null, null, $options);
        if (!is_resource($this->process)) {
            $this->close();
            throw new RuntimeException(__('Démarrage du client OpenSSL DTLS impossible', __FILE__));
        }
        foreach ($this->pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $this->closed = false;

        $deadline = microtime(true) + max(1.0, (float) $timeout);
        while (microtime(true) < $deadline) {
            $this->checkDiscoveryCancellation();
            if ($this->relay !== null) {
                $this->relay->pump();
            }
            $status = proc_get_status($this->process);
            $this->drainStderr();
            if (!$status['running']) {
                $error = $this->errorSummary();
                $this->close();
                $this->log(
                    'debug',
                    __('[DTLS] Processus OpenSSL arrêté pendant le handshake', __FILE__)
                    . ($error !== '' ? ' : ' . $error : '')
                );
                if (stripos($error, 'alert unknown ca') !== false || stripos($error, 'alert read:fatal:unknown CA') !== false) {
                    throw new LocalThingsClientCertificateRejected(
                        __('Appareil joignable sur ', __FILE__) . $this->host . ':' . $this->port
                        . __(' mais certificat client refusé par l’appareil (alerte DTLS unknown_ca / 48). ', __FILE__)
                        . __('Le profil d’authentification actuel n’est pas accepté.', __FILE__)
                    );
                }
                throw new RuntimeException(__('Connexion DTLS refusée', __FILE__) . ($error !== '' ? ' : ' . $error : ''));
            }
            if (
                stripos($this->stderr, 'CONNECTION ESTABLISHED') !== false
                || stripos($this->stderr, 'Protocol version: DTLS') !== false
                || stripos($this->stderr, 'Ciphersuite:') !== false
            ) {
                $this->log(
                    'info',
                    sprintf(
                        __('[DTLS] Handshake réussi en %d ms', __FILE__),
                        (int) round((microtime(true) - $started) * 1000)
                    ) . $this->handshakeSummary()
                );
                return;
            }
            usleep(50000);
        }
        $error = $this->errorSummary();
        $this->close();
        $this->log(
            'warning',
            sprintf(
                __('[DTLS] Timeout du handshake après %d ms', __FILE__),
                (int) round((microtime(true) - $started) * 1000)
            ) . ($error !== '' ? ' : ' . $error : '')
        );
        throw new RuntimeException(__('Délai de négociation DTLS dépassé', __FILE__) . ($error !== '' ? ' : ' . $error : ''));
    }

    /**
     * Envoie une trame applicative dans la session DTLS.
     *
     * @param string $data Données binaires à envoyer.
     * @return void
     */
    public function write($data)
    {
        if (!is_resource($this->process) || $this->closed) {
            throw new RuntimeException(__('Session DTLS fermée', __FILE__));
        }
        $data = (string) $data;
        if ($this->serverAuthReadOnly) {
            $packet = LocalThingsCoap::parse($data);
            $get = $packet['code'] === LocalThingsCoap::METHOD_GET
                && in_array($packet['type'], array(LocalThingsCoap::TYPE_CON, LocalThingsCoap::TYPE_NON), true)
                && $packet['payload'] === '';
            $ack = $packet['type'] === LocalThingsCoap::TYPE_ACK && $packet['code'] === 0 && strlen($data) === 4;
            if (!$get && !$ack) {
                throw new LogicException(__('Le diagnostic DTLS sans certificat client autorise uniquement GET et ACK', __FILE__));
            }
        }
        $offset = 0;
        $length = strlen($data);
        $sentBefore = $this->relay !== null ? $this->relay->sentCount() : 0;
        $deadline = microtime(true) + 3.0;
        while ($offset < $length) {
            $this->checkDiscoveryCancellation();
            if ($this->relay !== null) {
                $this->relay->pump();
            }
            $written = @fwrite($this->pipes[0], substr($data, $offset));
            if ($written === false) {
                throw new RuntimeException(__('Écriture DTLS impossible : ', __FILE__) . $this->errorSummary());
            }
            if ($written === 0) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException(__('Délai d’écriture DTLS dépassé', __FILE__));
                }
                usleep(10000);
                continue;
            }
            $offset += $written;
        }
        fflush($this->pipes[0]);
        // Ne pas laisser un ACK dans le tube si l'appelant ferme aussitôt la session.
        while ($length > 0 && $this->relay !== null && $this->relay->sentCount() === $sentBefore) {
            $this->relay->pump();
            $this->drainStderr();
            if (!$this->isRunning() || microtime(true) >= $deadline) {
                throw new RuntimeException(__('Transmission DTLS interrompue : ', __FILE__) . $this->errorSummary());
            }
            if ($this->relay->sentCount() === $sentBefore) {
                usleep(1000);
            }
        }
        $this->log(
            'debug',
            sprintf(__('[DTLS] %d octets applicatifs envoyés', __FILE__), $length)
        );
    }

    /**
     * Lit une trame CoAP complète depuis la sortie OpenSSL.
     *
     * @param float $timeout Délai maximal en secondes.
     * @return string|null Trame binaire, ou `null` en cas de délai dépassé.
     */
    public function readFrame($timeout)
    {
        $deadline = microtime(true) + max(0.01, (float) $timeout);
        while (microtime(true) < $deadline) {
            $this->checkDiscoveryCancellation();
            $frame = $this->takeBufferedFrame(false);
            if ($frame !== null) {
                return $frame;
            }
            $remaining = max(0.0, $deadline - microtime(true));
            $frameLength = LocalThingsCoap::streamFrameLength($this->receiveBuffer);
            if ($this->receiveBuffer !== '' && $frameLength === null) {
                $idleRemaining = self::FRAME_IDLE_SECONDS - (microtime(true) - $this->lastReceiveAt);
                if ($idleRemaining <= 0) {
                    return $this->takeBufferedFrame(true);
                }
                $remaining = min($remaining, $idleRemaining);
            }
            $remaining = min($remaining, 0.25);
            $seconds = (int) floor($remaining);
            $microseconds = (int) (($remaining - $seconds) * 1000000);
            $read = array($this->pipes[1], $this->pipes[2]);
            if ($this->relay !== null) {
                $read = array_merge($read, $this->relay->streams());
            }
            $write = null;
            $except = null;
            $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
            if ($selected === false) {
                throw new RuntimeException(__('Attente DTLS interrompue', __FILE__));
            }
            if ($selected === 0) {
                continue;
            }
            foreach ($read as $stream) {
                if ($stream !== $this->pipes[1] && $stream !== $this->pipes[2]) {
                    $this->relay->pump();
                    continue;
                }
                if ($stream === $this->pipes[2]) {
                    $this->drainStderr();
                    continue;
                }
                $chunk = @fread($stream, 65535);
                if ($chunk === false) {
                    throw new RuntimeException(__('Lecture DTLS impossible', __FILE__));
                }
                if ($chunk !== '') {
                    $this->log(
                        'debug',
                        sprintf(__('[DTLS] %d octets applicatifs reçus', __FILE__), strlen($chunk))
                    );
                    $this->receiveBuffer .= $chunk;
                    $this->lastReceiveAt = microtime(true);
                }
            }
            if (!$this->isRunning()) {
                // Un drain peut contenir une réponse authentifiée suivie d'un
                // teardown ; rendre la trame complète avant de signaler l'échec.
                $frame = $this->takeBufferedFrame(false);
                if ($frame !== null) {
                    return $frame;
                }
                throw new RuntimeException(__('Session DTLS interrompue : ', __FILE__) . $this->errorSummary());
            }
        }
        $frame = $this->takeBufferedFrame(true);
        if ($frame !== null) {
            return $frame;
        }
        if ($this->receiveBuffer !== '') {
            $expected = LocalThingsCoap::streamFrameLength($this->receiveBuffer);
            $this->log(
                'warning',
                sprintf(
                    __('[DTLS] Trame CoAP incomplète écartée : reçue=%d', __FILE__),
                    strlen($this->receiveBuffer)
                ) . (
                    is_int($expected) && $expected > 0
                    ? sprintf(__(', attendue=%d', __FILE__), $expected)
                    : ''
                )
            );
            $this->receiveBuffer = '';
        }
        return null;
    }

    /**
     * Retourne les dernières lignes OpenSSL utiles au diagnostic.
     *
     * @return string
     */
    public function errorSummary()
    {
        $this->drainStderr();
        $lines = preg_split('/[\r\n]+/', trim($this->stderr));
        $lines = array_values(array_filter($lines, function ($line) {
            return trim($line) !== ''
                && stripos($line, 'verify depth') === false
                && stripos($line, 'Verification: OK') === false;
        }));
        return implode(' | ', array_slice($lines, -4));
    }

    /**
     * Ferme les tubes et termine le processus OpenSSL.
     *
     * @return void
     */
    public function close()
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $closeNotifyStatus = 'none';
        if (is_resource($this->process)) {
            $status = @proc_get_status($this->process);
            if (is_array($status) && !empty($status['running'])) {
                if (isset($this->pipes[0]) && is_resource($this->pipes[0])) {
                    @fclose($this->pipes[0]);
                    unset($this->pipes[0]);
                }
                $deadline = microtime(true) + 0.75;
                do {
                    usleep(20000);
                    $status = @proc_get_status($this->process);
                } while (is_array($status) && !empty($status['running']) && microtime(true) < $deadline);
                if (is_array($status) && empty($status['running'])) {
                    $closeNotifyStatus = 'delivered';
                    $this->closeProcessResource($this->process);
                } else {
                    $closeNotifyStatus = 'terminated_early';
                    @proc_terminate($this->process, 15);
                    $deadline = microtime(true) + 0.5;
                    do {
                        usleep(20000);
                        $status = @proc_get_status($this->process);
                    } while (is_array($status) && !empty($status['running']) && microtime(true) < $deadline);
                    if (is_array($status) && !empty($status['running'])) {
                        @proc_terminate($this->process, 9);
                    } else {
                        $this->closeProcessResource($this->process);
                    }
                }
            } elseif (is_array($status)) {
                $this->closeProcessResource($this->process);
            }
            foreach ($this->pipes as $pipe) {
                if (is_resource($pipe)) { @fclose($pipe); }
            }
            $this->pipes = array();
        }
        if ($this->relay !== null) {
            $this->relay->close();
            $this->relay = null;
        }
        $this->log('info', '[Session] host=' . $this->host . ' port=' . $this->port
            . ' localPort=' . $this->localPort
            . ' close_notify=' . $closeNotifyStatus);
        $this->process = null;
        $this->receiveBuffer = '';
        $this->lastReceiveAt = 0.0;
    }

    /**
     * Garantit la fermeture du processus lors de la destruction de l'objet.
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * Extrait une trame complète du tampon de réception.
     *
     * @param bool $allowVariableLength Autorise la consommation du tampon entier.
     * @return string|null
     */
    private function takeBufferedFrame($allowVariableLength)
    {
        if ($this->receiveBuffer === '') {
            return null;
        }
        $expected = LocalThingsCoap::streamFrameLength($this->receiveBuffer);
        if (is_int($expected)) {
            if ($expected <= 0 || strlen($this->receiveBuffer) < $expected) {
                return null;
            }
            $frame = substr($this->receiveBuffer, 0, $expected);
            $this->receiveBuffer = (string) substr($this->receiveBuffer, $expected);
            return $frame;
        }
        if (!$allowVariableLength) {
            return null;
        }
        $frame = $this->receiveBuffer;
        $this->receiveBuffer = '';
        return $frame;
    }

    /**
     * Transfère les diagnostics OpenSSL dans le tampon borné.
     *
     * @return void
     */
    private function drainStderr()
    {
        if (!isset($this->pipes[2]) || !is_resource($this->pipes[2])) {
            return;
        }
        while (($chunk = @fread($this->pipes[2], 8192)) !== false && $chunk !== '') {
            $this->stderr .= $chunk;
            if (strlen($this->stderr) > 32768) {
                $this->stderr = substr($this->stderr, -32768);
            }
        }
    }

    /** Permet l'arrêt du worker pendant les attentes DTLS et CoAP. */
    private function checkDiscoveryCancellation()
    {
        if (class_exists('LocalThingsDiscovery', false)) {
            LocalThingsDiscovery::checkpoint();
        }
    }

    /**
     * Récolte un processus terminé sans laisser une ressource invalide faire
     * échouer le cron Jeedom. PHP peut invalider le handle entre le dernier
     * proc_get_status() et proc_close() ; cette fermeture reste best-effort.
     *
     * @param resource $process
     * @return void
     */
    private function closeProcessResource($process)
    {
        if (!is_resource($process)) {
            return;
        }
        try {
            @proc_close($process);
        } catch (Throwable $exception) {
            $this->log('debug', '[Session] Processus OpenSSL déjà récolté');
        }
    }

    /**
     * Indique si le processus OpenSSL est toujours actif.
     *
     * @return bool
     */
    private function isRunning()
    {
        if (!is_resource($this->process)) {
            return false;
        }
        $status = proc_get_status($this->process);
        return !empty($status['running']);
    }

    /**
     * Indique si le processus OpenSSL est actif et la session non fermée.
     *
     * Utilisé par la maintenance de session pour décider si une négociation
     * DTLS peut être omise entre deux rafraîchissements.
     *
     * @return bool
     */
    public function isConnected()
    {
        return !$this->closed && $this->isRunning();
    }

    /**
     * Valide l'exécutable, l'adresse, les ports et les fichiers DTLS.
     *
     * @return void
     */
    private function validateConfiguration()
    {
        if (!is_executable($this->openssl)) {
            throw new InvalidArgumentException(__('Exécutable OpenSSL introuvable', __FILE__));
        }
        if (filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException(__('Adresse IPv4 DTLS invalide', __FILE__));
        }
        if ($this->port < 1 || $this->port > 65535 || $this->localPort < 1024 || $this->localPort > 65535) {
            throw new InvalidArgumentException(__('Port DTLS invalide', __FILE__));
        }
        if ($this->serverAuthReadOnly && ($this->certificatePath !== '' || $this->certificateChainPath !== '' || $this->keyPath !== '')) {
            throw new InvalidArgumentException(__('Une identité cliente ne peut pas être fournie au diagnostic sans certificat', __FILE__));
        }
        $paths = $this->serverAuthReadOnly ? array($this->rootCaPath)
            : array($this->certificatePath, $this->keyPath, $this->rootCaPath);
        if ($this->certificateChainPath !== '') {
            $paths[] = $this->certificateChainPath;
        }
        // Sans identité cliente, l'absence de feuille et de chaîne est la
        // situation normale : c'est la vérification du serveur qui compte.
        if (!$this->allowEmptyChain && !$this->serverAuthReadOnly && $this->certificateChainPath === '') {
            throw new InvalidArgumentException(__('Chaîne de certificats client absente', __FILE__));
        }
        foreach ($paths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                throw new InvalidArgumentException(__('Fichier DTLS illisible : ', __FILE__) . $path);
            }
        }
        if (!function_exists('proc_open')) {
            throw new RuntimeException(__('La fonction PHP proc_open est désactivée', __FILE__));
        }
    }

    /**
     * Résume la version DTLS et la suite cryptographique négociées.
     *
     * @return string
     */
    private function handshakeSummary()
    {
        $details = array();
        foreach (preg_split('/[\r\n]+/', $this->stderr) as $line) {
            $line = trim($line);
            if (
                stripos($line, 'Protocol version:') === 0
                || stripos($line, 'Ciphersuite:') === 0
            ) {
                $details[] = $line;
            }
        }
        return count($details) > 0 ? ' (' . implode(', ', array_unique($details)) . ')' : '';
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
}
