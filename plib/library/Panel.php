<?php

declare(strict_types=1);

/**
 * Plesk as the shared core sees it, for ONE owner. Everything below is built on the guard, so no service
 * here can reach a domain, a key or a folder of somebody else.
 */
final class Modules_Autoinstallssl_Panel implements \SslPlugin\Panel\Panel
{
    private readonly Modules_Autoinstallssl_Repository $repository;
    private readonly Modules_Autoinstallssl_Domains $domains;

    public function __construct(Modules_Autoinstallssl_Guard $guard, string $ownerEmail)
    {
        $this->repository = new Modules_Autoinstallssl_Repository($guard);
        $this->domains    = new Modules_Autoinstallssl_Domains($guard, $ownerEmail);
    }

    public function keys(string $label = ''): \SslPlugin\Panel\Keys
    {
        return new Modules_Autoinstallssl_Keys($this->repository, $this->domains, $label !== '' ? $label : 'SSL plugin');
    }

    public function domains(): \SslPlugin\Panel\Domains
    {
        return $this->domains;
    }

    public function sites(): \SslPlugin\Panel\Sites
    {
        $brand = Modules_Autoinstallssl_Core::config()->brandName();

        return new Modules_Autoinstallssl_Sites($this->repository, $this->domains, $brand !== '' ? $brand : 'SSL plugin');
    }

    public function proofFiles(): \SslPlugin\Panel\ProofFiles
    {
        return new Modules_Autoinstallssl_ProofFiles($this->domains);
    }

    public function proofZones(): \SslPlugin\Panel\ProofZones
    {
        return new Modules_Autoinstallssl_ProofZones($this->domains);
    }
}
