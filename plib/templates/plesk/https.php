<?php
/**
 * Plesk, below a certificate's page: the redirect to HTTPS and HSTS of the websites the certificate is on.
 *
 * @var \SslPlugin\View\View $this
 * @var \Closure $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id                 the certificate
 * @var array<int,array{id:int,name:string,redirect:bool,hsts:bool,mail?:string,webmail?:string}> $sites
 * @var bool $hstsAvailable        Plesk's SSL It! extension is there
 * @var bool $test                 a test certificate: browsers do not trust it, so HSTS is not offered
 * @var array{tone:string,title:string,text:string}|null $flash
 */
$tr     = static fn (string $text): string => Modules_Autoinstallssl_Text::t($text);
$uses   = static fn (string $which): string => $which === 'this' ? $tr('this certificate') : ($which === 'server' ? $tr('the server\'s own certificate') : $tr('another certificate'));
$action = $self . '?' . http_build_query(['page' => 'view', 'id' => $id]);
$form   = static function (int $site, string $what, bool $on, string $label, bool $primary = false) use ($e, $guard, $action): string {
    return '<form method="post" action="' . $e($action) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('https')) . '">'
        . '<input type="hidden" name="do" value="https"><input type="hidden" name="site" value="' . $site . '">'
        . '<input type="hidden" name="what" value="' . $e($what) . '"><input type="hidden" name="to" value="' . ($on ? 'on' : 'off') . '">'
        . '<button class="sp-btn' . ($primary ? ' sp-btn--primary' : '') . '" type="submit">' . $e($label) . '</button></form>';
};
?>
<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>
<div class="sp-card" id="sp-https">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $e($tr('HTTPS for visitors')) ?></h2></div>
    <div class="sp-card__body">
    <p class="sp-lead"><?= $e($tr('The certificate makes HTTPS possible; these two switches make visitors use it. They are Plesk\'s own settings of the website and can also be changed in its hosting and SSL/TLS settings.')) ?></p>
<?php foreach ($sites as $site): ?>
    <div class="sp-row sp-https__site">
        <div>
            <strong><?= $e($site['name']) ?></strong>
            <div class="sp-small sp-muted"><?= $e($tr('Redirect from HTTP to HTTPS:')) ?> <strong><?= $e($tr($site['redirect'] ? 'on' : 'off')) ?></strong><?php if ($hstsAvailable): ?> &middot; HSTS: <strong><?= $e($tr($site['hsts'] ? 'on' : 'off')) ?></strong><?php endif; ?></div>
<?php if (($site['mail'] ?? '') !== '' || ($site['webmail'] ?? '') !== ''): ?>
            <div class="sp-small sp-muted"><?php if (($site['mail'] ?? '') !== ''): ?><?= $e($tr('Mail (IMAP, POP3, SMTP) uses:')) ?> <strong><?= $e($uses($site['mail'])) ?></strong><?php endif; ?><?php if (($site['mail'] ?? '') !== '' && ($site['webmail'] ?? '') !== ''): ?> &middot; <?php endif; ?><?php if (($site['webmail'] ?? '') !== ''): ?><?= $e($tr('Webmail uses:')) ?> <strong><?= $e($uses($site['webmail'])) ?></strong><?php endif; ?></div>
<?php endif; ?>
        </div>
        <div class="sp-row sp-https__buttons">
            <?= $form($site['id'], 'redirect', !$site['redirect'], $tr($site['redirect'] ? 'Switch the redirect off' : 'Redirect visitors to HTTPS'), !$site['redirect']) ?>
<?php if ($hstsAvailable && $site['hsts']): ?>
            <?= $form($site['id'], 'hsts', false, $tr('Switch HSTS off')) ?>
<?php elseif ($hstsAvailable && !$test): ?>
            <?= $form($site['id'], 'hsts', true, $tr('Switch HSTS on')) ?>
<?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
    <p class="sp-small sp-muted"><strong><?= $e($tr('Redirect:')) ?></strong> <?= $e($tr('a visitor who opens the http:// address is sent to https://.')) ?> <strong>HSTS:</strong> <?= $e($tr('browsers remember for six months that this website must be opened over HTTPS and refuse to open it any other way, also when the certificate has run out. Switch HSTS on only when every page of the website works over HTTPS; switching it off later reaches a browser only on its next visit.')) ?></p>
<?php if ($test && $hstsAvailable): ?>
    <p class="sp-small sp-muted"><?= $e($tr('This is a test certificate that browsers do not trust, so HSTS cannot be switched on for it here.')) ?></p>
<?php endif; ?>
</div>
</div>
