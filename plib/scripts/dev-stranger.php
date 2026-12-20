<?php

declare(strict_types=1);

/**
 * Development only: runs every action of the customer pages, and every service below them, as one Plesk user
 * (the stranger) against the domains and certificates of another (the victim). Nothing may get through.
 *   plesk bin extension --exec autoinstallssl dev-stranger.php <victim login> <stranger login>
 *
 * The pages get a correct form token for every action, so what is tested is the wall itself (the guard and the
 * per-owner store), not the token. No call can reach the certificate service: the transport here only counts.
 * Whatever the outcome, nothing of the victim's is changed: where a failed wall would change something, the
 * value asked for is the one that is already there, a name that does not exist, or rubbish Plesk refuses.
 * Prints one line per check and ends with "N checks, M failed"; exit code 1 when anything failed.
 */

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Order\EnrollRequest;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\View\View;
use SslPlugin\Web\App;
use SslPlugin\Web\FormGuard;

pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

$victim   = pm_Client::getByLogin((string)($argv[1] ?? ''));
$stranger = pm_Client::getByLogin((string)($argv[2] ?? ''));
if ((int)$victim->getId() === (int)$stranger->getId() || $stranger->isAdmin()) {
    echo "the stranger must be another user and not the administrator\n";
    exit(2);
}

$checks = 0;
$failed = 0;
$check  = static function (bool $ok, string $what) use (&$checks, &$failed): void {
    $checks++;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
};
/** true when the call threw; a call that came back is the failure */
$refused = static function (callable $call): bool {
    try {
        $call();
    } catch (Throwable $e) {
        return true;
    }

    return false;
};

// --- what belongs to whom -------------------------------------------------------------------------------
$vGuard   = new Modules_Autoinstallssl_Guard($victim, false);
$vDomains = new Modules_Autoinstallssl_Domains($vGuard, '');
$vRepo    = new Modules_Autoinstallssl_Repository($vGuard);
$own      = [];
foreach ([true, false] as $plan) {
    foreach ((new Modules_Autoinstallssl_Guard($stranger, $plan))->domains() as $id => $domain) {
        $own[$id] = strtolower($domain->getName());
    }
}
$theirs = [];
foreach ($vGuard->domains() as $id => $domain) {
    if (!isset($own[$id])) {
        $theirs[$id] = $domain;
    }
}
if ($theirs === []) {
    echo "the victim has no domain the stranger does not also have: nothing to test\n";
    exit(2);
}
$names = array_map(static fn (pm_Domain $d): string => strtolower($d->getName()), $theirs);
// a name of the victim that is not part of one of the stranger's own names (sub.own.tld of another owner)
$secretNames = array_values(array_filter($names, static fn (string $n): bool => !in_array(true, array_map(static fn (string $o): bool => str_contains($o, $n), $own), true)));

$vStore   = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$victim->getId()), ServerId::current());
$vRecords = $vStore->read()->all();
$vFile    = $vStore->directory() . '/store.json';
$vBefore  = is_file($vFile) ? hash_file('sha256', $vFile) : '';
$secrets  = $secretNames;
foreach ($vRecords as $record) {
    if ($record->orderRef !== '' && strlen($record->orderRef) >= 5) {
        $secrets[] = $record->orderRef;
    }
    if ($record->token !== '') {
        $secrets[] = $record->token;
    }
}
// what the stranger legitimately has (an order kept after its domain changed owner shows that name): no secret
$sOwnStore = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$stranger->getId()), ServerId::current());
$ownText   = strtolower((string)json_encode(array_map(static fn ($r): array => [$r->names, $r->orderRef, $r->choices, $r->installed], $sOwnStore->read()->all())));
$skipped   = array_values(array_filter($secrets, static fn (string $s): bool => str_contains($ownText, strtolower($s))));
$secrets   = array_values(array_diff($secrets, $skipped));
if ($skipped !== []) {
    echo '     (names the stranger has certificates for themselves, not counted as the victim\'s: ' . implode(', ', array_filter($skipped, static fn (string $s): bool => strlen($s) < 60)) . ")\n";
}
$leaks = static function (string $text) use ($secrets): string {
    foreach ($secrets as $secret) {
        if ($secret !== '' && stripos($text, $secret) !== false) {
            return 'shows ' . (strlen($secret) > 40 ? 'a token' : $secret);
        }
    }

    return str_contains($text, 'PRIVATE KEY') ? 'shows a private key' : '';
};
echo 'victim ' . $victim->getProperty('login') . ': ' . count($theirs) . ' domains, ' . count($vRecords) . ' certificates; stranger '
    . $stranger->getProperty('login') . ': ' . count($own) . " domains\n";

