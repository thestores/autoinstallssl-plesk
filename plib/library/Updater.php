<?php

declare(strict_types=1);

use SslPlugin\Update\Release;
use SslPlugin\Update\SignatureUnavailableException;
use SslPlugin\Update\TrustedKeys;
use SslPlugin\Update\UpdateException;
use SslPlugin\Update\Updater as CoreUpdater;

/**
 * The signed self-update of the extension (PL-18). Works as Plesk's own user: from the daily scheduled task,
 * the administrator's Updates page (which starts it in the background) or the command line (scripts/update.php).
 *
 *   check()    reads the newest signed release description and remembers whether it is newer than this one
 *   install()  download -> size + SHA-256 of the ZIP -> every file checked against the signed list, nothing
 *              else in the package -> the package names this extension and this version -> Plesk's own
 *              extension installer -> the installed version is read back
 *
 * Nothing is handed to Plesk unchecked: no signature check = no update. No downgrades and no replays: a
 * release must be newer than what is installed. The same key pair signs other products, so the product name
 * is part of the signed data and another product's release is refused. Plesk's installer swaps the files; a
 * package it refuses leaves the installed version as it was. What happened is kept in update.json.
 *
 * Nothing in this class calls Plesk: what it needs from the panel is handed in.
 */
final class Modules_Autoinstallssl_Updater
{
    public const SOURCE  = 'https://ggssl.com/cdn/releases/plesk-unified/';
    public const PRODUCT = 'autoinstallssl-plesk';
    public const ID      = 'autoinstallssl';
    /** What a complete package of this extension holds */
    public const NEEDED  = ['meta.xml', 'plib/library/Core.php', 'plib/library/Updater.php', 'plib/scripts/update.php', 'plib/scripts/post-install.php', 'plib/vendor/core/src/Autoload.php'];

    /** @var resource|null */
    private mixed $lockHandle = null;

    /**
     * @param \Closure(string):?string $fetch reads an https address, null when it cannot
     * @param \Closure(string,string):bool $download saves an https address to a file, false when it cannot
     * @param \Closure(string):array{0:int,1:string} $install hands a checked ZIP to Plesk's installer -> exit code, output
     * @param \Closure():string $installed the version installed right now, read from disk
     * @param string[] $trustedKeys
     */
    public function __construct(
        private readonly \Closure $fetch,
        private readonly \Closure $download,
        private readonly \Closure $install,
        private readonly \Closure $installed,
        private readonly string $work,
        private readonly string $stateFile,
        private readonly array $trustedKeys = TrustedKeys::KEYS,
        private readonly string $source = self::SOURCE,
    ) {
    }

    /** @return array<string,mixed> last check, newest release, last install, a running update */
    public function state(): array
    {
        $data = is_file($this->stateFile) ? json_decode((string)@file_get_contents($this->stateFile), true) : null;
        $data = is_array($data) ? $data : [];
        $data['installed'] = ($this->installed)();
        $data['running']   = $this->running();
        $data['available'] = is_string($data['latest'] ?? null) && $data['latest'] !== '' && self::isNewer($data['latest'], $data['installed']);

        return $data;
    }

    /** The daily automatic install: never a version that did not install before (by hand still works) */
    public function autoInstallable(): bool
    {
        $state = $this->state();

        return $state['available'] && !$state['running'] && (string)$state['latest'] !== (string)($state['skip'] ?? '');
    }

