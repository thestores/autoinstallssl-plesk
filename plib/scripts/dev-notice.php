<?php

declare(strict_types=1);

/**
 * Development only: puts a test message into a Plesk user's notification list.
 *   plesk bin extension --exec sslautomation dev-notice.php [<login>] [<subject>]
 */

pm_Context::init('sslautomation');
Modules_Sslautomation_Core::boot();

$client = ($argv[1] ?? '') === '' ? null : pm_Client::getByLogin((string)$argv[1]);
try {
    $out = (new pm_Notification())->send(Modules_Sslautomation_Notice_Alert::ID, [
        'subject' => (string)($argv[2] ?? 'Test: a certificate needs your attention'),
        'text'    => 'This is a test message from the SSL extension.',
    ], $client);
    echo 'sent to ' . count((array)$out) . " reader(s)\n";
} catch (Throwable $e) {
    echo 'failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}

// the same sender the background job uses for alerts: mail to a local mailbox, then the administrator's list
if (($argv[3] ?? '') === 'alert') {
    $mailer = new Modules_Sslautomation_NoticeMailer(
        Modules_Sslautomation_Job::mailer(),
        Modules_Sslautomation_Job::ownerName('c' . (int)$client->getId()),
    );
    echo 'alert sent: ' . json_encode($mailer->send((string)($argv[4] ?? 'postmaster@t1.plesk.ggssl.com'), 'Test: "shop" & <more> ends in 5 days', "Hello,\n\nthe order for your certificate ends in 5 days.\nRenew it on the SSL Certificates page.\n")) . "\n";
}
