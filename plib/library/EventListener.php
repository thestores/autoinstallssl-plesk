<?php

declare(strict_types=1);

/**
 * What the extension does when Plesk reports a change to a domain or a customer: it only leaves a note for
 * the regular run, which then looks at every customer's websites (a certificate whose website is gone
 * is no longer shown as installed, the same for a domain that went to another customer: the order stays with who added it, the data
 * of a removed customer is cleared).
 *
 * Nothing is decided from what the event carries, and nothing else is done here: an event may come from the
 * command line as root, and all of this also happens without the event, only later (once a day).
 */
class Modules_Autoinstallssl_EventListener implements EventListener
{
    /** something is gone or belongs to somebody else now */
    private const ALWAYS = [
        'domain_delete', 'site_delete', 'site_subdomain_delete', 'subdomain_delete', 'phys_hosting_delete',
        'site_alias_delete', 'domain_alias_delete',
        'domain_owner_change', 'site_move', 'site_subdomain_move', 'subdomain_move', 'client_delete', 'reseller_delete',
    ];

    /** only when a name changed: these fire on every change of a domain's settings */
    private const RENAMES = ['domain_update', 'site_update', 'site_subdomain_update', 'subdomain_update', 'site_alias_update', 'domain_alias_update'];

    public function filterActions()
    {
        return array_merge(self::ALWAYS, self::RENAMES);
    }

    public function handleEvent($objectType, $objectId, $action, $oldValues, $newValues)
    {
        try {
            if (in_array($action, self::RENAMES, true) && !self::renamed((array)$oldValues, (array)$newValues)) {
                return;
            }
            pm_Context::init('autoinstallssl');
            Modules_Autoinstallssl_Job::changed();
        } catch (Throwable $e) {
            // Plesk's own action must never fail because of this
        }
    }

    /** @param array<string,mixed> $old @param array<string,mixed> $new */
    private static function renamed(array $old, array $new): bool
    {
        foreach ($old as $key => $value) {
            if (stripos((string)$key, 'name') !== false && array_key_exists($key, $new) && (string)$new[$key] !== (string)$value) {
                return true;
            }
        }

        return false;
    }
}

return new Modules_Autoinstallssl_EventListener();
