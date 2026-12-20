<?php

declare(strict_types=1);

/**
 * The signed self-update (PL-18).
 *
 *   plesk bin extension --exec autoinstallssl update.php status          what is installed, the newest release, the last result
 *   plesk bin extension --exec autoinstallssl update.php check           look for a newer signed release
 *   plesk bin extension --exec autoinstallssl update.php check --auto    the same from the daily task; installs it when Settings allow it
 *   plesk bin extension --exec autoinstallssl update.php install         install the newest release, if it is newer and its signature checks out
 *
 * Always works as Plesk's own user, also when started by root, so the files it writes stay readable for the
 * pages. For a test release only (never on a customer's server): SSLPLUGIN_UPDATE_SOURCE (an https folder) and
 * SSLPLUGIN_UPDATE_TEST_KEY (a base64 public key trusted next to the release keys).
 */
pm_Context::init('autoinstallssl');

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $own = posix_getpwuid((int)@fileowner(rtrim(pm_Context::getVarDir(), '/')));
    // with the user's other groups too: Plesk's installer takes a lock only the lock-manager group may take
    if (!is_array($own) || (int)$own['uid'] === 0 || !posix_initgroups((string)$own['name'], (int)$own['gid']) || !posix_setgid((int)$own['gid']) || !posix_setuid((int)$own['uid'])) {
        fwrite(STDERR, "The update does not run as root.\n");
        exit(2);
    }
}
set_time_limit(0);
Modules_Autoinstallssl_Core::boot();
// everything needed after Plesk's installer replaced these files is loaded before that
foreach ([Modules_Autoinstallssl_Updater::class, \SslPlugin\Update\Updater::class, \SslPlugin\Update\Release::class, \SslPlugin\Update\UpdateException::class,
    \SslPlugin\Update\Signature::class, \SslPlugin\Update\SignatureUnavailableException::class, \SslPlugin\Update\TrustedKeys::class, \SslPlugin\Whm\Settings::class] as $class) {
    class_exists($class);
}
class_exists(\SslPlugin\Update\Ed25519::class); // the plain-PHP signature check, for a PHP without OpenSSL's Ed25519 and without sodium

$source  = getenv('SSLPLUGIN_UPDATE_SOURCE');
$test    = getenv('SSLPLUGIN_UPDATE_TEST_KEY');
$updater = Modules_Autoinstallssl_Updater::forPlesk(is_string($source) ? $source : '', is_string($test) ? $test : '');
$print   = static function (array $data): void {
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
};

try {
    switch ($argv[1] ?? '') {
        case 'status':
            $print($updater->state());
            exit(0);
        case 'check':
            $state = $updater->check();
            $auto  = \SslPlugin\Whm\Settings::current(rtrim(pm_Context::getVarDir(), '/\\') . '/config.json')['updates'] === 'auto';
            if (in_array('--auto', $argv, true) && $auto && $updater->autoInstallable()) {
                $result = $updater->install();
                $print($result);
                exit($result['ok'] ? 0 : 1);
            }
            $print($state);
            exit(($state['check_error'] ?? '') === '' ? 0 : 1);
        case 'install':
            $result = $updater->install();
            $print($result);
            exit($result['ok'] ? 0 : 1);
        default:
            fwrite(STDERR, "Usage: update.php status | check [--auto] | install\n");
            exit(2);
    }
} catch (Throwable $e) {
    pm_Log::err('autoinstallssl update: ' . get_class($e) . ': ' . $e->getMessage());
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