    /** @return array<string,mixed> the state after the check */
    public function check(?int $now = null): array
    {
        $now = $now ?? time();
        try {
            $release = $this->latest();
            $this->remember(['checked_at' => $now, 'check_error' => '', 'latest' => $release->version(), 'notes' => $release->notes(), 'released' => $release->released()]);
        } catch (UpdateException | SignatureUnavailableException $e) {
            $this->remember(['checked_at' => $now, 'check_error' => $e->getMessage()]);
        }

        return $this->state();
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    public function install(?int $now = null): array
    {
        $now  = $now ?? time();
        $from = ($this->installed)();
        if (!$this->lock()) {
            return $this->finish(false, 'An update is already running.', $from, '', $now, false, false);
        }
        $to = '';
        try {
            $release = $this->latest();
            $to      = $release->version();
            $this->remember(['checked_at' => $now, 'check_error' => '', 'latest' => $to, 'notes' => $release->notes(), 'released' => $release->released()]);
            if (!$release->newerThan($from)) {
                return $this->finish(false, 'Version ' . $to . ' is not newer than the installed ' . $from . '. Nothing was changed.', $from, $to, $now, false);
            }
            if ($release->minPhp() !== '' && version_compare(PHP_VERSION, $release->minPhp(), '<')) {
                return $this->finish(false, 'Version ' . $to . ' needs PHP ' . $release->minPhp() . '; Plesk\'s PHP here is ' . PHP_VERSION . '. Update Plesk first. Nothing was changed.', $from, $to, $now, false);
            }
            $zip = $this->prepare($release);
        } catch (UpdateException | SignatureUnavailableException $e) {
            return $this->finish(false, $e->getMessage(), $from, $to, $now, false);
        }

        // from here on Plesk's installer works on the extension's folder
        [$code, $out] = ($this->install)($zip);
        @unlink($zip);
        clearstatcache();
        $now_installed = ($this->installed)();
        if ($code === 0 && $now_installed === $to) {
            $this->remember(['skip' => '']);

            return $this->finish(true, 'Version ' . $to . ' is installed.', $from, $to, $now, true);
        }
        $this->remember(['skip' => $to]); // not tried again by the daily automatic install
        $why = $code !== 0 ? 'Plesk\'s installer refused version ' . $to . ': ' . self::short($out) : 'Plesk\'s installer finished, but version ' . $now_installed . ' is installed, not ' . $to . '.';

        return $this->finish(false, $why . ($now_installed === $from ? ' Version ' . $from . ' is still installed.' : ' Install the extension by hand.'), $from, $to, $now, $now_installed !== $from);
    }

    /** The newest signed release description */
    private function latest(): Release
    {
        $json = ($this->fetch)($this->source . 'release.json');
        $sig  = ($this->fetch)($this->source . 'release.json.sig');
        if ($json === null || $sig === null) {
            throw new UpdateException('The update server could not be reached. Try again later.');
        }

        return Release::verified($json, $sig, $this->trustedKeys, self::PRODUCT, 'zip', self::NEEDED);
    }

    /** Downloads a release and checks it completely; the path of the checked ZIP */
    private function prepare(Release $release): string
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700, true) && !is_dir($this->work)) {
            throw new UpdateException('The work folder of the update could not be made.');
        }
        @chmod($this->work, 0700);
        $zip = $this->work . '/' . $release->asset();
        @unlink($zip);
        if (!($this->download)($this->source . $release->asset(), $zip)) {
            @unlink($zip);
            throw new UpdateException('The package of version ' . $release->version() . ' could not be downloaded. Try again later.');
        }
        clearstatcache();
        if (filesize($zip) !== $release->size() || !hash_equals($release->sha256(), (string)hash_file('sha256', $zip))) {
            @unlink($zip);
            throw new UpdateException('The downloaded package is not the signed one (size or checksum differ). Nothing was installed.');
        }
        // unpacked only to check it: every file against the signed list, nothing outside the list
        $stage = $this->work . '/stage';
        self::remove($stage);
        try {
            CoreUpdater::unpack($zip, $stage, $release->files());
            $meta = (string)@file_get_contents($stage . '/meta.xml');
            if (preg_match('#<id>\s*' . preg_quote(self::ID, '#') . '\s*</id>#', $meta) !== 1
                || preg_match('#<version>\s*([^<\s]+)\s*</version>#', $meta, $found) !== 1 || $found[1] !== $release->version()) {
                throw new UpdateException('The package is not version ' . $release->version() . ' of this extension. Nothing was installed.');
            }
        } catch (UpdateException $e) {
            @unlink($zip);
            throw $e;
        } finally {
            self::remove($stage);
        }

        return $zip;
    }

    /** The version in an installed extension's meta.xml, '' when it cannot be read */
    public static function versionIn(string $metaFile): string
    {
        $meta = is_file($metaFile) ? (string)@file_get_contents($metaFile) : '';

        return preg_match('#<version>\s*([^<\s]+)\s*</version>#', $meta, $found) === 1 ? $found[1] : '';
    }

    private static function isNewer(string $latest, string $installed): bool
    {
        return preg_match('/^\d+\.\d+\.\d+/', $installed) === 1 && version_compare($latest, $installed, '>');
    }

    /** Removes a folder of our own work folder with everything in it (no shell: the same on Windows) */
    private static function remove(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function lock(): bool
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700, true) && !is_dir($this->work)) {
            return false;
        }
        $handle = @fopen($this->work . '/lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return false;
        }
        $this->lockHandle = $handle;

        return true;
    }

    private function running(): bool
    {
        if ($this->lockHandle !== null || !is_file($this->work . '/lock')) {
            return false;
        }
        $handle = @fopen($this->work . '/lock', 'c');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free;
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    private function finish(bool $ok, string $message, string $from, string $to, int $now, bool $changed, bool $record = true): array
    {
        $result = ['ok' => $ok, 'message' => $message, 'from' => $from, 'to' => $to];
        if ($record) { // a refusal before anything was tried keeps the last real result on the page
            $this->remember(['last' => $result + ['at' => $now, 'changed' => $changed]]);
        }
        if ($this->lockHandle !== null) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }

        return $result;
    }

    /** @param array<string,mixed> $values */
    private function remember(array $values): void
    {
        $data = is_file($this->stateFile) ? json_decode((string)@file_get_contents($this->stateFile), true) : null;
        $data = array_merge(is_array($data) ? $data : [], $values);
        unset($data['installed'], $data['running'], $data['available']);
        $temp = $this->stateFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false) {
            @chmod($temp, 0600);
            if (!@rename($temp, $this->stateFile)) {
                @unlink($this->stateFile); // Windows does not rename over an existing file on every version
                @rename($temp, $this->stateFile) || @unlink($temp);
            }
        }
    }

    private static function short(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $l): bool => $l !== ''));
        $last  = $lines === [] ? 'no output' : (string)end($lines);

        return mb_substr($last, 0, 300);
    }

    /**
     * The updater of this server. $source and $extraKey are for a test release only (scripts/update.php reads
     * them from the environment of a command line; a page never passes them).
     */
    public static function forPlesk(string $source = '', string $extraKey = ''): self
    {
        Modules_Autoinstallssl_Core::boot();
        $var  = rtrim(pm_Context::getVarDir(), '/\\');
        $meta = rtrim(pm_Context::getPlibDir(), '/\\') . '/meta.xml';
        $keys = TrustedKeys::KEYS;
        if ($extraKey !== '') {
            $keys[] = $extraKey;
        }
        $https = static function (string $url, ?string $file = null): bool|string|null {
            if (!str_starts_with($url, 'https://') || !function_exists('curl_init')) {
                return $file === null ? null : false;
            }
            $curl = curl_init($url);
            $out  = $file !== null ? @fopen($file, 'wb') : null;
            if ($file !== null && $out === false) {
                return false;
            }
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => $file !== null ? 300 : 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'autoinstallssl-plesk-updater',
                CURLOPT_FAILONERROR    => true,
            ] + ($out !== null ? [CURLOPT_FILE => $out] : [CURLOPT_RETURNTRANSFER => true]));
            $body = curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            if ($out !== null) {
                fclose($out);

                return $body !== false && $code === 200;
            }

            return is_string($body) && $code === 200 && strlen($body) <= 1024 * 1024 ? $body : null;
        };

        return new self(
            static fn (string $url): ?string => $https($url),
            static fn (string $url, string $file): bool => $https($url, $file) === true,
            static function (string $zip): array {
                try {
                    $result = pm_ApiCli::call('extension', ['--upgrade', $zip], pm_ApiCli::RESULT_FULL);

                    return [(int)$result['code'], trim((string)$result['stdout'] . "\n" . (string)$result['stderr'])];
                } catch (Throwable $e) {
                    return [1, $e->getMessage()];
                }
            },
            static fn (): string => self::versionIn($meta),
            $var . '/update',
            $var . '/update.json',
            $keys,
            $source !== '' && str_starts_with($source, 'https://') ? rtrim($source, '/') . '/' : self::SOURCE,
        );
    }
}
