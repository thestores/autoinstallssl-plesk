<?php
/**
 * Plesk administrator: every customer's certificates.
 * @var string $pages  the pages a customer sees (the administrator can use them for any website)
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array<string,string>|null $flash
 * @var array<int,array<string,mixed>> $rows  owner, account, name, names, label, tone, days, not_after, sites, problem, checked_at
 * @var array<string,int> $counts  accounts, certificates, active, progress, problems, expiring, renewals
 * @var int $writtenAt  when the scheduler last finished, 0 = never
 * @var bool $scheduled  the task is in Plesk's scheduler
 * @var bool $sandbox
 * @var string $version
 * @var string $find  what the list is searched for ('' = everything)
 * @var int $found  rows after the filters, on all pages
 * @var int $pageNo
 * @var int $pageCount
 * @var string $newer  a released version newer than the installed one, '' = none
 * @var bool $readOnly  a reseller's view: own and own customers' certificates, nothing to start or change
 */
$readOnly = $readOnly ?? false;
use SslPlugin\View\View;

$find = $find ?? '';
// a link to this list that keeps the filter, the search and (when asked) the page
$link = static function (array $change = []) use ($self, $attention, $find): string {
    $query = array_filter(['show' => $attention ? 'attention' : '', 'q' => $find] + $change, static fn ($v): bool => $v !== '' && $v !== null && $v !== 1);

    return $self . ($query !== [] ? '?' . http_build_query($query) : '');
};
$ago = static function (int $time): string {
    $seconds = max(0, time() - $time);

    return match (true) {
        $seconds < 90    => 'just now',
        $seconds < 5400  => round($seconds / 60) . ' minutes ago',
        $seconds < 86400 => round($seconds / 3600) . ' hours ago',
        default          => round($seconds / 86400) . ' days ago',
    };
};
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Certificates</h1>
        <p class="sp-lead"><?= $readOnly ? 'Your certificates and those of your customers, with their state and expiry. Each customer manages their own certificates; here you see where help is needed.' : 'Certificates the customers on this server manage with the extension.' ?></p>
    </div>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($pages) ?>"><?= $readOnly ? 'My own certificates' : 'Add or manage certificates' ?></a>
<?php if (!$readOnly): ?>
        <a class="sp-btn" href="<?= $e($self . '?page=logs') ?>">Logs</a>
        <a class="sp-btn" href="<?= $e($self . '?page=log') ?>">Runs</a>
        <a class="sp-btn" href="<?= $e($self . '?page=settings') ?>">Settings</a>
        <a class="sp-btn" href="<?= $e($self . '?page=update') ?>">Updates</a>
<?php if (!empty($migration)): ?>
        <a class="sp-btn" href="<?= $e($self . '?page=migrate') ?>">Move from 3.x</a>
<?php endif; ?>
        <form method="post" action="<?= $e($self) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('run')) ?>">
            <input type="hidden" name="do" value="run">
            <button class="sp-btn sp-btn--primary" type="submit">Check all customers now</button>
        </form>
