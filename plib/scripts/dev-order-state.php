<?php

declare(strict_types=1);

/**
 * Development only: what the certificate authority's side says about one order right now, beside what the
 * extension stored for it. Tokens, keys and certificates are never printed, only their length.
 *   plesk bin extension --exec autoinstallssl dev-order-state.php <login> <record id>
 */

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Token;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;

pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

$client = pm_Client::getByLogin((string)($argv[1] ?? ''));
$store  = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current());
$record = $store->read()->get((string)($argv[2] ?? ''));
if ($record === null) {
    echo "no such record\n";
    exit(1);
}
$print = static function (mixed $value, string $path) use (&$print): void {
    if (is_array($value)) {
        foreach ($value as $key => $inner) {
            $print($inner, $path === '' ? (string)$key : $path . '.' . $key);
        }

        return;
    }
    $text   = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
    $secret = preg_match('/token|key|csr|pem|crt|certificate|chain|secret|pass|amount|price|cost/i', $path) === 1 || (strlen($text) > 160 && !str_contains($path, 'validation'));
    echo $path . ' = ' . ($secret ? '<' . strlen($text) . ' chars>' : $text) . "\n";
};
echo "== stored proofs\n";
$print($record->proofs ?? [], 'proofs');
echo "== order as the gateway shows it now\n";
$api = new Client(new CurlTransport(), Modules_Autoinstallssl_Core::config()->environment());
$print($api->details(Token::parse($record->token)), '');
if (($argv[3] ?? '') === 'recheck') {
    // asks the certificate authority to look at the proof now, as "Check again" on the page does
    $api->recheckValidation(Token::parse($record->token), $record->names);
    echo "== recheck asked for " . implode(', ', $record->names) . "\n";
}
