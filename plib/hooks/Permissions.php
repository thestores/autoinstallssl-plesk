<?php

declare(strict_types=1);

/**
 * The switch in a service plan (and in one subscription): may the customer use this extension for the
 * websites of that subscription. On by default, so a hosting provider only has to act to take it away.
 */
class Modules_Autoinstallssl_Permissions extends pm_Hook_Permissions
{
    public function getPermissions()
    {
        return [
            Modules_Autoinstallssl_Guard::PERMISSION => [
                'default'     => true,
                'place'       => self::PLACE_MAIN,
                'name'        => 'AutoInstall SSL (certificates by token)',
                'description' => 'The customer can add a certificate token and have the certificate ordered, validated, installed and renewed for the websites of this subscription.',
            ],
        ];
    }
}
