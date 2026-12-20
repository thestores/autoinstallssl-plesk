<?php

declare(strict_types=1);

use SslPlugin\Store\Record;

/**
 * Two switches Plesk already has for a website, offered where the customer looks at the certificate:
 * the redirect from HTTP to HTTPS (hosting settings) and HSTS (Plesk's SSL It! extension). Nothing is switched
 * by itself; the customer decides per website. A website is only reached through the ownership guard.
 */
final class Modules_Autoinstallssl_Https
{
    /** How long browsers remember HSTS: SSL It! takes 1minute, 6months or 2years. */
    public const HSTS_AGE = '6months';

    public function __construct(private readonly Modules_Autoinstallssl_Guard $guard, private readonly Modules_Autoinstallssl_Domains $domains)
    {
    }

    /**
     * The websites this certificate is for, with what is switched on now. Empty until the certificate is installed.
     *
     * 'mail' and 'webmail' say which certificate those services of the domain use: 'this', 'other', 'server'
     * (the server's own) or '' when the domain has no such service.
     *
     * @return array<int,array{id:int,name:string,redirect:bool,hsts:bool,mail:string,webmail:string}>
     */
    public function sites(Record $record): array
    {
        if ($record->stage !== 'issued' || $record->installed === null) {
            return [];
        }
        $out   = [];
        $entry = (int)($record->installed['key_id'] ?? 0);
        $store = new Modules_Autoinstallssl_Repository($this->guard);
        $which = static fn (?int $bound): string => $bound === null ? '' : ($bound === 0 ? 'server' : ($bound === $entry ? 'this' : 'other'));
        foreach ($record->names as $name) {
            $site = $this->domains->domainFor((string)$name);
            if ($site === null || !$site->hasHosting() || isset($out[(int)$site->getId()])) {
                continue;
            }
            $id       = (int)$site->getId();
            $out[$id] = ['id' => $id, 'name' => (string)$site->getName()] + $this->state($id);
            try {
                $out[$id] += ['mail' => $which($store->mailBound($site)), 'webmail' => $which($store->webmailBound($site))];
            } catch (Throwable $e) {
                $out[$id] += ['mail' => '', 'webmail' => '']; // the line is left out, the switches still work
            }
        }

        return array_values($out);
    }

    /** Can HSTS be offered at all: Plesk's SSL It! extension does it. */
    public function hstsAvailable(): bool
    {
        return is_dir(rtrim((string)PRODUCT_ROOT_D, '/') . '/admin/plib/modules/sslit');
    }

    /**
     * @param string $what redirect | hsts
     * @return string the website's name
     * @throws pm_Exception when the website is not this user's or not one of this certificate's, or Plesk refuses
     */
    public function set(Record $record, int $domainId, string $what, bool $on): string
    {
        $site = $this->guard->domain($domainId);
        $name = (string)$site->getName();
        if (!in_array($domainId, array_column($this->sites($record), 'id'), true)) {
            throw new pm_Exception('This domain is not available.');
        }
        if ($what === 'redirect') {
            pm_ApiCli::call('site', ['--update', $name, '-ssl-redirect', $on ? 'true' : 'false']);
        } elseif ($what === 'hsts') {
            pm_ApiCli::call('extension', $on
                ? ['--call', 'sslit', '--hsts', '-enable', '-domain', $name, '-max-age', self::HSTS_AGE]
                : ['--call', 'sslit', '--hsts', '-disable', '-domain', $name]);
        } else {
            throw new pm_Exception('Unknown switch.');
        }

        return $name;
    }

    /** @return array{redirect:bool,hsts:bool} */
    private function state(int $domainId): array
    {
        try {
            $db       = pm_Bootstrap::getDbAdapter();
            $redirect = (string)$db->fetchOne('SELECT sslRedirect FROM hosting WHERE dom_id = ?', [$domainId]);
            $hsts     = (string)$db->fetchOne("SELECT val FROM dom_param WHERE dom_id = ? AND param = 'ext-sslit-hsts.enabled'", [$domainId]);

            return ['redirect' => $redirect === 'true', 'hsts' => $hsts === '1' || $hsts === 'true'];
        } catch (Throwable $e) {
            return ['redirect' => false, 'hsts' => false];
        }
    }
}
