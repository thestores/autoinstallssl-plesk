<?php

declare(strict_types=1);

use SslPlugin\Gateway\Environment;
use SslPlugin\Whm\Settings;

/**
 * What an install finds on the server and takes over, once.
 *
 * 1. The earlier version, AutoInstall SSL 3.x, has the same extension ID. Plesk therefore installs this version in
 *    its place: the 3.x pages, hooks and scripts are replaced by this version's files, and its two scheduled tasks
 *    go with every other task of the extension (Job::schedule). What 3.x keeps in Plesk's own database (its orders
 *    with their tokens, its settings) and the certificates it installed stay exactly where they are. Nothing looks
 *    after the 3.x orders from that moment on, so they are moved to this version by the background job, without
 *    anybody pressing a button (moveEarlier). What cannot be moved is listed under "Move from 3.x".
 *
 * 2. The development builds up to 0.36 were a separate extension, "sslautomation". Its settings, API credentials,
 *    logo, logs and the customers' certificate lists are copied here and that extension is removed.
 */
final class Modules_Autoinstallssl_Takeover
{
    public const OLD_ID = 'sslautomation';
    /** written when 3.x was replaced; the background job moves the 3.x orders while it is there */
    private const FLAG = 'move-3x.json';
    /** a refused 3.x order is tried again after this many seconds */
    private const AGAIN = 86400;
    /** ... and an order whose replacement 3.x was waiting for, after this many */
    private const AGAIN_WAITING = 3600;
    /** never copied from the old extension: locks, temporary files, what its updater left */
    private const SKIP = ['job.lock', 'migration.lock', 'tmp', 'update', 'update.json', 'sites.looked'];

    /** Was this version installed over 3.x (the version Plesk names as the one it upgrades from) */
    public static function is3x(string $from): bool
    {
        return $from !== '' && version_compare($from, '1.0', '>=') && version_compare($from, '4.0', '<');
    }

    /**
     * This version has just replaced 3.x. Safe to run again.
     *
     * @return list<string> what was done, one line each, for the install log
     */
    public static function from3x(string $from): array
    {
        $var  = rtrim(pm_Context::getVarDir(), '/\\');
        $done = [];

        // a 3.x of long ago put its button into Plesk through the API; later ones (and this version) use a hook
        foreach (['autoInstallSSLCustomButtionId', 'customButtonId'] as $name) {
            $id = (string)pm_Settings::get($name, '');
            if ($id !== '' && ctype_digit($id)) {
                try {
                    pm_ApiRpc::getService()->call('<ui><delete-custombutton><filter><custombutton-id>' . $id . '</custombutton-id></filter></delete-custombutton></ui>');
                    $done[] = 'The button of the earlier version was removed.';
                } catch (Throwable $e) {
                    // it stays as a dead link the administrator can delete
                }
                pm_Settings::set($name, '');
            }
        }

        // this version starts in the mode 3.x worked in (live or test), unless it has settings of its own already
        $file = $var . '/config.json';
        $old  = Modules_Autoinstallssl_Migration::oldEnvironment();
        if (!is_file($file) && $old !== '') {
            Settings::save(['environment' => $old] + Settings::current($file), $file);
            self::own($file);
            $done[] = 'Mode taken over from the earlier version: ' . ($old === Environment::SANDBOX ? 'test' : 'live') . '.';
        }
        foreach (Modules_Autoinstallssl_Migration::takeCredentials(Modules_Autoinstallssl_Core::credentialsFile()) as $mode) {
            $done[] = 'Reseller API credentials taken over from the earlier version (' . ($mode === Environment::SANDBOX ? 'test' : 'live') . ').';
        }
        self::own(Modules_Autoinstallssl_Core::credentialsFile());

        if (Modules_Autoinstallssl_Migration::available() && !is_file($var . '/' . self::FLAG)) {
            @file_put_contents($var . '/' . self::FLAG, json_encode(['from' => $from, 'at' => time()]), LOCK_EX);
            @chmod($var . '/' . self::FLAG, 0600);
            self::own($var . '/' . self::FLAG);
            $done[] = 'The orders of the earlier version ' . $from . ' are moved over by the background job. See "Move from 3.x" on the overview.';
        }
        self::own($var . '/job.log');

        return $done;
    }