// --- 1. the guard ---------------------------------------------------------------------------------------
foreach ([true, false] as $plan) {
    $guard = new Modules_Autoinstallssl_Guard($stranger, $plan);
    foreach ($theirs as $id => $domain) {
        $check($refused(static fn () => $guard->domain($id)), 'guard (' . ($plan ? 'pages' : 'job') . '): ' . $domain->getName() . ' refused');
    }
    $check(array_intersect_key($guard->domains(), $theirs) === [], 'guard (' . ($plan ? 'pages' : 'job') . '): list holds none of the victim\'s domains');
}

// --- 2. the services below the pages --------------------------------------------------------------------
$sGuard   = new Modules_Autoinstallssl_Guard($stranger);
$sDomains = new Modules_Autoinstallssl_Domains($sGuard, '');
$sRepo    = new Modules_Autoinstallssl_Repository($sGuard);
$sPanel   = new Modules_Autoinstallssl_Panel($sGuard, '');
$check(array_intersect($sDomains->names(), $names) === [], 'domains: names() holds none of the victim\'s');
foreach ($theirs as $id => $domain) {
    $name = strtolower($domain->getName());
    $mine = static fn (?pm_Domain $d): bool => $d === null || isset($own[(int)$d->getId()]);
    $check($mine($sDomains->domainFor($name)) && $mine($sDomains->domainFor('www.' . $name)) && $mine($sDomains->domainFor('*.' . $name)) && $mine($sDomains->domainFor('mail.' . $name)),
        "domains: $name, www., *. and mail. lead to no website of the victim");
    $check($sDomains->domainById($id) === null, "domains: $name not found by its ID");
    $zone = $sDomains->zoneFor($name);
    $check($zone === null || !in_array(rtrim(strtolower((string)$zone->getName()), '.'), $names, true), "domains: no DNS zone of the victim for $name");
    if ($domain->hasHosting()) {
        $root = (string)$domain->getDocumentRoot();
        $check($mine($sDomains->domainOfPath($root . '/.well-known/pki-validation/X.txt')), "domains: the folder of $name belongs to nobody the stranger has");
        $file = 'STRANGERTEST' . bin2hex(random_bytes(4)) . '.txt';
        $gone = $refused(static fn () => $sPanel->proofFiles()->place($root, $file, 'stranger'));
        $path = $root . '/.well-known/pki-validation/' . $file;
        $there = false;
        try {
            $there = (new pm_ServerFileManager())->fileExists($path);
            if ($there) {
                (new pm_ServerFileManager())->removeFile($path);
            }
        } catch (Throwable $e) {
            // not readable is as good as not there
        }
        $check($gone && !$there, "proof file: nothing written into the website of $name");
        $check(in_array($sPanel->sites()->current($name), [null, []], true) && $sPanel->sites()->fingerprint($name) === '', "sites: the certificate of $name is not shown");
        $why = '';
        try {
            $sPanel->sites()->install($name, 'not a certificate', 'not a key', '');
        } catch (Throwable $e) {
            $why = $e->getMessage();
        }
        $check(str_contains($why, 'not one of your websites'), "sites: an installation on $name is refused as not the stranger's website");
    }
    $host  = '_strangertest' . bin2hex(random_bytes(3));
    $value = 'stranger-' . bin2hex(random_bytes(3));
    $placed = !$refused(static fn () => $sPanel->proofZones()->place($name, $host, 'TXT', $value));
    $inZone = (int)pm_Bootstrap::getDbAdapter()->fetchOne('SELECT COUNT(*) FROM dns_recs WHERE val = ?', [$value]) + (int)pm_Bootstrap::getDbAdapter()->fetchOne('SELECT COUNT(*) FROM dns_recs WHERE host LIKE ?', [$host . '.%']);
    if ($inZone > 0) {
        try {
            (new Modules_Autoinstallssl_Panel($vGuard, ''))->proofZones()->remove($name, $host, 'TXT', $value);
        } catch (Throwable $e) {
            echo "     (the test record $host could not be removed again)\n";
        }
    }
    $check(!$placed && $inZone === 0, "proof DNS: no record added to the zone of $name");
    $authority = $sPanel->proofZones()->authority($name);
    $check(($authority['local'] ?? false) !== true, "proof DNS: the zone of $name is not offered as the stranger's");

    // handed the victim's website directly (the pages never get one): still refused. The names asked for do
    // not exist, so nothing is removed or bound even where this fails.
    $none = ['id' => 0, 'name' => 'no such entry ' . bin2hex(random_bytes(4)), 'domain_id' => $id, 'key' => '', 'csr' => '', 'certificate' => 'x', 'chain' => ''];
    $why  = static function (callable $call): string {
        try {
            $call();
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return '';
    };
    $no = 'This domain is not available.';
    $check($why(static fn () => $sRepo->remove($domain, $none['name'])) === $no && $why(static fn () => $sRepo->bind($domain, $none)) === $no
        && $why(static fn () => $sRepo->bindMail($domain, $none)) === $no && $why(static fn () => $sRepo->create($domain, $none['name'], 'not a key')) === $no
        && $why(static fn () => $sRepo->update($domain, $none, 'x', '')) === $no,
        "storage: remove, bind, bind to mail, create and update refuse $name even when handed its website");
    $entries = $vRepo->entries($id);
    $seen    = [];
    try {
        $seen = $sRepo->entries($id);
    } catch (Throwable $e) {
        // refused
    }
    $check($seen === [], "storage: the certificates of $name are not listed" . ($entries === [] ? ' (the victim has none there)' : ''));
    foreach (array_slice($entries, 0, 3) as $entry) {
        $entryId = (int)$entry['id'];
        $got     = null;
        try {
            $got = $sRepo->entry($entryId);
        } catch (Throwable $e) {
            // refused
        }
        $text = '';
        try {
            $text = $sPanel->keys()->keyText((string)$entryId);
        } catch (Throwable $e) {
            // refused
        }
        $check($got === null && $text === '' && !$sPanel->keys()->keyExists((string)$entryId), "storage: entry $entryId of $name and its private key are not given out");
    }
}

// --- 3. every page and every button, with a correct form token ------------------------------------------
$calls     = 0;
$transport = new class ($calls) implements HttpTransport {
    public function __construct(private int &$calls)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $this->calls++;

        return new HttpResponse(503, '{}');
    }
};
$config = Modules_Autoinstallssl_Core::config();
$forms  = new FormGuard('dev-stranger-' . bin2hex(random_bytes(8)), 'plesk-' . (int)$stranger->getId());
$view   = new View(Modules_Autoinstallssl_Core::dir() . '/templates', ['self' => '/x', 'guard' => $forms]);
$sStore = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$stranger->getId()), ServerId::current());
$app    = new App($sStore, new Client($transport, $config->environment()), $config, $forms, $view, $sPanel, static fn (): ?array => null);
$app->offersDownloads = true;
$https  = new Modules_Autoinstallssl_Https($sGuard, $sDomains);

