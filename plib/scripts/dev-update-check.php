<?php

declare(strict_types=1);

/**
 * Development only:  plesk bin extension --exec autoinstallssl dev-update-check.php
 *
 * The signed self-update (PL-18) with throwaway keys, packages and folders. Plesk's installer is never run
 * here: a stand-in notes the ZIP it was given. Needs a PHP that can make an Ed25519 key (8.4).
 */
pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

use SslPlugin\Update\Signature;

if (PHP_VERSION_ID < 80400 || !defined('OPENSSL_KEYTYPE_ED25519')) {
    echo "skipped: this PHP cannot make a test key\n";
    exit(0);
}
$fails = 0;
$check = static function (string $what, bool $ok, string $detail = '') use (&$fails): void {
    echo($ok ? 'ok    ' : 'FAIL  '), $what, $ok || $detail === '' ? '' : ' -> ' . $detail, "\n";
    $fails += $ok ? 0 : 1;
};
$pair = static function (): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);

    return [$key, (string)Signature::rawKey(openssl_pkey_get_details($key)['key'])];
};
$tmp = sys_get_temp_dir() . '/autoinstallssl-update-' . bin2hex(random_bytes(5));
mkdir($tmp, 0700);
$package = static fn (string $version, string $id = 'autoinstallssl'): array => [
    'meta.xml'                          => "<module><id>$id</id><version>$version</version></module>\n",
    'plib/library/Core.php'             => "<?php\n",
    'plib/library/Updater.php'          => "<?php\n",
    'plib/scripts/update.php'           => "<?php\n",
    'plib/scripts/post-install.php'     => "<?php\n",
    'plib/vendor/core/src/Autoload.php' => "<?php\n",
];
/** a published release in $cdn: the ZIP of $files, release.json listing $listed (default: the same files), signed with $key */
$publish = static function (string $cdn, $key, string $version, array $files, ?array $listed = null, array $more = []): void {
    @mkdir($cdn, 0700, true);
    $asset = 'autoinstallssl_' . $version . '.zip';
    $zip   = new ZipArchive();
    $zip->open($cdn . '/' . $asset, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $body) {
        $zip->addFromString($name, $body);
    }
    $zip->close();
    $data = (string)file_get_contents($cdn . '/' . $asset);
    $json = (string)json_encode($more + [
        'format' => 1, 'product' => 'autoinstallssl-plesk', 'version' => $version, 'released' => '2026-12-15T10:00:00Z', 'notes' => $version . "\n- Better.",
        'min_php' => '8.1', 'asset' => $asset, 'size' => strlen($data), 'sha256' => hash('sha256', $data),
        'files' => array_map(static fn (string $b): string => hash('sha256', $b), $listed ?? $files),
    ]);
    openssl_sign($json, $sig, $key, 0);
    file_put_contents($cdn . '/release.json', $json);
    file_put_contents($cdn . '/release.json.sig', json_encode(['key' => 'test', 'sig' => base64_encode($sig)]));
};
/** an updater on a throwaway "server": installed version in a file, the stand-in installer reads meta.xml of the ZIP */
$server = static function (string $name, string $installed, array $keys, bool $installerWorks = true) use ($tmp): array {
    $dir = $tmp . '/' . $name;
    mkdir($dir . '/cdn', 0700, true);
    file_put_contents($dir . '/installed', $installed);
    $given   = new ArrayObject();
    $updater = new Modules_Autoinstallssl_Updater(
        static fn (string $url): ?string => is_file($f = $dir . '/cdn/' . basename($url)) ? (string)file_get_contents($f) : null,
        static fn (string $url, string $file): bool => is_file($f = $dir . '/cdn/' . basename($url)) && copy($f, $file),
        static function (string $zip) use ($dir, $given, $installerWorks): array {
            $given[] = $zip;
            if (!$installerWorks) {
                return [1, "ERROR: the package was refused\n"];
            }
            $archive = new ZipArchive();
            $archive->open($zip);
            preg_match('#<version>([^<]+)#', (string)$archive->getFromName('meta.xml'), $m);
            $archive->close();
            file_put_contents($dir . '/installed', $m[1]);

            return [0, "The extension was successfully installed.\n"];
        },
        static fn (): string => trim((string)file_get_contents($dir . '/installed')),
        $dir . '/work',
        $dir . '/update.json',
        $keys,
        'https://test.invalid/',
    );

    return [$updater, $dir . '/cdn', $given];
};
[$key, $public]  = $pair();
[$other]         = $pair();

