<?php

declare(strict_types=1);

/**
 * Orders of the earlier version (AutoInstall SSL 3.x), from the command line:
 *   plesk bin extension --exec autoinstallssl migrate.php list        what is there and what would happen
 *   plesk bin extension --exec autoinstallssl migrate.php run         moves every order that is ready
 *   plesk bin extension --exec autoinstallssl migrate.php run ROW     moves one (ROW = the first column of list)
 * Works as Plesk's own user, also when started by root. Tokens are never printed.
 */
pm_Context::init('autoinstallssl');

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $own = posix_getpwuid((int)@fileowner(rtrim(pm_Context::getVarDir(), '/')));
    if (!is_array($own) || (int)$own['uid'] === 0 || !posix_initgroups((string)$own['name'], (int)$own['gid']) || !posix_setgid((int)$own['gid']) || !posix_setuid((int)$own['uid'])) {
        fwrite(STDERR, "This does not run as root.\n");
        exit(2);
    }
}
set_time_limit(0);
Modules_Autoinstallssl_Core::boot();

$what = (string)($argv[1] ?? 'list');
if (!Modules_Autoinstallssl_Migration::available()) {
    echo "The earlier version has left nothing on this server.\n";
    exit(0);
}
foreach (Modules_Autoinstallssl_Migration::takeCredentials(Modules_Autoinstallssl_Core::credentialsFile()) as $mode) {
    echo 'Reseller API credentials taken over from the earlier version (', $mode === 'sandbox' ? 'test' : 'live', ").\n";
}
if ($what === 'list') {
    foreach (Modules_Autoinstallssl_Migration::rows() as $row) {
        echo implode("\t", [$row['id'], $row['order'], $row['domain'], $row['plan'] . ($row['plan'] === 'ready' && $row['note'] !== '' ? ' (token read from the order)' : ''), $row['owner']]), "\n";
    }
    exit(0);
}
if ($what !== 'run') {
    fwrite(STDERR, "Usage: migrate.php list | run [ROW]\n");
    exit(2);
}
$one = (string)($argv[2] ?? '');
if ($one !== '') {
    if (!ctype_digit($one)) {
        fwrite(STDERR, "ROW is the number in the first column of: migrate.php list\n");
        exit(2);
    }
    $result = Modules_Autoinstallssl_Migration::safeMove((int)$one);
    echo ($result['ok'] ? 'moved: ' : 'not moved: '), $result['message'], "\n";
    exit($result['ok'] ? 0 : 1);
}
$total = ['moved' => 0, 'failed' => 0];
do {
    $step = Modules_Autoinstallssl_Migration::moveAll();
    $total['moved']  += $step['moved'];
    $total['failed'] += $step['failed'];
} while ($step['moved'] > 0 && $step['left'] > 0);
echo json_encode($total), "\n";
exit($total['failed'] > 0 ? 1 : 0);
