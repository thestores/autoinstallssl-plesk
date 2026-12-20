<?php

declare(strict_types=1);

/**
 * Runs before the extension is removed: takes the scheduled task away. Certificates, keys and what websites
 * serve are not touched; they live in Plesk's own storage.
 */
pm_Context::init('autoinstallssl');

try {
    Modules_Autoinstallssl_Job::unschedule();
} catch (Throwable $e) {
    // removing the extension must not fail on this
}