// a newer signed release is installed
[$u, $cdn, $given] = $server('good', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0'));
$state = $u->check();
$check('check: a newer release is seen', $state['available'] === true && $state['latest'] === '1.1.0' && $u->autoInstallable());
$r = $u->install();
$check('install: a newer signed release goes to the installer', $r['ok'] && count($given) === 1 && $u->state()['installed'] === '1.1.0', $r['message']);
$check('install: the downloaded package is not kept', glob(dirname($cdn) . '/work/*.zip') === [] && !is_dir(dirname($cdn) . '/work/stage'));
$r = $u->install();
$check('install: the same version again is refused', !$r['ok'] && count($given) === 1 && str_contains($r['message'], 'not newer'), $r['message']);

// an older release is never installed
[$u, $cdn, $given] = $server('old', '2.0.0', [$public]);
$publish($cdn, $key, '1.9.0', $package('1.9.0'));
$r = $u->install();
$check('install: an older release is refused', !$r['ok'] && count($given) === 0 && $u->state()['available'] === false, $r['message']);

// signed with a key that is not trusted
[$u, $cdn, $given] = $server('key', '1.0.0', [$public]);
$publish($cdn, $other, '1.1.0', $package('1.1.0'));
$r = $u->install();
$check('install: a release signed with another key is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'not signed'), $r['message']);
$check('check: the same, and nothing is offered', ($u->check()['check_error'] ?? '') !== '' && !$u->autoInstallable());

// the description changed after signing
[$u, $cdn, $given] = $server('edited', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0'));
file_put_contents($cdn . '/release.json', str_replace('1.1.0', '1.2.0', (string)file_get_contents($cdn . '/release.json')));
$r = $u->install();
$check('install: an edited description is refused', !$r['ok'] && count($given) === 0, $r['message']);

// another product's release, validly signed
[$u, $cdn, $given] = $server('product', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0'), null, ['product' => 'sslplugin-cpanel']);
$r = $u->install();
$check('install: another product\'s release is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'another product'), $r['message']);

// the ZIP was swapped after signing
[$u, $cdn, $given] = $server('swapped', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0'));
$zip = new ZipArchive();
$zip->open($cdn . '/autoinstallssl_1.1.0.zip');
$zip->addFromString('plib/library/Core.php', "<?php\n// changed\n");
$zip->close();
$r = $u->install();
$check('install: a changed package is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'not the signed one'), $r['message']);

// a file in the ZIP that the signed list does not name
[$u, $cdn, $given] = $server('extra', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0') + ['plib/hooks/Extra.php' => "<?php\n"], $package('1.1.0'));
$r = $u->install();
$check('install: a file outside the signed list is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'not in the signed list'), $r['message']);

// a package of another extension, or of another version than the description says
[$u, $cdn, $given] = $server('id', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0', 'otherext'));
$r = $u->install();
$check('install: a package of another extension is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'of this extension'), $r['message']);
[$u, $cdn, $given] = $server('version', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.0.5'));
$r = $u->install();
$check('install: a package of another version is refused', !$r['ok'] && count($given) === 0, $r['message']);

// an incomplete package
[$u, $cdn, $given] = $server('part', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', array_diff_key($package('1.1.0'), ['plib/scripts/update.php' => 1]));
$r = $u->install();
$check('install: an incomplete package is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'not a complete'), $r['message']);

// Plesk's installer refuses: the old version stays, the daily automatic install leaves this version alone
[$u, $cdn, $given] = $server('refused', '1.0.0', [$public], false);
$publish($cdn, $key, '1.1.0', $package('1.1.0'));
$r = $u->install();
$check('install: a refusal by the installer is reported, the old version stays', !$r['ok'] && count($given) === 1 && str_contains($r['message'], 'still installed') && $u->state()['installed'] === '1.0.0', $r['message']);
$check('after that: not tried again automatically, still offered by hand', !$u->autoInstallable() && $u->state()['available'] === true);

// the update server cannot be reached
[$u, $cdn, $given] = $server('down', '1.0.0', [$public]);
$r = $u->install();
$check('install: no update server, nothing changes', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'could not be reached'), $r['message']);

// two at once
[$u, $cdn, $given] = $server('twice', '1.0.0', [$public]);
$publish($cdn, $key, '1.1.0', $package('1.1.0'));
mkdir(dirname($cdn) . '/work', 0700);
$held = fopen(dirname($cdn) . '/work/lock', 'c');
flock($held, LOCK_EX);
$r = $u->install();
$check('install: a second update at the same time is refused', !$r['ok'] && count($given) === 0 && str_contains($r['message'], 'already running') && $u->state()['running'] === true, $r['message']);
flock($held, LOCK_UN);
fclose($held);

$check('versionIn reads meta.xml', Modules_Autoinstallssl_Updater::versionIn(rtrim(pm_Context::getPlibDir(), '/\\') . '/meta.xml') === Modules_Autoinstallssl_Core::version());

// clean up
$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($items as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($tmp);
echo $fails === 0 ? "update checks OK\n" : "update checks: $fails FAILED\n";
exit($fails === 0 ? 0 : 1);