<?php endif; ?>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>
<?php
// installed in place of the earlier version 3.x: its orders that are not moved yet are renewed by nobody
$waiting3x = 0;
$refused3x = 0;
if (!$readOnly && !empty($migration)) {
    $tried3x = Modules_Autoinstallssl_Migration::results();
    foreach (Modules_Autoinstallssl_Migration::rows() as $old) {
        if ($old['plan'] === 'ready' && !isset($tried3x[$old['id']])) {
            $waiting3x++;
        } elseif (in_array($old['plan'], ['ready', 'no_token', 'bad_token'], true)) {
            $refused3x++;
        }
    }
}
?>
<?php if ($waiting3x > 0): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => $waiting3x . ($waiting3x === 1 ? ' order of the earlier version 3.x is being moved over' : ' orders of the earlier version 3.x are being moved over'), 'text' => 'The background job moves a few every five minutes. Nothing renews an order until it is moved.']) ?>
<?php endif; ?>
<?php if ($refused3x > 0): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => $refused3x . ($refused3x === 1 ? ' order of the earlier version 3.x could not be moved' : ' orders of the earlier version 3.x could not be moved'), 'text' => 'Nothing renews an order until it is moved. Open "Move from 3.x" to see what holds it back.']) ?>
<?php endif; ?>
<?php if (($newer ?? '') !== ''): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'Version ' . $newer . ' is available', 'text' => 'You have ' . $version . '. See what is new and install it on the Updates page.']) ?>
<?php endif; ?>
<?php if ($sandbox): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Test mode is on', 'text' => 'Tokens are checked against the test environment and certificates are not trusted by browsers. Switch it off in Settings before customers use the extension.']) ?>
<?php endif; ?>
<?php if ($readOnly): ?>
<?php elseif (!$scheduled): ?>
<?= $this->part('notice', ['tone' => 'danger', 'title' => 'The scheduled task is missing', 'text' => 'Without it certificates only move on when a customer opens the page. Install the extension again (same version) to put the task back into Plesk\'s scheduler.']) ?>
<?php elseif ($writtenAt > 0 && time() - $writtenAt > 3600): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'The background job has not finished a run for over an hour', 'text' => 'Last run: ' . gmdate('j M Y, H:i', $writtenAt) . ' UTC. Check Tools & Settings, Scheduled Tasks, and the Log page.']) ?>
<?php endif; ?>

<div class="sp-stats">
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['certificates'] ?></span><span class="sp-stat__l">Certificates of <?= (int)$counts['accounts'] ?> <?= $counts['accounts'] === 1 ? 'customer' : 'customers' ?></span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['active'] ?></span><span class="sp-stat__l">Active</span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['progress'] ?></span><span class="sp-stat__l">In progress</span></div>
    <div class="sp-stat<?= $counts['problems'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['problems'] ?></span><span class="sp-stat__l">Need attention</span></div>
    <div class="sp-stat<?= $counts['expiring'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['expiring'] ?></span><span class="sp-stat__l">End within 30 days</span></div>
    <div class="sp-stat<?= ($counts['renewals'] ?? 0) > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)($counts['renewals'] ?? 0) ?></span><span class="sp-stat__l">Orders to renew</span></div>
</div>

<?php if ($all === 0): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">No certificates yet</h2>
        <p class="sp-lead"><?= $readOnly ? 'Neither you nor your customers have added a certificate yet. A certificate shows up here a few minutes after its token is added.' : 'Nobody on this server has added a certificate yet. A certificate shows up here a few minutes after a customer adds a token.' ?></p>
    </div>
</div>
<?php else: ?>
<div class="sp-row sp-log-filter" role="group" aria-label="Show">
    <a class="sp-btn<?= !$attention ? ' sp-btn--primary' : '' ?>" href="<?= $e($self . ($find !== '' ? '?' . http_build_query(['q' => $find]) : '')) ?>"<?= !$attention ? ' aria-current="page"' : '' ?>>Everything</a>
    <a class="sp-btn<?= $attention ? ' sp-btn--primary' : '' ?>" href="<?= $e($self . '?' . http_build_query(array_filter(['show' => 'attention', 'q' => $find]))) ?>"<?= $attention ? ' aria-current="page"' : '' ?>>Needs attention</a>
    <form method="get" action="<?= $e($self) ?>" class="sp-row" role="search">
<?php if ($attention): ?>
        <input type="hidden" name="show" value="attention">
<?php endif; ?>
        <input class="sp-input" type="search" name="q" value="<?= $e($find) ?>" maxlength="100" placeholder="Customer or domain" aria-label="Find a customer or a domain">
        <button class="sp-btn" type="submit">Find</button>
<?php if ($find !== ''): ?>
        <a class="sp-btn" href="<?= $e($self . ($attention ? '?show=attention' : '')) ?>">Show all</a>
<?php endif; ?>
    </form>
</div>
<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
<?php if ($find !== ''): ?>
        <h2 class="sp-subtitle">Nothing found</h2>
        <p class="sp-lead">No customer and no domain<?= $attention ? ' that needs attention' : '' ?> has &ldquo;<?= $e($find) ?>&rdquo; in its name.</p>
