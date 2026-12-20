<?php

declare(strict_types=1);

/**
 * Development only: prints what the Gateway says about each name of one order, as it comes.
 *   plesk bin extension --exec autoinstallssl dev-domain-rows.php <customer login> <record id>
 * The token is never printed.
 */

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Token;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;

pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

[$login, $id] = [(string)($argv[1] ?? ''), (string)($argv[2] ?? '')];
$client = pm_Client::getByLogin($login);
$record = (new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current()))->read()->get($id);
if ($record === null) {
    fwrite(STDERR, "No such certificate in this customer's list.\n");
    exit(1);
}
$details = (new Client(new CurlTransport(), Modules_Autoinstallssl_Core::config()->environment()))->details(Token::parse($record->token));
foreach ((array)($details['items'] ?? []) as $item) {
    foreach ((array)($item['domains'] ?? []) as $row) {
        echo json_encode($row, JSON_UNESCAPED_SLASHES) . "\n";
    }
}
