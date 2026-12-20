<?php

declare(strict_types=1);

use SslPlugin\Alert\HtmlMailer;
use SslPlugin\Alert\Mailer;

/**
 * Sends an alert as before and, once it has gone out, tells the server administrator in Plesk's notification
 * list which customer was told what. The list never decides anything: when Plesk refuses the message the alert
 * still counts as sent. A designed (HTML) mail goes out when the mailer behind can send one, plain text otherwise.
 */
final class Modules_Autoinstallssl_NoticeMailer implements HtmlMailer
{
    public function __construct(private readonly Mailer $inner, private readonly string $owner)
    {
    }

    public function send(string $to, string $subject, string $body, array $copies = []): bool
    {
        return $this->inner->send($to, $subject, $body, $copies) && $this->told($subject, $body);
    }

    public function sendHtml(string $to, string $subject, string $text, string $html, array $copies = [], array $images = []): bool
    {
        $sent = $this->inner instanceof HtmlMailer
            ? $this->inner->sendHtml($to, $subject, $text, $html, $copies, $images)
            : $this->inner->send($to, $subject, $text, $copies);

        return $sent && $this->told($subject, $text);
    }

    /** A mail that did not go out is tried again with the next run: no message per attempt. */
    private function told(string $subject, string $body): bool
    {
        try {
            $text = trim((string)preg_replace('/\s+/', ' ', $body));
            (new pm_Notification())->send(Modules_Autoinstallssl_Notice_Alert::ID, [
                // plain words only: the list shows the subject as it is stored
                'subject' => mb_substr(trim((string)preg_replace('/[<>&"\s]+/', ' ', $this->owner . ': ' . $subject)), 0, 240),
                'text'    => 'The customer was told by e-mail: ' . mb_substr($text, 0, 600) . (mb_strlen($text) > 600 ? '...' : ''),
            ]);
        } catch (Throwable $e) {
            pm_Log::warn('autoinstallssl: notification list: ' . get_class($e) . ': ' . $e->getMessage());
        }

        return true;
    }
}
