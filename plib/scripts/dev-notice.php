<?php

declare(strict_types=1);

/**
 * Development only: puts a test message into a Plesk user's notification list.
 *   plesk bin extension --exec autoinstallssl dev-notice.php [<login>] [<subject>]
 */

pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

$client = ($argv[1] ?? '') === '' ? null : pm_Client::getByLogin((string)$argv[1]);
try {
    $out = (new pm_Notification())->send(Modules_Autoinstallssl_Notice_Alert::ID, [
        'subject' => (string)($argv[2] ?? 'Test: a certificate needs your attention'),
        'text'    => 'This is a test message from the SSL extension.',
    ], $client);
    echo 'sent to ' . count((array)$out) . " reader(s)\n";
} catch (Throwable $e) {
    echo 'failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}

// the same sender the background job uses for alerts: mail to a local mailbox, then the administrator's list
if (($argv[3] ?? '') === 'alert') {
    $mailer = new Modules_Autoinstallssl_NoticeMailer(
        Modules_Autoinstallssl_Job::mailer(),
        Modules_Autoinstallssl_Job::ownerName('c' . (int)$client->getId()),
    );
    echo 'alert sent: ' . json_encode($mailer->send((string)($argv[4] ?? 'postmaster@t1.plesk.ggssl.com'), 'Test: "shop" & <more> ends in 5 days', "Hello,\n\nthe order for your certificate ends in 5 days.\nRenew it on the AutoInstall SSL page.\n")) . "\n";
}

// the designed mail, built as the alerts build it: logo and colour from the settings, the plain text beside it
if (($argv[3] ?? '') === 'html') {
    $config = Modules_Autoinstallssl_Core::config();
    $logo   = $config->logoImage();
    $lines  = ['Hello,', 'the order for your certificate "shop" & <more> ends in 5 days.', 'Renew it on the AutoInstall SSL page.'];
    $html   = \SslPlugin\Alert\HtmlBody::render('Test: a certificate ends in 5 days', $lines, 'This is a test message from the SSL extension.', $config->brandName(), $config->accentColour(), $logo !== null);
    $mailer = new Modules_Autoinstallssl_NoticeMailer(
        Modules_Autoinstallssl_Job::mailer(),
        Modules_Autoinstallssl_Job::ownerName('c' . (int)$client->getId()),
    );
    echo 'logo: ' . ($logo !== null ? $logo['type'] . ', ' . strlen($logo['bytes']) . ' bytes' : 'none') . "\n";
    echo 'html alert sent: ' . json_encode($mailer->sendHtml((string)($argv[4] ?? 'postmaster@t1.plesk.ggssl.com'), 'Test: a certificate ends in 5 days', implode("\n\n", $lines), $html, [], $logo !== null ? [\SslPlugin\Alert\HtmlBody::LOGO_ID => $logo] : [])) . "\n";
}
