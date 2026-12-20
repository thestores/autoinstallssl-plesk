<?php

declare(strict_types=1);

use SslPlugin\Panel\PanelName;

/**
 * Loads the shared core (plib/vendor/core, the same code the cPanel plugin runs) and tells it which panel it
 * is in. Everything Plesk-specific lives in this library folder; the core never calls Plesk.
 */
final class Modules_Autoinstallssl_Core
{
    private static bool $booted = false;

    /** Plesk for Windows: no sendmail, no shell helpers, IIS serves the websites. */
    public static function onWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        require_once self::dir() . '/src/Autoload.php';
        PanelName::set('Plesk');
        // Plesk refuses a private key on its own: it is added together with its certificate (or its request)
        PanelName::setKeyPlace('under Websites & Domains → SSL/TLS Certificates, together with the certificate (Plesk takes no key on its own)');
        self::$booted = true;
    }

    /** Folder of the shared core inside the extension. */
    public static function dir(): string
    {
        return dirname(__DIR__) . '/vendor/core';
    }

    /** Server-wide settings of the hosting provider (test mode, name, colour, links): var folder, config.json. */
    public static function config(): \SslPlugin\Config
    {
        self::boot();

        return \SslPlugin\Config::load(rtrim(pm_Context::getVarDir(), '/') . '/config.json');
    }

    /**
     * Where the certificate list of one Plesk user is kept: a folder of its own inside the extension's var
     * folder, readable by Plesk only. Private keys are never stored there (they stay in Plesk's storage).
     */
    public static function ownerFolder(int $clientId): string
    {
        $folder = rtrim(pm_Context::getVarDir(), '/') . '/owners/' . $clientId;
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new RuntimeException('The extension cannot write to its own folder.');
        }

        return $folder;
    }

    /**
     * A secret only this login session knows, to tie our forms to it (on top of Plesk's own forgery check,
     * whose field the page adds to every form).
     */
    /** The administrator's copy of the customers' activity logs: one file per customer, written by the background job. */
    public static function logFolder(): string
    {
        return rtrim(pm_Context::getVarDir(), '/') . '/logs';
    }

    /** The key a customer has in the overview and in the logs. */
    public static function ownerKey(int $clientId): string
    {
        return 'c' . $clientId;
    }

    /**
     * Brings a customer's newest activity entries into the administrator's copy. Entries are cut down to known
     * fields there; whatever goes wrong never fails what called it.
     */
    public static function collectLog(int $clientId, \SslPlugin\Support\ActivityLog $log): void
    {
        try {
            $dir = self::logFolder();
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            \SslPlugin\Worker\LogBook::merge(self::ownerKey($clientId), \SslPlugin\Worker\LogBook::clean($log->recent(200, time() - 7 * 86400)), $dir);
        } catch (\Throwable $e) {
            // the next run brings them
        }
    }

    /** The hosting provider's reseller API credentials: a file only Plesk itself reads, never a customer. */
    public static function credentialsFile(): string
    {
        return rtrim(pm_Context::getVarDir(), '/\\') . '/credentials.json';
    }

    /**
     * Carries the calls for a TheSSLStore token: such a token no longer works alone, so the call is made with
     * the hosting provider's API credentials after the token was checked against its order. Plesk runs the
     * extension as its own user for every customer, so this happens in the same process; the customer's key
     * only counts wrong tokens.
     */
    public static function broker(int $clientId): \SslPlugin\Gateway\Broker
    {
        self::boot();
        $dir = rtrim(pm_Context::getVarDir(), '/\\') . '/relay';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        return new \SslPlugin\Gateway\RelayBroker(
            new \SslPlugin\Gateway\Relay(new \SslPlugin\Gateway\CurlTransport(), self::config()->environment(), \SslPlugin\Gateway\Credentials::load(self::credentialsFile()), $dir),
            self::ownerKey($clientId)
        );
    }

    public static function sessionSecret(): string
    {
        $session = (string)($_COOKIE[session_name()] ?? ($_COOKIE['PLESKSESSID'] ?? ''));

        return $session === '' ? '' : hash('sha256', 'autoinstallssl|' . $session);
    }

    /** Version of the shared core this build carries. */
    public static function coreVersion(): string
    {
        self::boot();

        return \SslPlugin\Version::current();
    }

    /** Version of the extension itself, from meta.xml. */
    public static function version(): string
    {
        return (string)pm_Context::getModuleInfo()->version;
    }
}
