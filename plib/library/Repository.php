<?php

declare(strict_types=1);

/**
 * Plesk's own certificate storage ("SSL/TLS Certificates" of a domain), limited to the domains the guard
 * hands out. Private keys stay there and nowhere else: this class reads them when a request is built or a
 * certificate is installed and never writes them anywhere but back into Plesk.
 *
 * Reading goes through Plesk's database (the command line cannot print a stored key); every change goes through
 * Plesk's own "certificate" and "site" utilities, so Plesk rebuilds the web server configuration itself.
 */
final class Modules_Autoinstallssl_Repository
{
    public function __construct(private readonly Modules_Autoinstallssl_Guard $guard)
    {
    }

    /** @var array<int,true>|null the IDs of the owner's domains, asked once */
    private ?array $ownIds = null;

    /**
     * Second lock: everything here that changes something takes a pm_Domain, and the pages only ever get one
     * from the guard. Should a domain reach this class another way, it is still refused unless it is the owner's.
     *
     * @throws pm_Exception
     */
    private function own(pm_Domain $domain): void
    {
        $this->ownIds ??= array_fill_keys(array_keys($this->guard->domains()), true);
        if (!isset($this->ownIds[(int)$domain->getId()])) {
            throw new pm_Exception('This domain is not available.');
        }
    }

    /**
     * Entries in the storage of the owner's domains (of one domain when $domainId is given).
     *
     * @return array<int,array{id:int,name:string,domain_id:int,key:string,csr:string,certificate:string,chain:string}>
     */
    public function entries(?int $domainId = null): array
    {
        $ids = $this->ownIds();
        if ($domainId !== null) {
            $ids = in_array($domainId, $ids, true) ? [$domainId] : [];
        }

        return $this->select($ids);
    }

    /** One entry by its Plesk ID, null when it is not in the storage of one of the owner's domains. */
    public function entry(int $id): ?array
    {
        return $id > 0 ? ($this->select($this->ownIds(), $id)[0] ?? null) : null;
    }

    /** @return int[] the owner's domain IDs, asked once per instance */
    private function ownIds(): array
    {
        $this->ownIds ??= array_fill_keys(array_keys($this->guard->domains()), true);

        return array_keys($this->ownIds);
    }

    /**
     * @param int[] $domainIds
     * @return array<int,array{id:int,name:string,domain_id:int,key:string,csr:string,certificate:string,chain:string}>
     */
    private function select(array $domainIds, ?int $entryId = null): array
    {
        if ($domainIds === []) {
            return [];
        }
        $rows = pm_Bootstrap::getDbAdapter()->fetchAll(
            'SELECT c.id, c.name, c.pvt_key, c.csr, c.cert, c.ca_cert, d.id AS domain_id'
            . ' FROM certificates c JOIN Repository r ON r.component_id = c.id JOIN domains d ON d.cert_rep_id = r.rep_id'
            . ' WHERE d.id IN (' . implode(',', array_map('intval', $domainIds)) . ')'
            . ($entryId !== null ? ' AND c.id = ' . (int)$entryId : '')
            . ' ORDER BY c.id DESC'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'          => (int)$row['id'],
                'name'        => (string)$row['name'],
                'domain_id'   => (int)$row['domain_id'],
                'key'         => self::text($row['pvt_key']),
                'csr'         => self::text($row['csr']),
                'certificate' => self::text($row['cert']),
                'chain'       => self::text($row['ca_cert']),
            ];
        }

