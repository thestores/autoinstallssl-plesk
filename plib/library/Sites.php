<?php

declare(strict_types=1);

use SslPlugin\Order\CertBundle;

/**
 * The certificate each website uses. Installing means: the certificate joins its key in the website's
 * storage entry (or a new entry is made), then the website is pointed at that entry and Plesk is asked what
 * the website uses now.
 */
final class Modules_Autoinstallssl_Sites implements \SslPlugin\Panel\Sites
{
    public function __construct(
        private readonly Modules_Autoinstallssl_Repository $repository,
        private readonly Modules_Autoinstallssl_Domains $domains,
        private readonly string $label = 'SSL plugin',
    ) {
    }

    /** @return array{fingerprint:string,certificate:string,key:string,chain:string}|null */
    public function current(string $domain): ?array
    {
        $site  = $this->domains->domainFor($domain);
        $entry = $site === null ? null : $this->repository->bound($site);
        if ($entry === null || $entry['certificate'] === '') {
            return null;
        }

        return [
            'fingerprint' => CertBundle::fingerprintOf($entry['certificate']),
            'certificate' => $entry['certificate'],
            'key'         => $entry['key'],
            'chain'       => $entry['chain'],
        ];
    }

    public function fingerprint(string $domain): string
    {
        return $this->current($domain)['fingerprint'] ?? '';
    }

    /**
     * Plesk gives the customer other ways to put a certificate on a website (SSL It!, Let's Encrypt, an upload):
     * one that was put there after ours and is valid is their choice and is not replaced by the regular run.
     */
    public function leavesOtherCertificates(): bool
    {
        return true;
    }

    /**
     * What the owner should know about these websites: Plesk's own "Keep websites secured" may act on them.
     *
     * @param string[] $names
     * @return array<int,array{title:string,text:string}>
     */
    public function hints(array $names): array
    {
        $on = [];
        foreach ($names as $name) {
            $site = $this->domains->domainFor((string)$name);
            if ($site !== null && $this->repository->keepSecured($site)) {
                $on[] = strtolower($site->getName());
            }
        }
        if ($on === []) {
            return [];
        }

        return [[
            'title' => Modules_Autoinstallssl_Text::t('"Keep websites secured" is switched on in Plesk'),
            'text'  => Modules_Autoinstallssl_Text::t('It is a feature of Plesk (SSL It!) for {names}. While this certificate is valid it is left alone. Should it run out or be removed, Plesk may put a free certificate from Let\'s Encrypt on the website; this page then shows that and lets you put this one back.', ['names' => implode(', ', array_unique($on))]),
        ]];
    }

