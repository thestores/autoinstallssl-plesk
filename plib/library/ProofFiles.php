<?php

declare(strict_types=1);

use SslPlugin\Panel\ProofException;
use SslPlugin\Panel\ProofNames;

/**
 * Puts the validation file where the certificate authority will find it.
 *
 * Two places, because Plesk serves the validation folder in two ways:
 *   1. the website's own folder, written through Plesk's file manager as the system user of the subscription
 *      (the extension itself never writes into a customer's folder);
 *   2. Plesk's shared folder: where nginx is in front, Plesk's Sectigo extension answers
 *      /.well-known/pki-validation/ of EVERY website from one folder only root may write (fileauth.txt
 *      excepted: that one has a rule of its own and comes from the website's folder). The root helper
 *      "proof-file" writes there. Linux only: on Windows IIS answers from the website's own folder, the shared
 *      folder does not exist at this path and the helper is never called.
 *
 * Because the shared folder shows a file on every website of the server, a file is only put there when it
 * proves nothing for another customer: strangers() names the websites of this server that are not the owner's,
 * and the shared Prover then asks for a DNS record instead.
 */
final class Modules_Autoinstallssl_ProofFiles implements \SslPlugin\Panel\SharedProofFiles
{
    private const SHARED_ROOT = '/var/www/vhosts/default/htdocs';

    /** answered from the website's own folder by its own rule, never from the shared folder */
    private const OWN_RULE = 'fileauth.txt';

    /**
     * @param (\Closure(string):bool)|null $onThisServer is a name a website of this server, or does it point here (tests)
     * @param string|null $sharedRoot the shared folder's parent (tests)
     */
    public function __construct(
        private readonly Modules_Autoinstallssl_Domains $domains,
        private readonly ?\Closure $onThisServer = null,
        private readonly ?string $sharedRoot = null,
    ) {
    }

    public function strangers(string $fileName, array $names): array
    {
        if (!$this->sharedUsed($fileName)) {
            return [];
        }
        $out = [];
        foreach ($names as $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '' || str_starts_with($name, '*.') || $this->domains->domainFor($name) !== null) {
                continue;
            }
            if (($this->onThisServer ?? self::onThisServer(...))($name)) {
                $out[] = $name;
            }
        }

        return array_values(array_unique($out));
    }

    public function place(string $websiteFolder, string $fileName, string $content): string
    {
        // the core's rule, and printable text only: the server folder's root helper takes nothing else either
        if (!ProofNames::fileAllowed($fileName, $content) || preg_match('/[^\x09\x0a\x0d\x20-\x7e]/', $content) === 1) {
            throw new ProofException(Modules_Autoinstallssl_Text::t('The certificate authority gave a file name the plugin does not accept.'));
        }
        $domain = $this->domains->domainOfPath($websiteFolder);
        if ($domain === null || rtrim((string)$domain->getDocumentRoot(), '/') !== rtrim($websiteFolder, '/')) {
            throw new ProofException(Modules_Autoinstallssl_Text::t('The folder of this website could not be found.'));
        }
        $folder = rtrim($websiteFolder, '/') . '/' . ProofNames::FOLDER;
        $path   = $folder . '/' . $fileName;
        try {
            $files = new pm_FileManager((int)$domain->getId());
            if (!($files->fileExists($path) && !$files->isDir($path) && $files->fileGetContents($path) === $content)) {
                if (!$files->fileExists($folder)) {
                    $files->mkdir($folder, '0755', true);
                }
                $files->filePutContents($path, $content);
            }
        } catch (\Throwable $e) {
            throw new ProofException(Modules_Autoinstallssl_Text::t('The validation file could not be written to the website folder (is the disk full or the folder read-only?).'));
        }
        if ($this->sharedUsed($fileName)) {
            try {
                pm_ApiCli::callSbin('proof-file', ['put', $fileName, base64_encode($content)]);
            } catch (\Throwable $e) {
                pm_Log::err('autoinstallssl: shared validation folder: ' . $e->getMessage());
                // the copy in the website's own folder may still be enough (no nginx rule on this server)
            }
        }

        return $path;
    }

    public function remove(string $path): void
    {
        $name = basename($path);
        if (!ProofNames::safeName($name) || !str_ends_with(dirname($path), '/' . ProofNames::FOLDER)) {
            return;
        }
        $domain = $this->domains->domainOfPath($path);
        if ($domain === null) {
            return;
        }
        $content = '';
        try {
            $files = new pm_FileManager((int)$domain->getId());
            if ($files->fileExists($path) && !$files->isDir($path)) {
                $content = (string)$files->fileGetContents($path);
                $files->removeFile($path);
            }
        } catch (\Throwable $e) {
            // a leftover validation file harms nothing
        }
        // the shared copy goes only while it is still ours: the same name may hold another customer's file by now
        if ($content !== '' && $this->sharedUsed($name)) {
            try {
                pm_ApiCli::callSbin('proof-file', ['remove', $name, base64_encode($content)]);
            } catch (\Throwable $e) {
                // as above
            }
        }
    }

    /** Does this file go to the shared folder too. */
    private function sharedUsed(string $fileName): bool
    {
        return strtolower($fileName) !== self::OWN_RULE && is_dir($this->sharedRoot ?? self::SHARED_ROOT);
    }

    /**
     * Would the shared folder answer for this name: it is a website or an alias in Plesk (of anybody), or its
     * address is one of this server's (Plesk's default website answers every name it does not know).
     */
    private static function onThisServer(string $name): bool
    {
        $base = str_starts_with($name, 'www.') ? substr($name, 4) : $name;
        try {
            $db = pm_Bootstrap::getDbAdapter();
            if ((int)$db->fetchOne('SELECT COUNT(*) FROM domains WHERE name IN (?, ?)', [$name, $base]) > 0
                || (int)$db->fetchOne('SELECT COUNT(*) FROM domain_aliases WHERE name IN (?, ?)', [$name, $base]) > 0) {
                return true;
            }
            // behind NAT (a cloud server) the world reaches the server at its public address, which Plesk keeps apart
            $own = [];
            foreach ((array)$db->fetchAll('SELECT ip_address, public_ip_address FROM IP_Addresses') as $row) {
                foreach (['ip_address', 'public_ip_address'] as $column) {
                    if (is_string($row[$column] ?? null) && $row[$column] !== '') {
                        $own[] = $row[$column];
                    }
                }
            }
        } catch (\Throwable $e) {
            return true; // cannot tell: the file is not shared
        }

        return array_intersect((array)@gethostbynamel($name), $own) !== [];
    }
}
