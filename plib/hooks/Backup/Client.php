<?php

declare(strict_types=1);

/** A customer's (or reseller's) backup carries the customer's whole certificate list. See Modules_Sslautomation_Backup. */
class Modules_Sslautomation_Backup_Client extends pm_Hook_Backup_Client
{
    public function backup(pm_Client $client)
    {
        try {
            return [Modules_Sslautomation_Backup::pack((int)$client->getId()), [], []];
        } catch (\Throwable $e) {
            // a backup of the customer's websites never fails because of this extension
            return ['', [], []];
        }
    }

    public function restore(pm_Client $client, $pleskVersion, $extVersion, $config, $contentDir)
    {
        try {
            Modules_Sslautomation_Backup::queue((int)$client->getId(), (string)$config);
        } catch (\Throwable $e) {
            // the restore goes on; the list can be built again from the tokens
        }
    }
}
