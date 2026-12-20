<?php

declare(strict_types=1);

/**
 * Runs after every install and every update of the extension:
 *  - puts the unattended run into Plesk's scheduler (once; an update replaces the entries, and the tasks of the
 *    earlier version 3.x, which has the same extension ID, go at the same time),
 *  - installed over the earlier version 3.x: takes its mode and API credentials over and has its orders moved,
 *  - beside the development extension "sslautomation": takes its data over and removes it.
 */
pm_Context::init('autoinstallssl');

$at   = array_search('upgrade', $argv, true);
$from = $at === false ? '' : (string)($argv[$at + 1] ?? '');

try {
    Modules_Autoinstallssl_Job::schedule();
} catch (Throwable $e) {
    echo 'The scheduled task could not be created: ' . $e->getMessage() . "\n";
    exit(1);
}

try {
    Modules_Autoinstallssl_Core::boot();
    if (Modules_Autoinstallssl_Takeover::oldFolder() !== '') {
        $copied = Modules_Autoinstallssl_Takeover::copyOld();
        if ($copied || !is_dir(Modules_Autoinstallssl_Takeover::oldFolder() . '/owners')) {
            echo $copied ? "Settings and certificate lists were taken over from the development extension (sslautomation).\n" : '';
            $why = Modules_Autoinstallssl_Takeover::removeOld();
            echo $why === '' ? "The development extension (sslautomation) was removed.\n" : "The development extension (sslautomation) could not be removed: remove it in Extensions, both must not run side by side. ($why)\n";
        } else {
            // both have data: nothing is written over and nothing is thrown away
            echo "The development extension (sslautomation) has certificate lists of its own, and so has this one: nothing was taken over. Remove sslautomation in Extensions; both must not run side by side.\n";
        }
    }
    if (Modules_Autoinstallssl_Takeover::is3x($from)) {
        foreach (Modules_Autoinstallssl_Takeover::from3x($from) as $line) {
            echo $line, "\n";
        }
    }
} catch (Throwable $e) {
    // the install itself is complete; the administrator pages show what is left to do
    echo 'Taking over from the earlier version did not finish: ' . $e->getMessage() . "\n";
}
