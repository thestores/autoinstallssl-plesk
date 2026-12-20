<?php

declare(strict_types=1);

use SslPlugin\Support\Redactor;

/**
 * The extension's own log for the hosting provider: one line per background run and one per user whose run
 * failed. Kept in the extension's var folder (readable by Plesk only), shown on the administrator's Log page.
 * Tokens and private keys never get in: every line goes through the redactor first.
 */
final class Modules_Autoinstallssl_Log
{
    /** the file is cut back to its newer half when it grows past this */
    private const MAX_BYTES = 524288;

    public static function file(): string
    {
        return rtrim(pm_Context::getVarDir(), '/') . '/job.log';
    }

    public static function add(string $kind, string $text): void
    {
        $file = self::file();
        $line = gmdate('Y-m-d H:i:s') . ' ' . $kind . ' ' . mb_substr((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', Redactor::text($text)), 0, 600) . "\n";
        if ((int)@filesize($file) > self::MAX_BYTES) {
            $old = (string)@file_get_contents($file);
            $cut = strpos($old, "\n", intdiv(strlen($old), 2));
            @file_put_contents($file, $cut === false ? '' : substr($old, $cut + 1), LOCK_EX);
        }
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
    }

    /**
     * The newest lines first.
     *
     * @return array<int,array{time:string,kind:string,text:string}>
     */
    public static function tail(int $lines = 200, ?string $file = null): array
    {
        $file = $file ?? self::file();
        $size = (int)@filesize($file);
        if ($size <= 0 || ($handle = @fopen($file, 'r')) === false) {
            return [];
        }
        fseek($handle, max(0, $size - 131072));
        $text = (string)stream_get_contents($handle);
        fclose($handle);
        $out = [];
        foreach (array_reverse(array_slice(explode("\n", trim($text)), -$lines)) as $line) {
            if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) ([a-z]+) (.*)$/', $line, $m) === 1) {
                $out[] = ['time' => $m[1], 'kind' => $m[2], 'text' => $m[3]];
            }
        }

        return $out;
    }
}
