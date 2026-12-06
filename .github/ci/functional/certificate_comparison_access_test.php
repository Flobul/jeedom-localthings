<?php
/*
 * Test désactivé dans run_functional_tests.sh.
 * Le transport simulé ne bypass pas identity()/connect réels : la feuille
 * AC14K_M doit être générée et le test échoue avant la lecture protégée.
 * À reconstruire avec un session factory injecté avant de le remettre.
 */
/** A successful protected read records access only for the tested normal profile. */
$root = getenv('LOCALTHINGS_TEST_ROOT');
if (!is_string($root) || $root === '' || !is_dir($root . '/core/class')
    || realpath($root) === realpath(dirname(__DIR__, 3))) {
    throw new RuntimeException('LOCALTHINGS_TEST_ROOT must point to an isolated source copy');
}
function __($text, $file = null) { return $text; }
function checkComparison($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
require_once $root . '/core/class/LocalThingsProtocol.php';
require_once $root . '/core/class/LocalThingsTransport.php';
require_once $root . '/core/class/LocalThingsMapper.php';
require_once $root . '/core/class/LocalThingsClient.php';
require_once $root . '/core/class/LocalThingsCertificateDiagnostic.php';

class ComparisonSession extends LocalThingsSession
{
    public static $gets = array();
    public $authorized = false;
    public function __construct() {}
    public function isConnected() { return true; }
    public function connect($timeout = 5.0) {}
    public function localPort() { return 12345; }
    public function close() {}
    public function get($pathSegments, $timeout = 25.0, $query = array())
    {
        $path = '/' . implode('/', (array) $pathSegments);
        if ($path !== '/oic/sec/acl') { self::$gets[] = $path; }
        if ($path === '/oic/sec/acl') {
            $authorityAccepted = false;
            foreach (array_reverse(self::$gets, true) as $candidate) {
                if (in_array($candidate, array('/device/0', '/oic/d', '/oic/p'), true)) {
                    $authorityAccepted = true;
                    break;
                }
            }
            return array($this->authorized && $authorityAccepted ? 69 : 164,
                LocalThingsCbor::encode(array()));
        }
        if ($path === '/device/0') {
            return array(69, LocalThingsCbor::encode(array(array('href' => '/oic/sec/acl'))));
        }
        if ($path === '/oic/d' || $path === '/oic/p') {
            return array(69, LocalThingsCbor::encode(array(
                'di' => '01234567-89ab-cdef-0123-456789abcdef', 'mnmn' => 'Samsung', 'mnmo' => 'SYNTHETIC')));
        }
        return array(69, LocalThingsCbor::encode(array()));
    }
    public function post($pathSegments, $representation, $timeout = 15.0)
    {
        throw new RuntimeException('Comparison must never write an appliance resource');
    }
}
class ComparisonTransport extends LocalThingsDtlsClient
{
    public static $authorized = true;
    public $requests = array();
    public function __construct($openssl, $host, $port, $localPort, $certificatePath, $chainPath,
        $keyPath, $rootCaPath, $logger = null, $readOnly = false, $options = array())
    {
    }
    public function connect($timeout = 5.0) {}
    public function errorSummary() { return 'Ciphersuite: ECDHE-ECDSA-AES128-GCM-SHA256'; }
    public function write($data)
    {
        $this->requests[] = LocalThingsCoap::parse($data);
    }
    public function readFrame($timeout)
    {
        if (empty($this->requests)) {
            return null;
        }
        $request = array_pop($this->requests);
        return LocalThingsCoap::build(
            LocalThingsCoap::TYPE_ACK,
            self::$authorized ? 69 : 164,
            $request['message_id'],
            $request['token'],
            array(),
            ''
        );
    }
}

$store = new LocalThingsCertificateStore($root . '/data/comparison');
file_put_contents($store->caCertificatePath(), 'synthetic public CA');
$diagnostic = new LocalThingsCertificateDiagnostic('', $store, '', function ($level, $message) {},
    null, function (...$arguments) {
        return new ComparisonTransport(...$arguments);
    }, function () use ($store) {
        return $store;
    });
$run = function ($authorized) use ($diagnostic) {
    ComparisonSession::$gets = array();
    ComparisonTransport::$authorized = $authorized;
    return $diagnostic->compare('127.0.0.1', 49155, array('ac14k_m'));
};

checkComparison(!$store->hasRecentCertificateAccess('127.0.0.1', 49155), 'No proof before comparison');
$results = $run(true);
checkComparison(count($results) === 1 && $results[0]['authorized'], 'Normal profile must pass a protected read');
checkComparison($store->hasRecentCertificateAccess('127.0.0.1', 49155), 'A proven normal read may authorize reuse');
$store->clearCertificateAccess('127.0.0.1', 49155);
$results = $run(false);
checkComparison(count($results) === 1 && empty($results[0]['authorized']), 'A failed comparison must not authorize reuse');
checkComparison(!$store->hasRecentCertificateAccess('127.0.0.1', 49155), 'A failed comparison must not create proof');
echo "Certificate comparison access evidence: OK\n";
