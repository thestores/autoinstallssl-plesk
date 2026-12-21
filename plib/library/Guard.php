<?php

declare(strict_types=1);

/**
 * The wall between customers.
 *
 * Extension code runs as Plesk's own user for everybody, so nothing below this class may take a domain from a
 * request without asking here first. Every page and every background step gets its domains from domains()
 * or passes the domain through domain(); there is no other way to a pm_Domain in this extension.
 *
 * Rule: a customer sees the domains of their own subscriptions; a reseller sees their own domains only (not
 * their customers'); the administrator sees all.
 *
 * The administrator's OWN certificate list is narrower ($only): the administrator's own websites, plus the
 * websites the certificates already on that list were made for. An order for a customer's website belongs
 * on the customer's list, where the administrator places it in the customer's name (see IndexController).
 *
 * On top of that the hosting provider can switch the extension off in a service plan or in one subscription
 * (permission PERMISSION, see hooks/Permissions.php). The pages follow the switch. The background job does
 * not ($plan = false): a certificate that is already there keeps being renewed and installed, so switching
 * the permission off never lets a website run into an expired certificate.
 */
final class Modules_Autoinstallssl_Guard
{
    public const PERMISSION = 'manage_autoinstallssl';

    /**
     * @param bool $plan true: only domains whose subscription has the permission (the pages);
     *                   false: every domain of the user (the background job)
     * @param int[]|null $only when set: nothing but the domains with these Plesk IDs
     */
    public function __construct(private readonly pm_Client $client, private readonly bool $plan = true, private readonly ?array $only = null)
    {
    }

    /**
     * The guard of the administrator's own list: the administrator's own domains and those of $kept (names of
     * the certificates already on the list, whoever owns the website now). The pages and the background job use
     * the same one, so a run never reaches further than the page does.
     *
     * @param string[] $kept
     */
    public static function forAdminsOwnList(pm_Client $admin, array $kept): self
    {
        $ids = [];
        try {
            foreach (pm_Domain::getDomainsByClient($admin) as $domain) {
                $ids[(int)$domain->getId()] = true;
            }
        } catch (\Throwable $e) {
            // no domain of their own
        }
        if ($kept !== []) {
            $all = new Modules_Autoinstallssl_Domains(new self($admin), '');
            foreach ($kept as $name) {
                $domain = is_string($name) && $name !== '' ? $all->domainFor($name) : null;
                if ($domain !== null) {
                    $ids[(int)$domain->getId()] = true;
                }
            }
        }

        return new self($admin, true, array_keys($ids));
    }

    /**
     * The guard of one owner's list: the administrator's own list (see forAdminsOwnList) or a customer's domains.
     *
     * @param bool $plan see the constructor: true for the pages of a customer's own session
     */
    public static function forOwner(pm_Client $client, \SslPlugin\Store\StoreData $list, bool $plan): self
    {
        return $client->isAdmin() ? self::forAdminsOwnList($client, self::kept($list)) : new self($client, $plan);
    }

    /**
     * The names of the certificates on a list, ordered and installed.
     *
     * @return string[]
     */
    public static function kept(\SslPlugin\Store\StoreData $list): array
    {
        $kept = [];
        foreach ($list->all() as $one) {
            foreach (array_merge((array)$one->names, (array)($one->installed['names'] ?? [])) as $name) {
                $kept[] = (string)$name;
            }
        }

        return array_values(array_unique($kept));
    }

    public static function forSession(): self
    {
        return new self(pm_Session::getClient());
    }

    public function isAdmin(): bool
    {
        return $this->client->isAdmin();
    }

    /** May this user open the pages at all: the administrator always, anybody else with at least one domain. */
    public function allowed(): bool
    {
        return $this->client->isAdmin() || $this->domains() !== [];
    }

    /**
     * Every domain the current user may manage here, with hosting or not.
     *
     * @return pm_Domain[] keyed by domain ID
     */
    public function domains(): array
    {
        $list = $this->client->isAdmin() ? pm_Domain::getAllDomains() : pm_Domain::getDomainsByClient($this->client);
        $out  = [];
        $all  = $this->client->isAdmin() || !$this->plan;
        foreach ($list as $domain) {
            if ($this->only !== null && !in_array((int)$domain->getId(), $this->only, true)) {
                continue;
            }
            if ($all || $domain->hasPermission(self::PERMISSION)) {
                $out[(int)$domain->getId()] = $domain;
            }
        }

        return $out;
    }

    /**
     * The domain with this ID, when the current user may manage it.
     *
     * @throws pm_Exception when the domain does not exist or belongs to somebody else (same message for both,
     *                      so the answer does not tell whether an ID exists)
     */
    public function domain(int $domainId): pm_Domain
    {
        if ($domainId > 0 && $this->client->hasAccessToDomain($domainId)) {
            $domains = $this->domains();
            if (isset($domains[$domainId])) {
                return $domains[$domainId];
            }
        }
        throw new pm_Exception('This domain is not available.');
    }
}