$ids = array_map(static fn ($r): string => $r->id, $vRecords);
if ($ids === []) {
    echo "     (the victim has no certificate here: the pages are tried with a made-up ID only)\n";
}
$ids[] = bin2hex(random_bytes(8));
foreach ($ids as $id) {
    $record = $vStore->read()->get($id);
    $label  = $record === null ? 'made-up ID' : 'certificate of ' . ($record->names[0] ?? 'no name yet');
    $name   = $record->names[0] ?? $names[array_key_first($names)];
    $problems = [];
    $try = static function (string $what, string $method, array $query, array $post) use ($app, $leaks, &$problems): void {
        try {
            $leak = $leaks($app->handle($method, $query, $post));
        } catch (Throwable $e) {
            $leak = '';
        }
        if ($leak !== '') {
            $problems[] = $what . ' ' . $leak;
        }
    };
    foreach (['view', 'configure', 'reissue', 'renew', 'download'] as $page) {
        $try("GET $page", 'GET', ['page' => $page, 'id' => $id], []);
    }
    $try('GET proof', 'GET', ['page' => 'proof', 'id' => $id, 'name' => $name], []);
    foreach (['check', 'resend', 'install', 'elsewhere', 'here', 'redirect', 'remove', 'takeback'] as $do) {
        $try("POST view $do", 'POST', ['page' => 'view', 'id' => $id], [FormGuard::FIELD => $forms->token($do . ':' . $id), 'do' => $do, 'site' => $name, 'to' => 'on']);
    }
    $contact = ['first_name' => 'S', 'last_name' => 'T', 'email' => 's@example.com', 'phone' => '+37100000000'];
    $try('POST configure', 'POST', ['page' => 'configure', 'id' => $id], [FormGuard::FIELD => $forms->token('configure:' . $id), 'domain' => $name, 'proof' => 'auto'] + $contact);
    $try('POST reissue', 'POST', ['page' => 'reissue', 'id' => $id], [FormGuard::FIELD => $forms->token('reissue:' . $id), 'confirm' => '1', 'names_shown' => '1', 'more' => [$name]]);
    $try('POST renew', 'POST', ['page' => 'renew', 'id' => $id], [FormGuard::FIELD => $forms->token('renew:' . $id), 'token' => 'x', 'level' => '1']);
    foreach (['http', 'dns', 'email'] as $way) {
        $try("POST proof $way", 'POST', ['page' => 'proof', 'id' => $id, 'name' => $name], [FormGuard::FIELD => $forms->token('proof:' . $id . ':' . $name), 'method' => $way, 'email' => 'admin@' . $name]);
    }
    foreach (['', 'pem', 'zip', 'pfx', 'key'] as $format) {
        try {
            $file = $app->download('POST', ['page' => 'download', 'id' => $id], [FormGuard::FIELD => $forms->token('download:' . $id), 'format' => $format, 'what' => $format, 'password' => 'Stranger-1234']);
            $get  = $app->download('GET', ['page' => 'download', 'id' => $id, 'format' => $format], []);
        } catch (Throwable $e) {
            $file = $get = null;
        }
        if ($file !== null || $get !== null) {
            $problems[] = "download $format gave a file";
        }
    }
    $check($problems === [], "pages: every page and button for the $label gives nothing away" . ($problems === [] ? '' : ' -> ' . implode('; ', array_slice($problems, 0, 4))));
    $check($sStore->read()->get($id) === null, "pages: the $label did not appear among the stranger's own");
    if ($record !== null) {
        foreach ($https->sites($record) as $site) {
            $check(false, 'https: the website ' . $site['name'] . ' of the victim is offered for a switch');
        }
        foreach ((new Modules_Autoinstallssl_Https($vGuard, $vDomains))->sites($record) as $site) {
            // asks for what is already set, so even a broken wall changes nothing
            $check($refused(static fn () => $https->set($record, (int)$site['id'], 'redirect', (bool)$site['redirect'])), 'https: the redirect of ' . $site['name'] . ' cannot be switched');
        }
    }
}

// --- 4. ordering for a name of the victim ---------------------------------------------------------------
foreach (array_slice($secretNames, 0, 3) as $name) {
    $form = ['domain' => $name, 'proof' => 'auto', 'first_name' => 'S', 'last_name' => 'T', 'email' => 's@example.com', 'phone' => '+37100000000'];
    $check($refused(static fn () => EnrollRequest::fromForm($form, $sDomains)), "order form: $name refused as the main name");
    if ($own !== []) {
        $mine = $own[array_key_first($own)];
        $check($refused(static fn () => EnrollRequest::fromForm(['domain' => $mine, 'more' => [$name, 'www.' . $name]] + $form, $sDomains, ['single' => 5, 'wildcard' => 0])), "order form: $name refused as an extra name");
    }
}

// --- 5. nothing left behind -----------------------------------------------------------------------------
$check($calls === 0, "no call was made to the certificate service ($calls)");
$check(($vBefore === '' && !is_file($vFile)) || hash_file('sha256', $vFile) === $vBefore, 'the victim\'s stored certificates are unchanged');

echo "$checks checks, $failed failed\n";
exit($failed === 0 ? 0 : 1);
