<?php

declare(strict_types=1);

use SslPlugin\Alert\Mailer;
use SslPlugin\Alert\SendmailMailer;

/**
 * Alert mail on Plesk for Windows, where there is no sendmail: the mail is handed to Plesk's own mail tool
 * (plesk_sendmail.exe), which sends it through the mail server set up in Plesk, as Plesk's own messages go.
 * The tool takes one recipient per call, so every copy is a mail of its own.
 *
 * Plain text only, on purpose: the tool can take an HTML text too, but it puts the two side by side (multipart/mixed)
 * instead of as two forms of one message, so a mail program shows the text twice or the HTML as an attached file.
 */
final class Modules_Autoinstallssl_WindowsMailer implements Mailer
{
    public function __construct(
        private readonly string $fromName,
        private readonly string $binary,
        private readonly string $fromAddress,
        private readonly string $tempFolder,
    ) {
    }

    public static function binary(): string
    {
        return dirname(rtrim(pm_Context::getPlibDir(), '/\\'), 3) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'plesk_sendmail.exe';
    }

    public function send(string $to, string $subject, string $body, array $copies = []): bool
    {
        $to   = SendmailMailer::address($to);
        $from = SendmailMailer::address($this->fromAddress);
        if ($to === '' || $from === '' || !is_file($this->binary)) {
            return false; // Plesk's tool needs a sender: the administrator's address in Plesk
        }
        if (!is_dir($this->tempFolder) && !@mkdir($this->tempFolder, 0700, true)) {
            return false;
        }
        $file = $this->tempFolder . DIRECTORY_SEPARATOR . 'mail-' . bin2hex(random_bytes(8)) . '.txt';
        if (@file_put_contents($file, str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $body)) === false) {
            return false;
        }
        try {
            $sent = $this->one($from, $to, $subject, $file);
            if ($sent) {
                foreach ($copies as $copy) {
                    $copy = SendmailMailer::address((string)$copy);
                    if ($copy !== '' && $copy !== $to) {
                        $this->one($from, $copy, $subject, $file); // the main recipient decides whether it counts as sent
                    }
                }
            }

            return $sent;
        } finally {
            @unlink($file);
        }
    }

    private function one(string $from, string $to, string $subject, string $bodyFile): bool
    {
        // the tool wants a name for both sides: the address stands in where there is none
        $name    = self::line($this->fromName);
        $command = [
            $this->binary, '--send',
            '--from=' . $from, '--from-name=' . ($name !== '' ? $name : $from),
            '--to=' . $to, '--to-name=' . $to,
            '--subject=' . self::line($subject), '--body=' . $bodyFile,
        ];
        // an argument list, never a command line: nothing in a subject can reach the shell
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0;
    }

    private static function line(string $text): string
    {
        return trim((string)preg_replace('/[\x00-\x1f\x7f"]+/', ' ', $text));
    }
}
