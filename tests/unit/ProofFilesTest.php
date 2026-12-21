<?php

declare(strict_types=1);

use SslPlugin\Panel\ProofException;

/** Customer 2 has a.tld (and its alias), customer 3 has c.tld; $here lists the other names this server answers. */
$setup = static function (array $here = ['c.tld'], bool $shared = true): array {
    $root = Fake::temp();
    mkdir($root . '/a/httpdocs', 0755, true);
    new pm_Domain(10, 'a.tld', 2, $root . '/a/httpdocs');
    new pm_Domain(20, 'c.tld', 3, $root . '/c/httpdocs');
    Fake::$sql = [
        'SELECT dom_id, name FROM domain_aliases' => static fn (): array => [['dom_id' => 10, 'name' => 'alias.tld']],
        'SELECT d.id FROM domains d'             => static fn (): array => [],
    ];
    $domains = new Modules_Autoinstallssl_Domains(new Modules_Autoinstallssl_Guard(new pm_Client(2, false, [10]), false), '');
    $files   = new Modules_Autoinstallssl_ProofFiles($domains, static fn (string $name): bool => in_array($name, $here, true), $shared ? $root : $root . '/none');

    return [$files, $root . '/a/httpdocs'];
};

return [
    'the shared folder is not used while the file would prove another customer\'s website on this server' => static function () use ($setup): void {
        [$files] = $setup();
        same(['c.tld'], $files->strangers('ABC.txt', ['a.tld', 'www.a.tld', 'alias.tld', 'c.tld', 'elsewhere.tld', '*.a.tld']));
        same([], $files->strangers('ABC.txt', ['a.tld', 'www.a.tld', 'alias.tld', 'elsewhere.tld']), 'own names and names hosted elsewhere');
        same([], $files->strangers('fileauth.txt', ['a.tld', 'c.tld']), 'fileauth.txt comes from the website\'s own folder');
        [$plain] = $setup(['c.tld'], false);
        same([], $plain->strangers('ABC.txt', ['a.tld', 'c.tld']), 'no shared folder on this server (Windows)');
    },
    'a file goes into the website\'s folder and, but for fileauth.txt, into the shared folder' => static function () use ($setup): void {
        [$files, $site] = $setup();
        $path = $files->place($site, 'ABC.txt', "hash\nsectigo.com");
        same($site . '/.well-known/pki-validation/ABC.txt', $path);
        same("hash\nsectigo.com", file_get_contents($path));
        same([['proof-file', ['put', 'ABC.txt', base64_encode("hash\nsectigo.com")]]], Fake::$sbin);
        Fake::$sbin = [];
        $files->place($site, 'fileauth.txt', 'token');
        same([], Fake::$sbin, 'fileauth.txt is not written to the shared folder');
    },
    'only plain .txt files of a little text, and only into the owner\'s website folder' => static function () use ($setup): void {
        [$files, $site] = $setup();
        foreach ([['x.php', '<?php'], ['web.config', '<configuration/>'], ['A.txt', str_repeat('a', 4097)], ['A.txt', "a\x00"], ['../A.txt', 'a']] as [$name, $content]) {
            throws(ProofException::class, static fn () => $files->place($site, $name, $content), $name);
        }
        throws(ProofException::class, static fn () => $files->place(dirname($site, 2) . '/c/httpdocs', 'A.txt', 'a'), 'another customer\'s folder');
        throws(ProofException::class, static fn () => $files->place($site . '/sub', 'A.txt', 'a'), 'not a website folder itself');
        same([], Fake::$sbin);
        check(!is_dir($site . '/.well-known'), 'nothing written');
    },
    'removing takes the shared copy only while it holds this content' => static function () use ($setup): void {
        [$files, $site] = $setup();
        $path = $files->place($site, 'ABC.txt', 'mine');
        Fake::$sbin = [];
        $files->remove($path);
        check(!file_exists($path), 'website copy gone');
        same([['proof-file', ['remove', 'ABC.txt', base64_encode('mine')]]], Fake::$sbin, 'the helper is told the content');
        Fake::$sbin = [];
        $files->remove($path);
        same([], Fake::$sbin, 'nothing known of the content any more: the shared copy is left alone');
        $files->remove(dirname($site, 2) . '/c/httpdocs/.well-known/pki-validation/ABC.txt');
        $files->remove($site . '/index.php');
        same([], Fake::$sbin, 'paths of others and other files are ignored');
    },
];
