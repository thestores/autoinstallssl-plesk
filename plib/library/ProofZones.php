<?php

declare(strict_types=1);

use SslPlugin\Panel\ProofException;

/**
 * The validation record in the domain's DNS zone, when that zone is kept in Plesk AND the world asks this
 * server for it.
 *
 * Plesk creates a zone for every domain by default, also when the domain's DNS really lives at a registrar or
 * a DNS provider. A record placed in such a zone is never seen by the certificate authority, and the customer
 * would wait for nothing. So a zone only counts as "here" when the name servers the public DNS names for the
 * domain are the ones of this zone (same names, or they point at this server). Otherwise the customer is shown
 * the record to add where the DNS is managed; it is placed in the Plesk zone as well (see authority()), in case
 * the name servers that answer take their records from this server.
 *
 * Zones are only ever taken from the owner's own domains (through the guard), so one customer cannot place a
 * record in another customer's zone.
 */
final class Modules_Autoinstallssl_ProofZones implements \SslPlugin\Panel\ProofZones
{
    public const TYPES = ['TXT', 'CNAME'];
    private const TTL  = 300;

    /** @var array<string,array{zone:string,local:bool,mirror?:bool}> one lookup per name and request */
    private array $known = [];

    /** @param (\Closure(string):string[])|null $publicNameServers the name servers the public DNS gives for a name (tests) */
    public function __construct(private readonly Modules_Autoinstallssl_Domains $domains, private readonly ?\Closure $publicNameServers = null)
    {
    }

    /**
     * 'mirror' says: Plesk keeps this zone although other name servers answer for the domain (or it could not be
     * told). The record is then placed here as well, for servers that take their zones from Plesk (a hidden
     * primary, a DNS service fed by an extension), and the customer still sees it.
     *
     * @return array{zone:string,local:bool,mirror?:bool} zone is '' when Plesk keeps no active zone for the name
     */
    public function authority(string $name): array
    {
        $name = self::plain($name);
        if (isset($this->known[$name])) {
            return $this->known[$name];
        }
        $zone = $this->domains->zoneFor($name);
        if ($zone === null) {
            return $this->known[$name] = ['zone' => '', 'local' => false];
        }
        $zoneName = self::plain((string)$zone->getName());
        try {
            $local = $this->answersHere($zone, $zoneName);
        } catch (\Throwable $e) {
            $local = false; // when in doubt the customer is shown the record; nothing is placed where nobody looks
        }

        return $this->known[$name] = ['zone' => $zoneName, 'local' => $local, 'mirror' => !$local];
    }

    /**
     * Adds the record unless the very same one is already there.
     *
     * @throws ProofException with a reason the customer can read
     */
    public function place(string $zone, string $host, string $type, string $value): void
    {
        [$zone, $host, $type, $value] = $this->checked($zone, $host, $type, $value);
        $dnsZone = $this->domains->zoneFor($zone);
        if ($dnsZone === null || self::plain((string)$dnsZone->getName()) !== $zone) {
            throw new ProofException(Modules_Autoinstallssl_Text::t('The DNS zone of this domain is not kept in Plesk.'));
        }
        try {
            if ($this->find($dnsZone, $host, $type, $value) !== []) {
                return;
            }
            $record = new pm_Dns_Record();
            $record->setZone($dnsZone)->setType($type)->setHost($host . '.')->setValue($type === 'CNAME' ? $value . '.' : $value);
            try {
                $record->setTtl(self::TTL);
            } catch (\Throwable $e) {
                // a Plesk without a time-to-live per record uses the zone's own
            }
            $record->save();
        } catch (\Throwable $e) {
            pm_Log::err('autoinstallssl: DNS record: ' . $e->getMessage());
            throw new ProofException(Modules_Autoinstallssl_Text::t('Plesk could not add the DNS record. Please add it under Hosting & DNS, DNS Settings.'));
        }
    }

    /** Removes a record this class added earlier; a record that is no longer there is fine. */
    public function remove(string $zone, string $host, string $type, string $value): void
    {
        try {
            [$zone, $host, $type, $value] = $this->checked($zone, $host, $type, $value);
            $dnsZone = $this->domains->zoneFor($zone);
            if ($dnsZone === null || self::plain((string)$dnsZone->getName()) !== $zone) {
                return;
            }
            foreach ($this->find($dnsZone, $host, $type, $value) as $record) {
                $record->remove();
            }
        } catch (\Throwable $e) {
            // a leftover validation record harms nothing; it is tried again with the next cleanup
        }
    }