<?php else: ?>
        <h2 class="sp-subtitle">Nothing needs attention</h2>
        <p class="sp-lead">No certificate has a problem and none ends within 30 days.</p>
<?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-list--whm">
    <div class="sp-list__head" aria-hidden="true">
        <span>Customer</span>
        <span>Domain</span>
        <span>Status</span>
        <span>Certificate expires</span>
        <span>Last checked</span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell"><span class="sp-list__label">Customer </span><strong><?= $e($row['owner']) ?></strong></div>
            <div class="sp-list__cell">
                <?= $row['name'] !== '' ? $e($row['name']) : '<span class="sp-muted">No website chosen yet</span>' ?>
<?php if ($row['names'] > 1): ?>
                <span class="sp-muted">+<?= (int)$row['names'] - 1 ?> more</span>
<?php endif; ?>
            </div>
            <div class="sp-list__cell"><span class="sp-badge sp-badge--<?= $e($row['tone']) ?>"><?= $e($row['label']) ?></span></div>
            <div class="sp-list__cell"><span class="sp-list__label">Expires </span><?php if ($row['not_after'] > 0): ?><?= $e(View::date($row['not_after'])) ?><?php if ($row['days'] !== null && $row['days'] <= 30): ?> <span class="sp-muted">(<?= $row['days'] < 0 ? 'ended' : (int)$row['days'] . ' days' ?>)</span><?php endif; ?><?php else: ?><span class="sp-muted">Not installed</span><?php endif; ?><?php if (($row['order_days'] ?? null) !== null && $row['order_days'] <= 30): ?><div class="sp-list__sub"><span><?= $row['order_days'] < 0 ? 'Order ended ' : 'Order ends ' ?><?= $e(View::date($row['order_ends'])) ?>: needs a renewal</span></div><?php endif; ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Checked </span><?= $row['checked_at'] > 0 ? $e($ago($row['checked_at'])) : '<span class="sp-muted">Never</span>' ?></div>
<?php if ($row['problem'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['problem']) ?></p>
<?php endif; ?>
<?php if (!$readOnly): ?>
            <div class="sp-list__problem sp-row">
<?php if ($canCheck): ?>
                <form method="post" action="<?= $e($link(['p' => $pageNo])) ?>">
                    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('check')) ?>">
                    <input type="hidden" name="do" value="check">
                    <input type="hidden" name="account" value="<?= $e($row['account']) ?>">
                    <button class="sp-btn" type="submit" title="Asks about this customer's orders again now and installs what is ready">Check this customer now</button>
                </form>
<?php endif; ?>
                <a class="sp-btn" href="<?= $e($self . '?' . http_build_query(['page' => 'logs', 'account' => $row['account']])) ?>">Logs</a>
<?php if (($pages ?? '') !== '' && preg_match('/^c([1-9][0-9]*)$/', (string)$row['account'], $who) === 1): ?>
                <a class="sp-btn" href="<?= $e($pages . '/as/' . (int)$who[1]) ?>" title="Opens this customer's certificate list; what you order there belongs to the customer">Open this customer's list</a>
<?php endif; ?>
            </div>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php if ($pageCount > 1 || $find !== ''): ?>
<div class="sp-row sp-log-filter" role="navigation" aria-label="Pages">
<?php if ($pageNo > 1): ?>
    <a class="sp-btn" href="<?= $e($link(['p' => $pageNo - 1])) ?>">&larr; Previous</a>
<?php endif; ?>
    <span class="sp-small sp-muted"><?= (int)$found ?> <?= $found === 1 ? 'certificate' : 'certificates' ?><?= $pageCount > 1 ? ' &middot; page ' . (int)$pageNo . ' of ' . (int)$pageCount : '' ?></span>
<?php if ($pageNo < $pageCount): ?>
    <a class="sp-btn" href="<?= $e($link(['p' => $pageNo + 1])) ?>">Next &rarr;</a>
<?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?> &middot; <?= $writtenAt > 0 ? ($readOnly ? 'Last updated ' : 'Background job last finished ') . $e($ago($writtenAt)) : 'The background job has not finished a run yet' ?></p>