    public function install(string $domain, string $certificate, string $key, string $chain): void
    {
        $site = $this->domains->domainFor($domain);
        if ($site === null) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('This domain is not one of your websites.'));
        }
        $public = Modules_Autoinstallssl_Keys::publicPart($key);
        if ($public === '') {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('The private key of this certificate could not be read.'));
        }
        $print = CertBundle::fingerprintOf($certificate);

        // the entry in this website's storage that already holds the key, if there is one
        $entry = null;
        foreach ($this->repository->entries((int)$site->getId()) as $candidate) {
            if (Modules_Autoinstallssl_Keys::publicPart($candidate['key']) !== $public) {
                continue;
            }
            if ($candidate['certificate'] !== '' && CertBundle::fingerprintOf($candidate['certificate']) === $print) {
                $entry = $candidate; // exactly this certificate is stored already
                break;
            }
            $entry ??= $candidate;
        }

        if ($entry === null) {
            $name  = substr($this->label . ' ' . strtolower($site->getName()), 0, 200) . ' ' . gmdate('Y-m-d His') . ' ' . bin2hex(random_bytes(2));
            $entry = $this->repository->create($site, $name, $key, '', $certificate, $chain);
        } elseif ($entry['certificate'] === '' || CertBundle::fingerprintOf($entry['certificate']) !== $print) {
            $this->repository->update($site, $entry, $certificate, $chain);
            $entry = $this->repository->entry($entry['id']) ?? $entry;
        }

        $before = $this->repository->bound($site);
        $this->repository->bind($site, $entry);
        $this->alongside($site, $entry, $before, $certificate);
    }

    /**
     * The daily-run side of "mail follows the website": mail or webmail that still uses a certificate of this
     * domain that has run out moves to the website's certificate, when that one is valid (and, for webmail,
     * names it). This is what ends the time a mail service was left on its older certificate.
     *
     * @return int how many were moved
     */
    public function mailCatchUp(): int
    {
        $moved = 0;
        foreach ($this->domains->names() as $name) {
            try {
                $site = $this->domains->domainFor($name);
                $mail = $site === null ? null : $this->repository->mailBound($site);
                if ($site === null || $mail === null) {
                    continue;
                }
                $now = $this->repository->bound($site);
                if ($now === null || self::expired($now['certificate'])) {
                    continue;
                }
                $stored = [];
                foreach ($this->repository->entries((int)$site->getId()) as $candidate) {
                    $stored[$candidate['id']] = $candidate;
                }
                $ranOut = static fn (int $id): bool => $id !== $now['id'] && isset($stored[$id]) && self::expired($stored[$id]['certificate']);
                if ($ranOut($mail)) {
                    $this->repository->bindMail($site, $now);
                    $moved++;
                }
                $webmail = $this->repository->webmailBound($site);
                if ($webmail !== null && $ranOut($webmail) && self::names($now['certificate'], 'webmail.' . strtolower($site->getName()))) {
                    $this->repository->bindMail($site, $now, true);
                    $moved++;
                }
            } catch (\Throwable $e) {
                pm_Log::err('autoinstallssl: mail certificate of ' . $name . ': ' . $e->getMessage());
            }
        }

        return $moved;
    }

    /**
     * Mail and webmail of the domain follow the website: they get the certificate when they had none, or had
     * the one the website used until now. A certificate the customer chose for mail on purpose stays. Webmail
     * only gets a certificate that names it. Mail stays on the website's previous certificate when that one
     * names mail.<domain>, the new one does not and the previous one is still valid: a mail program set to
     * mail.<domain> would get a name warning otherwise (mailCatchUp() moves it once the old one has run out).
     * A failure here never undoes the website's certificate.
     *
     * @param array{id:int,certificate:string}|null $before the entry the website used until now
     */
    private function alongside(pm_Domain $site, array $entry, ?array $before, string $certificate): void
    {
        try {
            $mail = $this->repository->mailBound($site);
            if ($mail === null) {
                return;
            }
            $host    = strtolower($site->getName());
            $old     = (int)($before['id'] ?? 0);
            $follows = static fn (int $now): bool => ($now === 0 || $now === $old) && $now !== $entry['id'];
            $keeps   = $mail !== 0 && $before !== null && !self::names($certificate, 'mail.' . $host)
                && self::names($before['certificate'], 'mail.' . $host) && !self::expired($before['certificate']);
            // mail that was left on an older certificate of ours comes along once a new one names mail.<domain>
            $returns = $mail !== 0 && $mail !== $entry['id'] && self::names($certificate, 'mail.' . $host) && $this->ours($mail);
            if (($follows($mail) && !$keeps) || $returns) {
                $this->repository->bindMail($site, $entry);
            }
            $webmail = $this->repository->webmailBound($site);
            if ($webmail !== null && $follows($webmail) && self::names($certificate, 'webmail.' . $host)) {
                $this->repository->bindMail($site, $entry, true);
            }
        } catch (\Throwable $e) {
            pm_Log::err('autoinstallssl: mail certificate of ' . $site->getName() . ': ' . $e->getMessage());
        }
    }

    /** Was this storage entry made by the extension (they carry its name in front). */
    private function ours(int $id): bool
    {
        $entry = $this->repository->entry($id);

        return $entry !== null && (str_starts_with($entry['name'], $this->label . ' ') || str_starts_with($entry['name'], 'SSL plugin '));
    }

    /** True when the certificate has run out or cannot be read. */
    private static function expired(string $certificate): bool
    {
        $data = $certificate === '' ? false : @openssl_x509_parse($certificate);

        return !is_array($data) || (int)($data['validTo_time_t'] ?? 0) <= time();
    }

    /** Does the certificate carry this name, itself or through a wildcard one level up. */
    private static function names(string $certificate, string $host): bool
    {
        $data  = @openssl_x509_parse($certificate);
        $names = [];
        foreach (explode(',', (string)($data['extensions']['subjectAltName'] ?? '')) as $part) {
            $part = trim($part);
            if (stripos($part, 'DNS:') === 0) {
                $names[] = strtolower(substr($part, 4));
            }
        }

        return in_array($host, $names, true) || in_array('*' . substr($host, (int)strpos($host, '.')), $names, true);
    }

    public function restore(string $domain, array $previous): bool
    {
        if (($previous['key'] ?? '') === '' || ($previous['certificate'] ?? '') === '') {
            return false;
        }
        try {
            $this->install($domain, $previous['certificate'], $previous['key'], (string)($previous['chain'] ?? ''));
        } catch (\SslPlugin\Panel\PanelException $e) {
            return false;
        }

        return true;
    }
}
