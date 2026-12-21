<?php

declare(strict_types=1);

use SslPlugin\Panel\ProofException;

$setup = static function (array $publicNs = ['ns1.host.tld']): array {
    $zone = new pm_Dns_Zone('a.tld');
    pm_Dns_Record::make($zone, 'NS', 'a.tld.', 'ns1.host.tld.');
    new pm_Domain(10, 'a.tld', 2, '/var/www/vhosts/a.tld/httpdocs', true, $zone);
    new pm_Domain(20, 'c.tld', 3, '/var/www/vhosts/c.tld/httpdocs', true, new pm_Dns_Zone('c.tld'));
    $client  = new pm_Client(2, false, [10]);
    $domains = new Modules_Autoinstallssl_Domains(new Modules_Autoinstallssl_Guard($client, false), '');

    return [new Modules_Autoinstallssl_ProofZones($domains, static fn (string $name): array => $publicNs), $zone];
};
$records = static fn (pm_Dns_Zone $zone, string $type): array => array_map(static fn (pm_Dns_Record $r): string => $r->host . ' ' . $r->value, $zone->getRecordsByType($type));

return [
    'a zone counts as here only when the public name servers are its own' => static function () use ($setup): void {
        [$here] = $setup();
        same(['zone' => 'a.tld', 'local' => true, 'mirror' => false], $here->authority('www.a.tld'));
        [$elsewhere] = $setup(['ns.provider.tld']);
        same(['zone' => 'a.tld', 'local' => false, 'mirror' => true], $elsewhere->authority('a.tld'));
        same(['zone' => '', 'local' => false], $here->authority('c.tld'), 'another customer\'s zone is not looked at');
    },
    'validation records: TXT on the name or a _ host, CNAME only on a _ host, once' => static function () use ($setup, $records): void {
        [$dns, $zone] = $setup();
        $dns->place('a.tld', '_abc.a.tld', 'TXT', 'token-1');
        $dns->place('a.tld', 'a.tld', 'TXT', 'token-2');
        $dns->place('a.tld', '_dnsauth.www.a.tld', 'CNAME', 'xyz.ca-validation.tld');
        $dns->place('a.tld', '_abc.a.tld', 'TXT', 'token-1');
        same(['_abc.a.tld. token-1', 'a.tld. token-2'], $records($zone, 'TXT'));
        same(['_dnsauth.www.a.tld. xyz.ca-validation.tld.'], $records($zone, 'CNAME'));
        $dns->remove('a.tld', '_abc.a.tld', 'TXT', 'token-1');
        same(['a.tld. token-2'], $records($zone, 'TXT'), 'removed again');
    },
    'records that would take over a name in use are refused, whatever the service answers' => static function () use ($setup, $records): void {
        [$dns, $zone] = $setup();
        foreach ([['www.a.tld', 'CNAME', 'evil.tld'], ['a.tld', 'CNAME', 'evil.tld'], ['a.tld', 'TXT', 'v=spf1 include:evil.tld -all'], ['_dmarc.a.tld', 'TXT', 'v=DMARC1; p=none'],
            ['_x.c.tld', 'TXT', 'x'], ['_x.a.tld', 'A', '192.0.2.1'], ['_x.a.tld', 'TXT', "a\"b"], ['_x.a.tld', 'TXT', str_repeat('a', 256)]] as [$host, $type, $value]) {
            throws(ProofException::class, static fn () => $dns->place('a.tld', $host, $type, $value), "$type $host $value");
        }
        same([], $records($zone, 'TXT'));
        same([], $records($zone, 'CNAME'));
    },
    'nothing is placed in another customer\'s zone' => static function () use ($setup): void {
        [$dns] = $setup();
        throws(ProofException::class, static fn () => $dns->place('c.tld', '_x.c.tld', 'TXT', 'v1'));
    },
];
