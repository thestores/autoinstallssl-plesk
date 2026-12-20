<?php

declare(strict_types=1);

/**
 * Where the extension shows up in Plesk: the left menu of the customer, the reseller and the administrator,
 * and the Security group of every website. A button is only there for somebody who may use the page; the
 * page checks again by itself, a hidden button is not the protection.
 * Nothing here names the seller: the customer side is white-label.
 */
class Modules_Sslautomation_CustomButtons extends pm_Hook_CustomButtons
{
    public function getButtons()
    {
        $title = 'SSL Certificates';
        $about = 'Order, install and renew SSL certificates with a certificate token.';
        try {
            // the button speaks the language of whoever is signed in, like the pages behind it
            Modules_Sslautomation_Core::boot();
            Modules_Sslautomation_Text::forSession();
            $title = Modules_Sslautomation_Text::t('SSL Certificates');
            $about = Modules_Sslautomation_Text::t('Order, install and renew SSL certificates with a certificate token.');
        } catch (Throwable $e) {
            // English
        }
        $button = [
            'title'       => $title,
            'description' => $about,
            'icon'        => pm_Context::getBaseUrl() . 'images/button.svg',
            'link'        => pm_Context::getActionUrl('index', 'index'),
        ];
        // the left menu is dark, so its icon is the white one (as Plesk's own extensions do)
        $menu = ['icon' => pm_Context::getBaseUrl() . 'images/menu.svg'] + $button;

        return [
            // the customer's left menu is PLACE_HOSTING_PANEL_TABS in Plesk Obsidian (tried on 18.0.82);
            // PLACE_HOSTING_PANEL_NAVIGATION is the menu of the Power User view
            ['place' => self::PLACE_HOSTING_PANEL_TABS, 'visibility' => [$this, 'forUser']] + $menu,
            ['place' => self::PLACE_HOSTING_PANEL_NAVIGATION, 'visibility' => [$this, 'forUser']] + $menu,
            // the reseller lands on the overview of own and customers' certificates; own pages are one click from there
            ['place' => self::PLACE_RESELLER_NAVIGATION, 'section' => self::SECTION_NAV_ADDITIONAL, 'link' => pm_Context::getActionUrl('reseller', 'index')] + $menu,
            // the administrator lands on the server-wide overview; the customer pages are one click from there
            ['place' => self::PLACE_ADMIN_NAVIGATION, 'section' => self::SECTION_NAV_ADDITIONAL, 'link' => pm_Context::getActionUrl('admin', 'index')] + $menu,
            ['place' => self::PLACE_DOMAIN_PROPERTIES_DYNAMIC, 'section' => self::SECTION_DOMAIN_PROPS_DYNAMIC_SECURITY, 'contextParams' => true, 'visibility' => [$this, 'forWebsite']] + $button,
            ['place' => self::PLACE_DOMAIN_PROPERTIES, 'contextParams' => true, 'visibility' => [$this, 'forWebsite']] + $button,
        ];
    }

    /** The menu entry: for anybody with at least one website that may use the extension. */
    public function forUser($options = []): bool
    {
        try {
            return Modules_Sslautomation_Guard::forSession()->allowed();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The button of one website: Plesk tells which one (site_id, or dom_id for the main domain). */
    public function forWebsite($options = []): bool
    {
        $id = (int)($options['site_id'] ?? ($options['dom_id'] ?? 0));
        try {
            Modules_Sslautomation_Guard::forSession()->domain($id);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
