<?php
/** Certificate routing evidence must stay private, endpoint-bound and short-lived. */
$root = getenv('LOCALTHINGS_TEST_ROOT');
if (!is_string($root) || $root === '' || !is_dir($root . '/core/class')
    || realpath($root) === realpath(dirname(__DIR__, 3))) {
    throw new RuntimeException('LOCALTHINGS_TEST_ROOT must point to an isolated source copy');
}
function __($text, $file = null) { return $text; }
require_once $root . '/core/class/LocalThingsTransport.php';
function checkCertificateAccess($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}
$store = new LocalThingsCertificateStore($root . '/data/certificate-access');
checkCertificateAccess(method_exists($store, 'rememberCertificateAccess'),
    'Missing certificate access evidence: a verified certificate must not be excluded by PSK support');
$host = '127.0.0.1';
$port = 49155;
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, $port), 'No evidence must mean no bypass');
checkCertificateAccess(!$store->rememberCertificateAccess($host, $port), 'Missing CA must not create evidence');
file_put_contents($store->caCertificatePath(), 'synthetic public CA A');
checkCertificateAccess($store->rememberCertificateAccess($host, $port), 'Verified access can be recorded');
$otherProcessStore = new LocalThingsCertificateStore($store->dataDirectory());
checkCertificateAccess($otherProcessStore->hasRecentCertificateAccess($host, $port), 'Evidence survives a new client instance');
checkCertificateAccess(!$store->hasRecentCertificateAccess('127.0.0.2', $port), 'Evidence cannot cross hosts');
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, 49156), 'Evidence cannot cross ports');
checkCertificateAccess(!$store->rememberCertificateAccess('../escape', $port), 'Only IPv4 targets are accepted');
checkCertificateAccess(!$store->rememberCertificateAccess($host, 70000), 'Invalid ports cannot create evidence');
$files = glob($store->dataDirectory() . '/certificates/access-*.json');
checkCertificateAccess(count($files) === 1, 'Only one endpoint evidence file is written');
$file = $files[0];
checkCertificateAccess((fileperms($file) & 0777) === 0600, 'Evidence permissions must be private');
$original = file_get_contents($file);
$proof = json_decode($original, true);
$proof['verified_at'] = time() - 601;
file_put_contents($file, json_encode($proof));
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, $port), 'Evidence expires after ten minutes');
$proof['verified_at'] = time() + 60;
file_put_contents($file, json_encode($proof));
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, $port), 'Future timestamps fail closed');
file_put_contents($file, '{invalid');
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, $port), 'Malformed evidence fails closed');
file_put_contents($file, $original);
file_put_contents($store->caCertificatePath(), 'synthetic public CA B');
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, $port), 'Changing the installed CA invalidates evidence');
file_put_contents($store->caCertificatePath(), 'synthetic public CA A');
checkCertificateAccess($store->hasRecentCertificateAccess($host, $port), 'Matching current evidence is accepted');
$store->clearCertificateAccess($host, $port);
checkCertificateAccess(!$store->hasRecentCertificateAccess($host, $port), 'A failed new comparison can invalidate old evidence');
echo "Certificate access evidence: OK\n";