    /** Do the name servers the public DNS names for this zone belong to this Plesk zone. */
    private function answersHere(pm_Dns_Zone $zone, string $zoneName): bool
    {
        $public = array_values(array_unique(array_filter(array_map([self::class, 'plain'], $this->publicNameServers !== null ? ($this->publicNameServers)($zoneName) : self::lookUp($zoneName)))));
        if ($public === []) {
            return false;
        }
        $own = [];
        foreach ($zone->getRecordsByType(pm_Dns_Record::TYPE_NS) as $record) {
            if (self::plain((string)$record->getHost()) === $zoneName) {
                $own[] = self::plain((string)$record->getValue());
            }
        }
        if (array_intersect($public, $own) !== []) {
            return true;
        }
        // other names for the same machine: the public name servers point at an address this zone's own name servers have
        $addresses = [];
        foreach ([pm_Dns_Record::TYPE_A, pm_Dns_Record::TYPE_AAAA] as $type) {
            foreach ($zone->getRecordsByType($type) as $record) {
                if (in_array(self::plain((string)$record->getHost()), $own, true)) {
                    $addresses[] = strtolower((string)$record->getValue());
                }
            }
        }
        foreach ($addresses === [] ? [] : $public as $host) {
            if (array_intersect((array)@gethostbynamel($host), $addresses) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name servers of the closest delegation at or above a name, as the public DNS sees it.
     * The server's own resolver is used unless it is this machine itself (then it would answer from the very
     * zone in question); in that case a public resolver is asked over HTTPS.
     *
     * @return string[]
     */
    private static function lookUp(string $name): array
    {
        $own = self::resolverIsThisMachine();
        for ($n = $name; substr_count($n, '.') >= 1; $n = substr($n, strpos($n, '.') + 1)) {
            $hosts = $own ? self::overHttps($n) : array_column((array)@dns_get_record($n, DNS_NS), 'target');
            if ($hosts !== []) {
                return $hosts;
            }
        }

        return [];
    }

    private static function resolverIsThisMachine(): bool
    {
        foreach ((array)@file('/etc/resolv.conf') as $line) {
            if (preg_match('/^\s*nameserver\s+(\S+)/', (string)$line, $m) === 1) {
                return str_starts_with($m[1], '127.') || $m[1] === '::1' || in_array($m[1], (array)@gethostbynamel((string)gethostname()), true);
            }
        }

        return false;
    }

    /** @return string[] */
    private static function overHttps(string $name): array
    {
        foreach (['https://cloudflare-dns.com/dns-query', 'https://dns.google/resolve'] as $resolver) {
            $curl = curl_init($resolver . '?type=NS&name=' . rawurlencode($name));
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => ['accept: application/dns-json'], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            $data = json_decode((string)curl_exec($curl), true);
            curl_close($curl);
            if (is_array($data) && ($data['Status'] ?? -1) === 0) {
                $hosts = [];
                foreach ((array)($data['Answer'] ?? []) as $row) {
                    if (is_array($row) && (int)($row['type'] ?? 0) === 2 && self::plain((string)($row['name'] ?? '')) === $name) {
                        $hosts[] = (string)($row['data'] ?? '');
                    }
                }

                return $hosts;
            }
        }

        return [];
    }

    /** @return pm_Dns_Record[] the records of the zone that are exactly this one */
    private function find(pm_Dns_Zone $zone, string $host, string $type, string $value): array
    {
        $found = [];
        foreach ($zone->getRecordsByType($type) as $record) {
            $data = (string)$record->getValue();
            if (self::plain((string)$record->getHost()) === $host && ($type === 'CNAME' ? self::plain($data) : trim($data, " \t\"")) === $value) {
                $found[] = $record;
            }
        }

        return $found;
    }

    /** @return array{0:string,1:string,2:string,3:string} */
    private function checked(string $zone, string $host, string $type, string $value): array
    {
        $zone  = self::plain($zone);
        $host  = self::plain($host);
        $type  = strtoupper(trim($type));
        $value = trim($value);
        if ($type === 'CNAME') {
            $value = self::plain($value);
        }
        $label = '/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?$/';
        // Whatever the certificate service answers, a validation record never takes the place of a name that is in
        // use: a CNAME only ever goes on a host of its own (first label "_..."), a TXT record never carries a
        // mail policy (SPF, DKIM, DMARC: "v=..."), which a second one at the same name would break.
        if (!in_array($type, self::TYPES, true) || $zone === '' || preg_match($label, $host) !== 1 || ($host !== $zone && !str_ends_with($host, '.' . $zone))
            || ($type === 'CNAME' && !str_starts_with($host, '_'))) {
            throw new ProofException(Modules_Autoinstallssl_Text::t('The certificate authority gave a DNS record the plugin does not accept.'));
        }
        if ($value === '' || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f"\\\\]/', $value) === 1 || ($type === 'CNAME' && preg_match($label, $value) !== 1)
            || ($type === 'TXT' && preg_match('/^v\s*=/i', $value) === 1)) {
            throw new ProofException(Modules_Autoinstallssl_Text::t('The certificate authority gave a DNS record value the plugin does not accept.'));
        }

        return [$zone, $host, $type, $value];
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}
