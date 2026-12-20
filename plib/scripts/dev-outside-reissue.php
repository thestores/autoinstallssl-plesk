<?php

declare(strict_types=1);

/**
 * Development only: replaces a certificate the way another system would, to try "replaced somewhere else".
 *   plesk bin extension --exec autoinstallssl dev-outside-reissue.php <customer login> <record id> [<file for the key>]
 * Asks for a new certificate of the record's order (same names, same validation) for a private key that is
 * made here and thrown away at once, so no key of this server fits the certificate that comes back.
 * With a file name the key is written there instead (readable by its owner only), to try "I uploaded the key":
 *   plesk bin certificate --create outside -domain <domain> -key-file <file> -csr-file <file>.csr
 * Use with sandbox orders only. The token and the key are never printed.
 */

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\DomainState;
use SslPlugin\Order\Snapshot;
use SslPlugin\Panel\LocalCsr;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;

pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

[$login, $id, $keep] = [(string)($argv[1] ?? ''), (string)($argv[2] ?? ''), (string)($argv[3] ?? '')];
$client = pm_Client::getByLogin($login);
$record = (new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current()))->read()->get($id);
if ($record === null) {
    fwrite(STDERR, "No such certificate in this customer's list.\n");
    exit(1);
}
if ($record->environment !== 'sandbox') {
    fwrite(STDERR, "Sandbox orders only.\n");
    exit(1);
}
$api    = new Client(new CurlTransport(), Modules_Autoinstallssl_Core::config()->environment());
$token  = Token::parse($record->token);
$before = Snapshot::fromGateway($api->details($token));
$names  = $before->names() !== [] ? $before->names() : $record->names; // the Gateway does not always name them
if ($before->stage !== Snapshot::STAGE_ISSUED || $names === []) {
    fwrite(STDERR, 'The order is not issued (' . $before->stage . ").\n");
    exit(1);
}
$method = static function (string $name) use ($before): string {
    $state = $before->domain($name);
    if (str_starts_with($name, '*.')) {
        return DomainState::METHOD_DNS;
    }

    return $state !== null && $state->method !== '' ? $state->method : DomainState::METHOD_HTTP;
};
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
openssl_pkey_export($key, $pem);
$rest = [];
foreach (array_slice($names, 1) as $name) {
    if ($name === 'www.' . $names[0]) {
        continue; // comes with the main name, it is not an extra name of the order
    }
    $rest[] = ['name' => $name, 'validation_method' => $method($name)];
}
$api->reissue($token, [
    'csr'                         => LocalCsr::build($pem, $names[0]),
    'common_name'                 => ['name' => $names[0], 'validation_method' => $method($names[0])],
    'existing_alternative_names'  => $rest,
    'submitted_alternative_names' => $rest,
]);
if ($keep !== '') {
    touch($keep);
    chmod($keep, 0600);
    file_put_contents($keep, $pem);
    file_put_contents($keep . '.csr', LocalCsr::build($pem, $names[0])); // Plesk takes no key on its own
}
unset($pem, $key);
echo 'asked for a new certificate of ' . implode(', ', $names) . ' with a key that is ' . ($keep !== '' ? 'in ' . $keep : 'not kept') . "\n";
echo 'order is now: ' . Snapshot::fromGateway($api->details($token))->stage . "\n";
