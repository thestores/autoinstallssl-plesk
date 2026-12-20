<?php

declare(strict_types=1);

/**
 * Development only: which domains the ownership guard gives a Plesk user, and whether it lets them at others.
 *   plesk bin extension --exec autoinstallssl dev-guard.php <login> [<domain to try> ...]
 */

pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

$login  = (string)($argv[1] ?? '');
$client = pm_Client::getByLogin($login);
foreach ([true, false] as $plan) {
    $guard = new Modules_Autoinstallssl_Guard($client, $plan);
    $names = array_map(static fn (pm_Domain $d): string => $d->getName(), $guard->domains());
    sort($names);
    echo ($plan ? 'pages' : 'job  ') . ' allowed=' . ($guard->allowed() ? 'yes' : 'no') . ' domains: ' . implode(' ', $names) . "\n";
}
$guard = new Modules_Autoinstallssl_Guard($client);
foreach (array_slice($argv, 2) as $name) {
    try {
        $id = (int)pm_Domain::getByName((string)$name)->getId();
        $guard->domain($id);
        echo "  $name: allowed\n";
    } catch (Throwable $e) {
        echo "  $name: refused (" . $e->getMessage() . ")\n";
    }
}
