<?php

declare(strict_types=1);

/**
 * A message in Plesk's own notification list (the bell) for the server administrator, each time a customer is
 * sent an alert e-mail about a certificate. Plesk takes only the administrator as the reader of this list
 * (customers and resellers are refused: "Unsupported client type"). The words come with each message.
 */
final class Modules_Autoinstallssl_Notice_Alert extends pm_Notifications_PanelNotification
{
    public const ID = 'autoinstallssl_alert';

    public function getTitle()
    {
        return 'AutoInstall SSL: a customer was told about a problem';
    }

    public function getSubject()
    {
        return '{{ subject }}';
    }

    public function getMessage()
    {
        return '{{ text }}';
    }

    public function getActionText()
    {
        return 'Show what needs attention';
    }

    public function getActionUrl()
    {
        return '/modules/autoinstallssl/index.php/admin/index?show=attention';
    }

    public function openActionInNewTab()
    {
        return false;
    }

    public function getCategory()
    {
        return self::CATEGORY_WARNING;
    }

    public function getArea()
    {
        return self::AREA_SECURITY;
    }

    public function getContext()
    {
        return 'AutoInstall SSL';
    }
}
