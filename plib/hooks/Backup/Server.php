<?php

declare(strict_types=1);

/**
 * A server backup carries the hosting provider's settings of this extension (config.json) and the API
 * credentials (credentials.json), as text inside the backup itself (a backup of the configuration alone has
 * no room for files). They come back only where the server has none: settings and credentials saved here are
 * never replaced by older ones from a backup.
 */
class Modules_Autoinstallssl_Backup_Server extends pm_Hook_Backup_Server
{
    private const FILES = ['config.json', 'credentials.json'];
    private const MAX   = 1048576;

    public function backup()
    {
        $var   = rtrim(pm_Context::getVarDir(), '/\\');
        $files = [];
        foreach (self::FILES as $file) {
            $path = $var . '/' . $file;
            if (is_file($path) && !is_link($path) && filesize($path) <= self::MAX && is_array(json_decode((string)@file_get_contents($path), true))) {
                $files[$file] = (string)file_get_contents($path);
            }
        }

        return [$files === [] ? '' : (string)json_encode(['format' => 1, 'files' => $files], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [], []];
    }

    public function restore($pleskVersion, $extVersion, $config, $contentDir)
    {
        $var  = rtrim(pm_Context::getVarDir(), '/\\');
        $pack = is_string($config) && $config !== '' && strlen($config) <= 4 * self::MAX ? json_decode($config, true) : null;
        if (!is_array($pack) || ($pack['format'] ?? 0) !== 1 || !is_array($pack['files'] ?? null)) {
            return;
        }
        foreach (self::FILES as $file) {
            $text = $pack['files'][$file] ?? null;
            $path = $var . '/' . $file;
            if (!is_string($text) || strlen($text) > self::MAX || !is_array(json_decode($text, true)) || file_exists($path) || is_link($path)) {
                continue;
            }
            $old  = umask(0077);
            $done = @file_put_contents($path, $text, LOCK_EX) !== false;
            umask($old);
            // Plesk restores as root; the files belong to the owner of the extension's folder, who alone reads them
            if ($done && function_exists('posix_geteuid') && posix_geteuid() === 0 && ($owner = @fileowner($var)) !== false && $owner !== 0) {
                @chown($path, $owner);
                @chmod($path, 0600);
            }
        }
    }

    public function getExcludedSettings()
    {
        return [];
    }
}
