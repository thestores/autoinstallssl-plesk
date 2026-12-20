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
 *   2. Plesk's shared folder: where nginx is in front, Plesk's bundled certificate extensions answer
 *      /.well-known/pki-validation/ of every website from one folder only root may write. The root helper
 *      "proof-file" writes there. Linux only: on Windows IIS answers from the website's own folder, the
 *      shared folder does not exist at this path and the helper is never called.
 * This class is only reached for a name the guard has confirmed as the owner's, which is what keeps one
 * customer from validating another customer's domain through the shared folder.
 */
final class Modules_Autoinstallssl_ProofFiles implements \SslPlugin\Panel\ProofFiles
{
    private const SHARED_ROOT = '/var/www/vhosts/default/htdocs';

    public function __construct(private readonly Modules_Autoinstallssl_Domains $domains)
    {
    }

    public function place(string $websiteFolder, string $fileName, string $content): string
    {
        if (!ProofNames::safeName($fileName)) {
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
        if (is_dir(self::SHARED_ROOT)) {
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
        try {
            $files = new pm_FileManager((int)$domain->getId());
            if ($files->fileExists($path) && !$files->isDir($path)) {
                $files->removeFile($path);
            }
        } catch (\Throwable $e) {
            // a leftover validation file harms nothing
        }
        if (is_dir(self::SHARED_ROOT)) {
            try {
                pm_ApiCli::callSbin('proof-file', ['remove', $name]);
            } catch (\Throwable $e) {
                // as above
            }
        }
    }
}
