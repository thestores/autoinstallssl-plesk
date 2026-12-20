<?php

declare(strict_types=1);

/**
 * Development only: exercises the Plesk adapter for one customer against the real panel.
 *   plesk bin extension --exec autoinstallssl dev-adapter-check.php <customer login> <domain> [<other customer's domain>]
 * Creates a key, installs a self-signed certificate for it, reads it back, puts the previous state back and
 * cleans up. Never run it on a server with real websites.
 */
pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

[$login, $name, $foreign] = [$argv[1] ?? '', strtolower($argv[2] ?? ''), strtolower($argv[3] ?? '')];
$client = pm_Client::getByLogin($login);
$guard  = new Modules_Autoinstallssl_Guard($client);
$panel  = new Modules_Autoinstallssl_Panel($guard, (string)$client->getProperty('email'));
$fail   = 0;
$say    = static function (string $what, bool $ok, string $more = '') use (&$fail): void {
    $fail += $ok ? 0 : 1;
    echo $ok ? 'ok    ' : 'FAIL  ', $what, $more !== '' ? '  (' . $more . ')' : '', "\n";
};

$domains = $panel->domains();
$say('domains: own domain listed', in_array($name, $domains->names(), true), implode(', ', $domains->names()));
$say('domains: www. and *. resolve to the site', ($domains->owner('www.' . $name)['name'] ?? '') === $name && ($domains->owner('*.' . $name)['name'] ?? '') === $name);
$say('domains: contact e-mail', $domains->contactEmail() !== '', $domains->contactEmail());
if ($foreign !== '') {
    $say('guard: another customer\'s domain is not there', $domains->owner($foreign) === null);
}

$keys   = $panel->keys('Dev check');
$sites  = $panel->sites();
$before = $sites->current($name);

$key = $keys->newKey('ecdsa-prime256v1', $name);
$say('keys: new key stored in Plesk', $keys->keyExists($key['id']), 'entry ' . $key['id']);
$pem = $keys->keyText($key['id']);
$say('keys: key text reads back as a private key', Modules_Autoinstallssl_Keys::publicPart($pem) !== '');
$say('sites: a stored key alone changes nothing on the website', ($sites->current($name)['fingerprint'] ?? '') === ($before['fingerprint'] ?? ''));

$conf = Modules_Autoinstallssl_Core::dir() . '/src/Panel/csr.cnf';
$priv = openssl_pkey_get_private($pem);
$csr  = openssl_csr_new(['commonName' => $name], $priv, ['config' => $conf, 'digest_alg' => 'sha256']);
$x509 = openssl_csr_sign($csr, null, $priv, 5, ['config' => $conf, 'digest_alg' => 'sha256'], random_int(1000, 999999));
$cert = '';
openssl_x509_export($x509, $cert);
$print = \SslPlugin\Order\CertBundle::fingerprintOf($cert);

$found = $keys->findKeyFor([$cert]);
$say('keys: the key is found from its certificate', ($found['id'] ?? '') === $key['id']);

try {
    $sites->install($name, $cert, $pem, '');
    $say('sites: install, then Plesk reports the new certificate', $sites->fingerprint($name) === $print);
} catch (Throwable $e) {
    $say('sites: install', false, $e->getMessage());
}
$out = '';
for ($try = 0; $try < 10 && ($out === '' || \SslPlugin\Order\CertBundle::fingerprintOf($out) !== $print); $try++) {
    sleep($try === 0 ? 0 : 2); // the web server takes the new configuration a moment after Plesk says "done"
    $served = @stream_socket_client('ssl://' . $name . ':443', $no, $err, 10, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['peer_name' => $name, 'SNI_enabled' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true]]));
    $peer   = $served ? (stream_context_get_params($served)['options']['ssl']['peer_certificate'] ?? null) : null;
    if ($peer) {
        openssl_x509_export($peer, $out);
    }
}
$say('sites: the web server really serves it', $out !== '' && \SslPlugin\Order\CertBundle::fingerprintOf($out) === $print, 'after ' . ($try - 1) * 2 . ' s');

$say('keys: cleanup leaves an entry a website uses', $keys->cleanup([$key['id']], [], [])['keys'] === [] && $keys->keyExists($key['id']));

if ($before !== null) {
    $say('sites: the previous certificate is put back', $sites->restore($name, $before) && $sites->fingerprint($name) === $before['fingerprint']);
} else {
    pm_ApiCli::call('site', ['--update', $name, '-certificate-name', '']);
    $say('sites: back to no own certificate', $sites->current($name) === null);
}
$say('keys: cleanup removes the unused entry', $keys->cleanup([$key['id']], [], [])['keys'] === [$key['id']] && !$keys->keyExists($key['id']));

$files = $panel->proofFiles();
$root  = (string)$domains->owner($name)['root'];
try {
    $path = $files->place($root, 'devcheck.txt', "abc\n123");
    $seen = \SslPlugin\Panel\WebLook::fetch(\SslPlugin\Panel\ProofNames::url($name, 'devcheck.txt'));
    $say('proof: file placed and visible on the website', $seen === "abc\n123", $path . ' -> ' . var_export($seen, true));
    $files->remove($path);
    $say('proof: file removed', \SslPlugin\Panel\WebLook::fetch(\SslPlugin\Panel\ProofNames::url($name, 'devcheck.txt')) === '');
} catch (Throwable $e) {
    $say('proof: file', false, get_class($e) . ': ' . $e->getMessage());
}
if ($foreign !== '') {
    try {
        $files->place('/var/www/vhosts/' . $foreign . '/httpdocs', 'devcheck.txt', 'x');
        $say('guard: no file on another customer\'s website', false);
    } catch (\SslPlugin\Panel\ProofException $e) {
        $say('guard: no file on another customer\'s website', true);
    }
    try {
        $keys->newKey('rsa-2048', $foreign);
        $say('guard: no key for another customer\'s domain', false);
    } catch (\SslPlugin\Panel\PanelException $e) {
        $say('guard: no key for another customer\'s domain', true);
    }
}

echo $fail === 0 ? "ALL OK\n" : $fail . " FAILED\n";
exit($fail === 0 ? 0 : 1);
