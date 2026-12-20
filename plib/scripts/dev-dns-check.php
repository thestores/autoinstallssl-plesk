<?php

declare(strict_types=1);

/**
 * Development only: exercises the DNS validation adapter for one customer against the real panel.
 *   plesk bin extension --exec autoinstallssl dev-dns-check.php <customer login> <domain> [<other customer's domain>]
 * Adds test records to the domain's zone in Plesk and removes them again.
 *   ... dev-dns-check.php <login> <domain> keep     leaves one TXT record _autoinstallssl-check.<domain> = "kept"
 *   ... dev-dns-check.php <login> <domain> drop     removes it
 * Plesk hands a changed zone to the name server only when the script has ended, so the name server's answer
 * is looked at from outside:  dig +short @127.0.0.1 _autoinstallssl-check.<domain> TXT
 */
pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

[$login, $name, $foreign] = [$argv[1] ?? '', strtolower($argv[2] ?? ''), strtolower($argv[3] ?? '')];
$client  = pm_Client::getByLogin($login);
$domains = new Modules_Autoinstallssl_Domains(new Modules_Autoinstallssl_Guard($client), (string)$client->getProperty('email'));
$fail    = 0;
$say     = static function (string $what, bool $ok, string $more = '') use (&$fail): void {
    $fail += $ok ? 0 : 1;
    echo $ok ? 'ok    ' : 'FAIL  ', $what, $more !== '' ? '  (' . $more . ')' : '', "\n";
};
$real = new Modules_Autoinstallssl_ProofZones($domains);
if (in_array($foreign, ['keep', 'drop'], true)) {
    $foreign === 'keep' ? $real->place($name, '_autoinstallssl-check.' . $name, 'TXT', 'kept') : $real->remove($name, '_autoinstallssl-check.' . $name, 'TXT', 'kept');
    echo $foreign === 'keep' ? "placed
" : "removed
";
    exit(0);
}
$here = $real->authority($name);
$say('authority: Plesk keeps a zone for the domain', $here['zone'] === $name, 'zone "' . $here['zone'] . '"');
echo '      public DNS says this server ', $here['local'] ? 'ANSWERS' : 'does NOT answer', " for it (not a check: depends on where the domain's DNS is)\n";
$say('authority: www. and a deeper name fall into the same zone', $real->authority('www.' . $name)['zone'] === $name && $real->authority('_x.a.' . $name)['zone'] === $name);
$say('authority: a domain that is not on this server has no zone', $real->authority('example.org') === ['zone' => '', 'local' => false]);
if ($foreign !== '') {
    $say('guard: another customer\'s zone is not there', $real->authority($foreign)['zone'] === '');
}

$zone = $domains->zoneFor($name);
$ns   = [];
foreach ($zone->getRecordsByType(pm_Dns_Record::TYPE_NS) as $record) {
    $ns[] = rtrim((string)$record->getValue(), '.');
}
$say('authority: local when the public name servers are the zone\'s own', (new Modules_Autoinstallssl_ProofZones($domains, static fn (): array => [strtoupper($ns[0]) . '.']))->authority($name)['local'] === true, $ns[0] ?? '');
$say('authority: not local when the public name servers are somebody else\'s', (new Modules_Autoinstallssl_ProofZones($domains, static fn (): array => ['ns1.dns-provider.example']))->authority($name)['local'] === false);
$say('authority: not local when the public DNS gives no answer', (new Modules_Autoinstallssl_ProofZones($domains, static fn (): array => []))->authority($name)['local'] === false);

$mark  = 'autoinstallssl-check-' . bin2hex(random_bytes(4));
$count = static fn (): int => count($domains->zoneFor($name)->getRecords());
$start = $count();
foreach ([['TXT', '_' . $mark . '.' . $name, $mark . '-value'], ['CNAME', '_' . $mark . 'c.' . $name, $mark . '.dcv.example.com'], ['TXT', $name, $mark . '-apex']] as [$type, $host, $value]) {
    try {
        $real->place($name, $host, $type, $value);
        $real->place($name, $host, $type, $value); // again: must not add a second one
        $say($type . ' ' . ($host === $name ? 'at the domain itself' : 'record') . ': placed once', $count() === $start + 1);
    } catch (Throwable $e) {
        $say($type . ' record: place', false, $e->getMessage());
    }
    $real->remove($name, $host, $type, $value);
    $real->remove($name, $host, $type, $value);
    $say($type . ': removed, nothing else touched', $count() === $start);
}

foreach ([['TXT', '_x.example.org', 'v', 'a host outside the zone'], ['A', '_x.' . $name, '1.2.3.4', 'a record type that is not for validation'], ['TXT', '_x.' . $name, "a\"b", 'a value with a quote'], ['CNAME', '_x.' . $name, 'not a host name', 'a CNAME that is no host name']] as [$type, $host, $value, $what]) {
    try {
        $real->place($name, $host, $type, $value);
        $say('refused: ' . $what, false);
    } catch (\SslPlugin\Panel\ProofException $e) {
        $say('refused: ' . $what, $count() === $start);
    }
}
if ($foreign !== '') {
    try {
        $real->place($foreign, '_x.' . $foreign, 'TXT', 'v');
        $say('guard: no record in another customer\'s zone', false);
    } catch (\SslPlugin\Panel\ProofException $e) {
        $say('guard: no record in another customer\'s zone', true, $e->getMessage());
    }
}

echo $fail === 0 ? "ALL OK\n" : $fail . " FAILED\n";
exit($fail === 0 ? 0 : 1);
