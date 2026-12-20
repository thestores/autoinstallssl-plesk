<?php

declare(strict_types=1);

/**
 * Self-check of an installed build:  plesk bin extension --exec autoinstallssl check.php
 *
 * Loads every class of the shared core with the panel's own PHP, so a file that does not fit this PHP or a
 * class that still needs another panel shows up here and not on a customer's page.
 */
pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

$src    = Modules_Autoinstallssl_Core::dir() . '/src';
$loaded = 0;
$failed = [];
$files  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php' || $file->getFilename() === 'Autoload.php') {
        continue;
    }
    $class = 'SslPlugin\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($src) + 1, -4));
    try {
        if (class_exists($class) || interface_exists($class) || enum_exists($class)) {
            $loaded++;
        } else {
            $failed[] = $class . ': not found';
        }
    } catch (Throwable $e) {
        $failed[] = $class . ': ' . $e->getMessage();
    }
}

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$pem = '';
openssl_pkey_export($key, $pem);
$csr = \SslPlugin\Panel\LocalCsr::build($pem, 'check.example.com');

echo 'extension    ', Modules_Autoinstallssl_Core::version(), "\n";
echo 'shared core  ', Modules_Autoinstallssl_Core::coreVersion(), "\n";
echo 'panel        ', \SslPlugin\Panel\PanelName::get(), ' ', pm_ProductInfo::getVersion(), "\n";
echo 'php          ', PHP_VERSION, ' / ', OPENSSL_VERSION_TEXT, "\n";
echo 'core classes ', $loaded, ' loaded', $failed === [] ? '' : ', ' . count($failed) . ' FAILED', "\n";
echo 'request      ', \SslPlugin\Panel\LocalCsr::matchesKey($csr, $pem) ? 'built and matches its key' : 'FAILED', "\n";
echo 'var folder   ', is_writable(pm_Context::getVarDir()) ? 'writable' : 'NOT writable', "\n";
foreach ($failed as $line) {
    echo '  ', $line, "\n";
}
exit($failed === [] ? 0 : 1);
