<?php
/**
 * Administrator: the orders of the earlier version (AutoInstall SSL 3.x) and moving them over.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array{title:string,text:string,tone:string}|null $flash
 * @var array<int,array{id:int,order:string,domain:string,plan:string,owner:string,owner_id:int,expires:string,note:string}> $rows
 * @var array<int,array{at:int,ok:bool,message:string,domain:string}> $results  what the last try said, by row
 * @var bool $mismatch     the earlier version and this one are in different modes (test / real)
 * @var bool $oldTest      the earlier version is in test mode
 * @var bool $credentials  reseller API credentials are saved for that mode
 */
$labels = [
    'ready'     => ['Ready to move', 'info'],
    'moved'     => ['Moved', 'success'],
    'replaced'  => ['Replaced earlier', ''],
    'ended'     => ['Ended', ''],
    'no_token'  => ['No token', 'warning'],
    'bad_token' => ['Token unreadable', 'warning'],
    'gone'      => ['Domain gone', ''],
    'busy'      => ['Waiting for a certificate', 'warning'],
];
$ready = count(array_filter($rows, static fn (array $r): bool => $r['plan'] === 'ready'));
$moved = count(array_filter($rows, static fn (array $r): bool => $r['plan'] === 'moved'));
$open  = count(array_filter($rows, static fn (array $r): bool => in_array($r['plan'], ['ready', 'busy', 'no_token', 'bad_token'], true)));
$can   = !$mismatch && $credentials;
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Move from AutoInstall SSL 3.x</h1>
        <p class="sp-lead">The orders of the earlier version 3.x on this server. This version was installed in its place, so nothing renews these orders until they are moved; the background job moves them by itself, a few every five minutes. Moving an order puts its token on the list of the customer who owns the domain and keeps the certificate that is installed. Customers are not asked for anything.</p>
    </div>
<?php if ($can && $ready > 0): ?>
    <div class="sp-row">
        <form method="post" action="<?= $e($self . '?page=migrate') ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('migrate:all')) ?>">
            <input type="hidden" name="do" value="all">
            <button class="sp-btn sp-btn--primary" type="submit">Move all that are ready (<?= (int)min($ready, Modules_Autoinstallssl_Migration::BATCH) ?>)</button>
        </form>
    </div>
<?php endif; ?>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if ($mismatch): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'The earlier version worked in the other mode', 'text' => ($oldTest ? 'The earlier version worked in test mode, this one works with real certificates.' : 'The earlier version worked with real certificates, this one is in Test mode.') . ' Change Test mode in Settings, then come back: nothing can be moved before.']) ?>
<?php elseif (!$credentials): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Reseller API credentials are needed first', 'text' => 'The tokens of the earlier version only work with your Partner Code and API key. Enter them in Settings (' . ($oldTest ? 'Test' : 'Live') . '), then come back.']) ?>
<?php elseif ($rows !== [] && $open === 0): ?>
<?= $this->part('notice', ['tone' => 'success', 'title' => 'Nothing is left to move', 'text' => 'Every order of the earlier version is moved or has ended. Its certificates stay installed.']) ?>
<?php endif; ?>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">The earlier version has no orders here</h2>
        <p class="sp-lead">There is nothing to move.</p>
    </div>
</div>
<?php else: ?>
<p class="sp-help"><?= (int)count($rows) ?> orders: <?= (int)$ready ?> <?= $can ? 'ready to move' : 'waiting (cannot be moved yet, see above)' ?>, <?= (int)$moved ?> moved, <?= (int)(count($rows) - $ready - $moved) ?> other.</p>
<div class="sp-card sp-list--whm">
    <div class="sp-list__head" aria-hidden="true">
        <span>Customer</span>
        <span>Domain</span>
        <span>What happens</span>
        <span>Certificate expires</span>
        <span>Order</span>
    </div>
    <ul>
<?php foreach ($rows as $row):
    [$label, $tone] = $labels[$row['plan']] ?? [$row['plan'], ''];
    if (!$can && $row['plan'] === 'ready') {
        [$label, $tone] = ['Waiting', ''];
    }
    $last = $results[$row['id']] ?? null;
?>
        <li class="sp-list__row">
            <div class="sp-list__cell"><span class="sp-list__label">Customer </span><?= $row['owner'] !== '' ? '<strong>' . $e($row['owner']) . '</strong>' : '<span class="sp-muted">Nobody</span>' ?></div>
            <div class="sp-list__cell"><?= $e($row['domain']) ?></div>
            <div class="sp-list__cell"><span class="sp-badge<?= $tone !== '' ? ' sp-badge--' . $e($tone) : '' ?>"><?= $e($label) ?></span></div>
            <div class="sp-list__cell"><span class="sp-list__label">Expires </span><?= $row['expires'] !== '' ? $e($row['expires']) : '<span class="sp-muted">Unknown</span>' ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Order </span><?= $e($row['order']) ?></div>
            <p class="sp-list__problem"><?= $e($last !== null && !($row['plan'] === 'ready' && $last['ok']) && $row['plan'] !== 'moved' ? 'Last try, ' . gmdate('j M Y, H:i', $last['at']) . ' UTC: ' . $last['message'] : ($row['note'] !== '' ? $row['note'] : Modules_Autoinstallssl_Migration::why($row['plan']))) ?></p>
<?php if ($can && $row['plan'] === 'ready'): ?>
            <div class="sp-list__problem sp-row">
                <form method="post" action="<?= $e($self . '?page=migrate') ?>">
                    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('migrate:' . $row['id'])) ?>">
                    <input type="hidden" name="do" value="move">
                    <input type="hidden" name="row" value="<?= (int)$row['id'] ?>">
                    <button class="sp-btn" type="submit">Move this order</button>
                </form>
            </div>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<p class="sp-help">An order that is not moved stays as the earlier version left it: its certificate stays installed, but nothing renews it. An order that was refused is tried again once a day. From the command line: <code>plesk bin extension --exec autoinstallssl migrate.php list | run [ROW]</code>.</p>
<?php endif; ?>
