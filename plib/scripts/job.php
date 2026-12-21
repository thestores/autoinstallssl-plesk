<?php

declare(strict_types=1);

/**
 * The unattended run, started by Plesk's scheduler every five minutes (see post-install.php).
 * By hand:  plesk bin extension --exec autoinstallssl job.php [login]
 *
 * Always works as Plesk's own user, also when started by root, so the files it writes stay readable for the
 * pages.
 */
pm_Context::init('autoinstallssl');

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $own = posix_getpwuid((int)@fileowner(rtrim(pm_Context::getVarDir(), '/')));
    if (!is_array($own) || (int)$own['uid'] === 0 || !posix_setgid((int)$own['gid']) || !posix_setuid((int)$own['uid'])) {
        fwrite(STDERR, "The job does not run as root.\n");
        exit(2);
    }
}
set_time_limit(0);
Modules_Autoinstallssl_Core::boot();

$login = (string)($argv[1] ?? '');
try {
    $out = $login !== '' ? Modules_Autoinstallssl_Job::runFor(pm_Client::getByLogin($login)) : Modules_Autoinstallssl_Job::runAll();
} catch (Throwable $e) {
    pm_Log::err('autoinstallssl job: ' . get_class($e) . ': ' . $e->getMessage());
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
