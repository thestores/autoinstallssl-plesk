<?php

declare(strict_types=1);

/**
 * A subscription's or a website's backup carries the owner's orders that cover names of that website (the
 * name itself and every name below it). See Modules_Autoinstallssl_Backup.
 */
class Modules_Autoinstallssl_Backup_Domain extends pm_Hook_Backup_Domain
{
    public function backup(pm_Domain $domain)
    {
        try {
            return [Modules_Autoinstallssl_Backup::pack((int)$domain->getClient()->getId(), [(string)$domain->getName()]), [], [], []];
        } catch (\Throwable $e) {
            return ['', [], [], []];
        }
    }

    public function restore(pm_Domain $domain, $pleskVersion, $extVersion, $config, $contentDir)
    {
        try {
            Modules_Autoinstallssl_Backup::queue((int)$domain->getClient()->getId(), (string)$config);
        } catch (\Throwable $e) {
            // the restore goes on; the list can be built again from the tokens
        }
    }
}