        return $out;
    }

    /** The entry a website uses now, null when it uses none of its own. */
    public function bound(pm_Domain $domain): ?array
    {
        $id = (int)pm_Bootstrap::getDbAdapter()->fetchOne('SELECT certificate_id FROM hosting WHERE dom_id = ?', [(int)$domain->getId()]);
        if ($id <= 0) {
            return null;
        }
        $domainId = (int)$domain->getId();

        return in_array($domainId, $this->ownIds(), true) ? ($this->select([$domainId], $id)[0] ?? null) : null;
    }

    /**
     * Adds an entry and returns it. A key needs a request or a certificate next to it: Plesk takes no bare key.
     *
     * @throws Modules_Autoinstallssl_PleskException
     */
    public function create(pm_Domain $domain, string $name, string $key, string $csr = '', string $certificate = '', string $chain = ''): array
    {
        $this->utility('--create', $domain, $name, $key, $csr, $certificate, $chain);
        foreach ($this->entries((int)$domain->getId()) as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }
        throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('Plesk did not keep the new private key.'));
    }

    /** Puts the issued certificate next to the key of an existing entry. */
    public function update(pm_Domain $domain, array $entry, string $certificate, string $chain): void
    {
        $this->utility('--update', $domain, $entry['name'], $entry['key'], $entry['csr'], $certificate, $chain);
    }

    /** False when Plesk keeps the entry (a website still uses it) or it is already gone. */
    public function remove(pm_Domain $domain, string $name): bool
    {
        $this->own($domain);
        try {
            pm_ApiCli::call('certificate', ['--remove', $name, '-domain', $domain->getName()]);
        } catch (pm_Exception $e) {
            return false;
        }

        return true;
    }

    /**
     * Makes the website use the entry. Only ever called for an entry that holds a certificate: Plesk accepts
     * an entry with a key alone, reports success and goes on serving its default certificate.
     */
    public function bind(pm_Domain $domain, array $entry): void
    {
        $this->own($domain);
        if ($entry['certificate'] === '') {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('This entry has no certificate yet, so the website cannot use it.'));
        }
        try {
            pm_ApiCli::call('site', ['--update', $domain->getName(), '-ssl', 'true', '-certificate-name', $entry['name']]);
        } catch (pm_Exception $e) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('Plesk could not put the certificate on the website.') . ' ' . self::reason($e));
        }
    }

    /**
     * The entry the mail service of a domain uses: its Plesk ID, 0 when it uses the server's own certificate,
     * null when the domain has no mail service (a subdomain never has one).
     */
    public function mailBound(pm_Domain $domain): ?int
    {
        $db     = pm_Bootstrap::getDbAdapter();
        $params = $db->fetchOne(
            "SELECT s.parameters_id FROM DomainServices s JOIN domains d ON d.id = s.dom_id"
            . " WHERE s.dom_id = ? AND s.type = 'mail' AND s.status = 0 AND d.parentDomainId = 0",
            [(int)$domain->getId()]
        );
        if ($params === false || $params === null) {
            return null;
        }

        return (int)$db->fetchOne("SELECT value FROM Parameters WHERE id = ? AND parameter = 'mail_certificate_id'", [(int)$params]);
    }

    /** The same for webmail; null when the domain has no webmail. */
    public function webmailBound(pm_Domain $domain): ?int
    {
        $db   = pm_Bootstrap::getDbAdapter();
        $kind = $db->fetchOne("SELECT val FROM dom_param WHERE dom_id = ? AND param = 'webmail'", [(int)$domain->getId()]);
        if (in_array(strtolower((string)$kind), ['', 'none'], true)) {
            return null;
        }

        return (int)$db->fetchOne("SELECT val FROM dom_param WHERE dom_id = ? AND param = 'webmail_certificate_id'", [(int)$domain->getId()]);
    }

    /** Is SSL It!'s "Keep websites secured" switched on for the subscription this website belongs to. */
    public function keepSecured(pm_Domain $domain): bool
    {
        try {
            $db   = pm_Bootstrap::getDbAdapter();
            $main = (int)$db->fetchOne('SELECT IF(webspace_id > 0, webspace_id, id) FROM domains WHERE id = ?', [(int)$domain->getId()]);

            return $main > 0 && strtolower((string)$db->fetchOne(
                "SELECT p.value FROM Subscriptions s JOIN SubscriptionProperties p ON p.subscription_id = s.id"
                . " WHERE s.object_type = 'domain' AND s.object_id = ? AND p.name = 'urn:ext:sslit:plan-item-sdk:keep-secured'",
                [$main]
            )) === 'true';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Does the mail service or the webmail of the domain use this entry. */
    public function usedByMail(pm_Domain $domain, int $id): bool
    {
        return $id > 0 && ($this->mailBound($domain) === $id || $this->webmailBound($domain) === $id);
    }

    /** Makes the mail service (IMAP, POP3, SMTP) or the webmail of a domain use the entry. */
    public function bindMail(pm_Domain $domain, array $entry, bool $webmail = false): void
    {
        $this->own($domain);
        if ($entry['certificate'] === '') {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('This entry has no certificate yet.'));
        }
        try {
            pm_ApiCli::call('domain_pref', ['--update', $domain->getName(), $webmail ? '-webmail_certificate' : '-mail_certificate', $entry['name']]);
        } catch (pm_Exception $e) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t($webmail ? 'Plesk could not put the certificate on webmail.' : 'Plesk could not put the certificate on mail.') . ' ' . self::reason($e));
        }
    }

    private function utility(string $command, pm_Domain $domain, string $name, string $key, string $csr, string $certificate, string $chain): void
    {
        $this->own($domain);
        $folder = rtrim(pm_Context::getVarDir(), '/') . '/tmp';
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('The extension cannot write to its own folder.'));
        }
        $files = [];
        $put   = static function (string $content) use ($folder, &$files): string {
            $file = $folder . '/' . bin2hex(random_bytes(12));
            $old  = umask(0077);
            $ok   = @file_put_contents($file, rtrim($content) . "\n", LOCK_EX);
            umask($old);
            if ($ok === false) {
                throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('The extension cannot write to its own folder.'));
            }

            return $files[] = $file;
        };
        try {
            $arguments = [$command, $name, '-domain', $domain->getName(), '-key-file', $put($key)];
            if ($csr !== '') {
                array_push($arguments, '-csr-file', $put($csr));
            }
            if ($certificate !== '') {
                array_push($arguments, '-cert-file', $put($certificate));
                if ($chain !== '') {
                    array_push($arguments, '-cacert-file', $put($chain));
                }
            }
            pm_ApiCli::call('certificate', $arguments);
        } catch (pm_Exception $e) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('Plesk did not accept the certificate data.') . ' ' . self::reason($e));
        } finally {
            foreach ($files as $file) {
                @unlink($file); // the key was on disk for the length of one call, readable by Plesk only
            }
        }
    }

    /** Plesk keeps these columns URL-encoded on some versions and plain on others. */
    private static function text(mixed $value): string
    {
        $value = trim((string)$value);
        if ($value !== '' && !str_contains($value, "\n") && (str_contains($value, '%0A') || str_contains($value, '-----BEGIN+') || str_starts_with($value, '%2D'))) {
            $value = trim(urldecode($value));
        }

        return $value;
    }

    private static function reason(pm_Exception $e): string
    {
        $line = trim((string)preg_replace('/\s+/', ' ', $e->getMessage()));

        return strlen($line) > 300 ? substr($line, 0, 300) . '…' : $line;
    }
}