    /**
     * The background job's part after 3.x was replaced: moves the 3.x orders that are ready, a few per run. An
     * order that was refused is tried again a day later (its certificate may have arrived, the administrator may
     * have saved credentials); the administrator can try at any time under "Move from 3.x".
     *
     * @return array{moved:int,failed:int}
     */
    public static function moveEarlier(int $limit = 5): array
    {
        $out = ['moved' => 0, 'failed' => 0];
        if (!is_file(rtrim(pm_Context::getVarDir(), '/\\') . '/' . self::FLAG) || !Modules_Autoinstallssl_Migration::available()) {
            return $out;
        }
        Modules_Autoinstallssl_Migration::takeCredentials(Modules_Autoinstallssl_Core::credentialsFile());
        $old = Modules_Autoinstallssl_Migration::oldEnvironment();
        if ($old !== '' && $old !== Settings::current(rtrim(pm_Context::getVarDir(), '/\\') . '/config.json')['environment']) {
            return $out; // the administrator chose another mode since: nothing is moved across modes
        }
        $tried = Modules_Autoinstallssl_Migration::results();
        $rows  = Modules_Autoinstallssl_Migration::rows();
        foreach ($rows as $row) {
            if ($limit < 1) {
                break;
            }
            // a replacement 3.x was waiting for is looked at every hour: nothing else installs it when it arrives
            if ($row['plan'] !== 'ready' || (isset($tried[$row['id']]) && $tried[$row['id']]['at'] > time() - ($row['waits'] ? self::AGAIN_WAITING : self::AGAIN))) {
                continue;
            }
            $limit--;
            Modules_Autoinstallssl_Migration::safeMove($row['id'])['ok'] ? $out['moved']++ : $out['failed']++;
        }
        if ($out['moved'] + $out['failed'] > 0) {
            Modules_Autoinstallssl_Log::add('run', 'Orders of the earlier version 3.x: ' . $out['moved'] . ' moved over, ' . $out['failed'] . ' not moved (see "Move from 3.x").');
        }

        return $out;
    }

    /** Is the separate development extension (sslautomation) on this server */
    public static function oldFolder(): string
    {
        $folder = dirname(rtrim(pm_Context::getVarDir(), '/\\')) . DIRECTORY_SEPARATOR . self::OLD_ID;

        return is_dir($folder) ? $folder : '';
    }

    /**
     * Copies what the development extension kept (settings, credentials, logo, logs, the customers' certificate
     * lists) into this extension's folder. Only while this extension has no certificate list and no settings of
     * its own: it never writes over anything.
     *
     * @return bool was anything copied
     */
    public static function copyOld(): bool
    {
        $old = self::oldFolder();
        $var = rtrim(pm_Context::getVarDir(), '/\\');
        if ($old === '' || is_file($var . '/config.json') || is_dir($var . '/owners') || (!is_file($old . '/config.json') && !is_dir($old . '/owners'))) {
            return false;
        }
        self::copy($old, $var);
        Modules_Autoinstallssl_Log::add('run', 'Settings and certificate lists taken over from the development extension (' . self::OLD_ID . ').');
        self::own($var . '/job.log');

        return true;
    }

    /**
     * Removes the development extension; its own data folder goes with it (Plesk removes it).
     *
     * @return string '' when it is gone, otherwise why not
     */
    public static function removeOld(): string
    {
        try {
            if (!is_dir(dirname(pm_Context::getPlibDir()) . DIRECTORY_SEPARATOR . self::OLD_ID)) {
                return '';
            }
            pm_Extension::getById(self::OLD_ID)->uninstall();

            return '';
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    private static function copy(string $from, string $to): void
    {
        if (!is_dir($to) && !@mkdir($to, 0700, true) && !is_dir($to)) {
            throw new RuntimeException('The extension cannot write to its own folder.');
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || in_array($name, self::SKIP, true) || is_link($from . '/' . $name)) {
                continue;
            }
            if (is_dir($from . '/' . $name)) {
                self::copy($from . '/' . $name, $to . '/' . $name);
            } elseif (!file_exists($to . '/' . $name) && @copy($from . '/' . $name, $to . '/' . $name)) {
                @chmod($to . '/' . $name, 0600);
            }
            self::own($to . '/' . $name);
        }
    }

    /** An install runs as root on Linux: what it writes goes to the owner of the extension's folder (Plesk's own user) */
    private static function own(string $path): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || !file_exists($path)) {
            return;
        }
        $owner = @fileowner(rtrim(pm_Context::getVarDir(), '/\\'));
        $group = @filegroup(rtrim(pm_Context::getVarDir(), '/\\'));
        if ($owner !== false && $owner !== 0 && $group !== false) {
            @chown($path, $owner);
            @chgrp($path, $group);
        }
    }
}
