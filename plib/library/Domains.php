<?php

declare(strict_types=1);

/**
 * The websites of the current owner, as the shared core wants them. Only domains with hosting: a certificate
 * needs a website to be installed on.
 */
final class Modules_Autoinstallssl_Domains implements \SslPlugin\Panel\Domains
{
    /** @var array<string,pm_Domain>|null by lower-case name */
    private ?array $byName = null;

    /** @var array<string,pm_Domain>|null aliases, mail and webmail names, to the website each belongs to */
    private ?array $attached = null;

    /** @var string[] */
    private array $dnsOnly = [];

    public function __construct(private readonly Modules_Autoinstallssl_Guard $guard, private readonly string $email)
    {
    }

    /** @return array<int,array{name:string,type:string,root:string}> */
    public function all(): array
    {
        $rows = [];
        foreach ($this->map() as $name => $domain) {
            $rows[] = ['name' => $name, 'type' => '', 'root' => (string)$domain->getDocumentRoot()];
        }

        return $rows;
    }

    /** @return string[] */
    public function names(): array
    {
        return array_keys($this->map());
    }

    /** @return array{name:string,type:string,root:string}|null */
    public function owner(string $certificateName): ?array
    {
        $domain = $this->domainFor($certificateName);

        return $domain === null ? null : ['name' => strtolower($domain->getName()), 'type' => '', 'root' => (string)$domain->getDocumentRoot()];
    }

    public function contactEmail(): string
    {
        return filter_var($this->email, FILTER_VALIDATE_EMAIL) !== false ? $this->email : '';
    }

    /**
     * The owner's website a certificate name belongs to: the name itself, the domain behind "www." or "*.",
     * or the website an alias, mail or webmail name belongs to.
     */
    public function domainFor(string $certificateName): ?pm_Domain
    {
        $name = strtolower(trim($certificateName));
        $base = str_starts_with($name, '*.') ? substr($name, 2) : $name;
        $map  = $this->map();
        if (isset($map[$base])) {
            return $map[$base];
        }
        if (str_starts_with($name, '*.')) {
            return null;
        }
        if (str_starts_with($name, 'www.') && isset($map[substr($name, 4)])) {
            return $map[substr($name, 4)];
        }
        $attached = $this->attached();

        return $attached[$name] ?? (str_starts_with($name, 'www.') ? ($attached[substr($name, 4)] ?? null) : null);
    }

    /**
     * Names that are no website of their own but belong to one of the owner's websites: its aliases, and the
     * mail and webmail names of a domain with mail. They can be added to an order as extra names.
     *
     * @return string[]
     */
    public function extraNames(): array
    {
        return array_keys($this->attached());
    }

    /** No validation file can be served for a webmail name (the webmail program answers there): a DNS record it is. */
    public function provenByDnsOnly(string $name): bool
    {
        $this->attached();

        return in_array(strtolower(trim($name)), $this->dnsOnly, true);
    }

    /** @return array<string,pm_Domain> name => the website it belongs to */
    private function attached(): array
    {
        if ($this->attached !== null) {
            return $this->attached;
        }
        $map  = $this->map();
        $byId = [];
        foreach ($map as $domain) {
            $byId[(int)$domain->getId()] = $domain;
        }
        $out = [];
        if ($byId === []) {
            return $this->attached = $out;
        }
        $ids = implode(',', array_map('intval', array_keys($byId)));
        $add = static function (string $name, int $id) use (&$out, $map, $byId): bool {
            $name = strtolower(trim($name));
            if ($name === '' || isset($map[$name]) || isset($out[$name]) || !isset($byId[$id])) {
                return false;
            }
            $out[$name] = $byId[$id];

            return true;
        };
        try {
            $db = pm_Bootstrap::getDbAdapter();
            foreach ($db->fetchAll("SELECT dom_id, name FROM domain_aliases WHERE status = 0 AND web = 'true' AND dom_id IN ($ids) ORDER BY name") as $row) {
                $add((string)$row['name'], (int)$row['dom_id']);
            }
            // mail belongs to a main domain; a subdomain has no mail service of its own
            $mail = $db->fetchCol(
                "SELECT d.id FROM domains d JOIN DomainServices s ON s.dom_id = d.id AND s.type = 'mail' AND s.status = 0"
                . " WHERE d.parentDomainId = 0 AND d.id IN ($ids) ORDER BY d.name"
            );
            $webmail = $mail === [] ? [] : $db->fetchPairs(
                "SELECT dom_id, val FROM dom_param WHERE param = 'webmail' AND dom_id IN (" . implode(',', array_map('intval', $mail)) . ')'
            );
            foreach ($mail as $id) {
                $id   = (int)$id;
                $host = strtolower($byId[$id]->getName());
                $add('mail.' . $host, $id);
                if (!in_array(strtolower((string)($webmail[$id] ?? '')), ['', 'none'], true) && $add('webmail.' . $host, $id)) {
                    $this->dnsOnly[] = 'webmail.' . $host;
                }
            }
        } catch (\Throwable $e) {
            pm_Log::err('autoinstallssl: aliases and mail names: ' . $e->getMessage());
        }

        return $this->attached = $out;
    }

    /** The owner's website with this Plesk ID, null when it is not theirs. */
    public function domainById(int $id): ?pm_Domain
    {
        foreach ($this->map() as $domain) {
            if ((int)$domain->getId() === $id) {
                return $domain;
            }
        }

        return null;
    }

    /** The owner's website whose folder holds this path, for the file manager. */
    public function domainOfPath(string $path): ?pm_Domain
    {
        $best = null;
        $long = 0;
        foreach ($this->map() as $domain) {
            $root = rtrim((string)$domain->getDocumentRoot(), '/');
            if ($root !== '' && ($path === $root || str_starts_with($path, $root . '/')) && strlen($root) > $long) {
                $best = $domain;
                $long = strlen($root);
            }
        }

        return $best;
    }

    /**
     * The active DNS zone Plesk keeps for a name: the zone of the owner's domain the name is, or lies under.
     * Only the owner's own domains are looked at, with or without hosting.
     */
    public function zoneFor(string $name): ?pm_Dns_Zone
    {
        $own = [];
        foreach ($this->guard->domains() as $domain) {
            $own[strtolower($domain->getName())] = $domain;
        }
        for ($n = rtrim(strtolower(trim($name)), '.'); substr_count($n, '.') >= 1; $n = substr($n, strpos($n, '.') + 1)) {
            if (!isset($own[$n])) {
                continue;
            }
            try {
                $zone = $own[$n]->getDnsZone();
                if ($zone->isEnabled() && $zone->isMaster() && rtrim(strtolower((string)$zone->getName()), '.') === $n) {
                    return $zone;
                }
            } catch (\Throwable $e) {
                // no zone of its own (a subdomain kept in the parent's zone): look further up
            }
        }

        return null;
    }

    /** @return array<string,pm_Domain> */
    private function map(): array
    {
        if ($this->byName !== null) {
            return $this->byName;
        }
        $map = [];
        foreach ($this->guard->domains() as $domain) {
            if ($domain->hasHosting()) {
                $map[strtolower($domain->getName())] = $domain;
            }
        }
        ksort($map);

        return $this->byName = $map;
    }
}
