<?php

declare(strict_types=1);

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\InstallException;
use SslPlugin\Order\Installer;
use SslPlugin\Order\RedeemException;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\StoreData;

/**
 * Moves the orders of the earlier version, AutoInstall SSL 3.x, over to this one.
 *
 * 3.x keeps one row per order in Plesk's own database (tss_autoinstall_subscription) with the order's token,
 * and installs its certificates into Plesk's certificate storage, private key included. 3.x has the same
 * extension ID, so this version is installed in its place: the 3.x code is gone, its rows and certificates stay.
 * The background job moves the orders by itself (Modules_Autoinstallssl_Takeover::moveEarlier); the administrator
 * page "Move from 3.x" shows them and moves what was refused before. An order is moved one at a time:
 *
 *  1. the row's token is checked with the certificate service (it must be that very order, with a certificate),
 *  2. the token goes onto the list of the customer who owns the domain now,
 *  3. the certificate that is installed stays: its private key is found in Plesk's storage, nothing is reissued.
 *     An order whose certificate the website does not use now (an older order of the same domain, or a website
 *     that got another certificate since) is not moved: it would put itself back over what is there,
 *  4. the 3.x row is switched off (the state 3.x itself uses for "replaced"), so its tasks leave the order alone.
 *
 * When step 3 does not work out nothing is kept here and the 3.x row stays as it was. The customer is never
 * asked for a token. A token is never shown or logged.
 *
 * Rows 3.x keeps without a token (found by its sync script and never given one) are moved too: the token is
 * read from the order itself, by the order number, with the reseller API credentials. It then passes the same
 * checks as a saved one and is stored only on the customer's list.
 */
final class Modules_Autoinstallssl_Migration
{
    public const TABLE = 'tss_autoinstall_subscription';
    public const OLD   = 'autoinstallssl';
    /** what 3.x shows as the reason of a switched-off row; also how a moved row is recognised */
    public const MARK  = 'Moved to AutoInstall SSL 4';
    /** the mark development builds up to 0.36 wrote */
    private const MARK_BEFORE = 'Moved to SSL Automation';
    /** orders moved by one press of "Move all": each takes a few seconds */
    public const BATCH = 15;

    /** Is there anything of 3.x on this server at all */
    public static function available(): bool
    {
        try {
            return pm_Bootstrap::getDbAdapter()->fetchOne('SHOW TABLES LIKE ' . pm_Bootstrap::getDbAdapter()->quote(self::TABLE)) !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The environment 3.x works in, as this extension names it; '' when it cannot be read */
    public static function oldEnvironment(): string
    {
        $mode = self::oldSetting('autoInstallSSLApiMode');

        return $mode === null ? '' : (strtoupper($mode) === 'TEST' ? Environment::SANDBOX : Environment::PRODUCTION);
    }

    /**
     * Takes the reseller API credentials over from 3.7.x, which keeps a Partner Code and an API key per mode in its
     * settings. Only for a mode that has no pair here yet: a pair saved in this extension is never replaced.
     * The key is never shown or logged.
     *
     * @return list<string> the environments a pair was taken over for
     */
    public static function takeCredentials(string $file): array
    {
        $now   = Credentials::load($file);
        $next  = $now;
        $taken = [];
        foreach (['LIVE' => Environment::PRODUCTION, 'TEST' => Environment::SANDBOX] as $old => $mode) {
            if ($now->pair($mode) !== null) {
                continue;
            }
            $code = trim((string)self::oldSetting('aisPartnerCode_' . $old));
            $key  = (string)self::oldSetting('aisAuthToken_' . $old);
            if (str_starts_with($key, 'enc:')) {
                try {
                    $key = class_exists('pm_Crypt') ? (string)pm_Crypt::decrypt(substr($key, 4)) : '';
                } catch (Throwable $e) {
                    $key = '';
                }
            }
            $key = trim($key);
            if ($code === '' || !Credentials::valid($code, $key)) {
                continue;
            }
            $next    = $next->with($mode, ['code' => $code, 'key' => $key]);
            $taken[] = $mode;
        }
        if ($taken === [] || !$next->save($file)) {
            return [];
        }
        Modules_Autoinstallssl_Log::add('run', 'Reseller API credentials taken over from 3.x: ' . implode(', ', array_map(static fn (string $m): string => $m === Environment::SANDBOX ? 'test' : 'live', $taken)));

        return $taken;
    }

    /** One setting of 3.x, read from Plesk's own table; null when it has none */
    private static function oldSetting(string $name): ?string
    {
        try {
            $value = pm_Bootstrap::getDbAdapter()->fetchOne(
                'SELECT ms.value FROM ModuleSettings ms JOIN Modules m ON m.id = ms.module_id WHERE m.name = ? AND ms.name = ?',
                [self::OLD, $name]
            );
        } catch (Throwable $e) {
            return null;
        }

        return $value === false || $value === null ? null : (string)$value;
    }

    /**
     * Every 3.x order with what would happen to it. No call leaves the server for this.
     *
     * @return array<int,array{id:int,order:string,domain:string,plan:string,owner:string,owner_id:int,expires:string,note:string,waits:bool}>
     *         plan: ready | moved | replaced | ended | no_token | bad_token | gone
     */
    public static function rows(): array
    {
        if (!self::available()) {
            return [];
        }
        $out   = [];
        $today = gmdate('Y-m-d');
        foreach (pm_Bootstrap::getDbAdapter()->fetchAll('SELECT * FROM ' . self::TABLE . ' ORDER BY domain_name ASC, store_order_id ASC') as $row) {
            $domain = self::plainName((string)$row['domain_name']);
            $owner  = self::ownerOf($domain);
            $note   = '';
            if ((string)$row['status'] === '2') {
                $plan = (str_starts_with((string)$row['reissue_error_message'], self::MARK) || str_starts_with((string)$row['reissue_error_message'], self::MARK_BEFORE)) ? 'moved' : 'replaced';
            } elseif (!empty($row['order_expiry_date']) && (string)$row['order_expiry_date'] < $today) {
                $plan = 'ended';
            } elseif ($owner === null) {
                $plan = 'gone';
            } elseif (self::token((string)$row['token']) !== null) {
                $plan = 'ready';
            } elseif (self::orderNumber((string)$row['store_order_id']) !== '') {
                $plan = 'ready';
                $note = 'Will be moved: the earlier version has no usable token for this order, so it is read from the order with your API credentials. The installed certificate stays.';
            } else {
                $plan = trim((string)$row['token']) === '' ? 'no_token' : 'bad_token';
            }
            $out[] = [
                'id'       => (int)$row['id'],
                'order'    => (string)$row['store_order_id'],
                'domain'   => (string)$row['domain_name'],
                'plan'     => $plan,
                'owner'    => $owner === null ? '' : self::clientName($owner),
                'owner_id' => $owner === null ? 0 : (int)$owner->getId(),
                'expires'  => (string)($row['cert_expiry_date'] ?? ''),
                'note'     => $note,
                // 3.x asked for a replacement of this order and was waiting to install it (its install task is gone now)
                'waits'    => (string)$row['status'] === '1',
            ];
        }

        return $out;
    }

    /**
     * Moves one order.
     *
     * @return array{ok:bool,message:string}
     */
    public static function move(int $rowId): array
    {
        // One move at a time on the server: the button on the page, the command and the regular run all come
        // here. Without it two of them could take the same order (it is marked as moved only at the end) and
        // one could overwrite the other's entry in the results file.
        $lock = @fopen(rtrim(pm_Context::getVarDir(), '/\\') . '/migration.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return ['ok' => false, 'message' => 'Another move is going on right now. Try again in a minute.'];
        }
        try {
            return self::moveLocked($rowId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The move itself, with the lock held: the order's row is read here, so a row another move has just
     * finished is seen as moved.
     *
     * @return array{ok:bool,message:string}
     */
    private static function moveLocked(int $rowId): array
    {
        $db  = pm_Bootstrap::getDbAdapter();
        $row = null;
        foreach (self::rows() as $candidate) {
            if ($candidate['id'] === $rowId) {
                $row = $candidate;
            }
        }
        if ($row === null) {
            return self::done($rowId, '', false, 'This order is no longer in the list of the earlier version 3.x.');
        }
        if ($row['plan'] !== 'ready') {
            return self::done($rowId, $row['domain'], false, self::why($row['plan']));
        }
        $config = Modules_Autoinstallssl_Core::config();
        $old    = self::oldEnvironment();
        if ($old !== '' && $old !== $config->environment()->mode()) {
            return self::done($rowId, $row['domain'], false, $old === Environment::SANDBOX
                ? 'The earlier version works in test mode and this one does not. Switch Test mode on in Settings first.'
                : 'The earlier version works with real certificates and this one is in Test mode. Switch Test mode off in Settings first.');
        }
        $raw    = (string)$db->fetchOne('SELECT token FROM ' . self::TABLE . ' WHERE id = ?', [$rowId]);
        $token  = self::token($raw) ?? self::fetchToken($row['order'], $config->environment());
        if (!$token instanceof Token) {
            return self::done($rowId, $row['domain'], false, $token . ' Nothing was changed.');
        }
        $client = pm_Client::getByClientId($row['owner_id']);
        $store  = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current());
        $log    = new \SslPlugin\Support\ActivityLog($store->directory());
        $api    = new Client(new CurlTransport(), $config->environment(), $log->gateway(...), Modules_Autoinstallssl_Core::broker((int)$client->getId()));
        $added  = false;
        $id     = '';

        try {
            $snapshot = Snapshot::fromGateway($api->details($token));
            if ($snapshot->orderRef !== '' && $row['order'] !== '' && $snapshot->orderRef !== $row['order']) {
                return self::done($rowId, $row['domain'], false, 'The saved token belongs to another order (' . $snapshot->orderRef . '). Nothing was changed.');
            }
            if ($snapshot->stage === Snapshot::STAGE_ENDED) {
                return self::done($rowId, $row['domain'], false, 'The certificate service says this order was cancelled or has ended. Nothing was changed.');
            }
            if ($snapshot->stage !== Snapshot::STAGE_ISSUED) {
                return self::done($rowId, $row['domain'], false, $row['waits']
                    ? 'The earlier version asked for a new certificate of this order and it is not issued yet. It is looked at again every hour and installed when it is ready.'
                    : 'This order is waiting for its certificate. It is tried again once a day; the customer can also add its token on the AutoInstall SSL page.');
            }
            $guard = new Modules_Autoinstallssl_Guard($client, false);
            $panel = new Modules_Autoinstallssl_Panel($guard, (string)$client->getProperty('email'));
            $issued = CertBundle::publicFiles((array)($api->files($token)['files'] ?? []));
            $print  = $issued->fingerprint;
            // 3.x was waiting to install a replacement it had asked for: the website still shows the certificate
            // before it, and installing the new one is what 3.x would have done next
            $onSite = $print !== '' && $panel->sites()->fingerprint(self::plainName($row['domain'])) === $print;
            if ($print === '' || (!$row['waits'] && !$onSite)) {
                return self::done($rowId, $row['domain'], false, 'The website does not use the current certificate of this order (it uses another one, or none). '
                    . 'Nothing was changed. If this order should protect the website, the customer adds its token on the AutoInstall SSL page.');
            }
            if ($row['waits']) {
                self::keyFromOld($panel, new Modules_Autoinstallssl_Repository($guard), self::plainName($row['domain']), $row['order'], $issued->certificate);
            }
            $had    = $store->read()->findByFingerprint($token->fingerprint());
            $record = (new Redeemer($api, $config->environment(), $store))->redeem($token->value())['record'];
            $added  = $had === null;
            $id     = $record->id;
            if ($record->installed === null || Installer::due($record)) {
                $sites = (new Installer($api, $store, $panel->keys(), $panel->domains(), $panel->sites()))->install($id)['sites'];
                if ($sites === [] || array_filter($sites, static fn (string $why): bool => $why === '') === []) {
                    throw new InstallException('The certificate does not fit a website of ' . self::clientName($client) . ' on this server.');
                }
            }
            self::adopt($store, $id, new Modules_Autoinstallssl_Repository($guard), self::plainName($row['domain']), $row['order']);
        } catch (\Throwable $e) {
            // any failure, also one nobody expected (no answer from the service, Plesk refusing, the database):
            // nothing half-moved, the order stays as 3.x left it and counts as tried
            if ($added && $id !== '') {
                try {
                    $store->update(static fn (StoreData $data) => $data->remove($id));
                } catch (\Throwable $ignored) {
                    // the list cannot be written now: the next try finds the order there and goes on from it
                }
            }
            Modules_Autoinstallssl_Core::collectLog((int)$client->getId(), $log);
            $known = $e instanceof InstallException || $e instanceof GatewayException || $e instanceof InvalidTokenException || $e instanceof RedeemException;
            if (!$known) {
                pm_Log::err('autoinstallssl: move from 3.x, row ' . $rowId . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            }

            $why = $known ? $e->getMessage() : 'The move stopped unexpectedly (' . get_class($e) . '); the detail is in Plesk\'s log.';

            // the install's own refusal already ends with "Nothing was changed on your website."
            return self::done($rowId, $row['domain'], false, str_contains($why, 'Nothing was changed') ? $why : $why . ' Nothing was changed.');
        }

        $db->update(
            self::TABLE,
            ['is_active' => 0, 'status' => 2, 'reissue_error_message' => self::MARK . ' on ' . gmdate('Y-m-d')],
            $db->quoteInto('id = ?', $rowId)
        );
        self::dropOldKey(self::plainName($row['domain']), $row['order']);
        $log->note('info', 'Order ' . $row['order'] . ' (' . $row['domain'] . ') was moved here from the earlier version');
        Modules_Autoinstallssl_Core::collectLog((int)$client->getId(), $log);
        Modules_Autoinstallssl_Log::add('run', 'Moved from 3.x: ' . $row['domain'] . ', order ' . $row['order'] . ', to ' . self::clientName($client));
        // the overview learns about the new certificate at once
        Modules_Autoinstallssl_Job::runOne(Modules_Autoinstallssl_Core::ownerKey((int)$client->getId()));

        return self::done($rowId, $row['domain'], true, 'Moved to ' . self::clientName($client) . ($onSite
            ? '. The installed certificate was kept.'
            : '. The new certificate the earlier version was waiting for was installed.'));
    }

    /**
     * move() for a batch: a failure before anything was changed (the customer's folder, the database) is noted as
     * a refusal of this one order, so it goes to the end of the queue and the others still move.
     *
     * @return array{ok:bool,message:string}
     */
    public static function safeMove(int $rowId): array
    {
        try {
            return self::move($rowId);
        } catch (\Throwable $e) {
            pm_Log::err('autoinstallssl: move from 3.x, row ' . $rowId . ': ' . get_class($e) . ': ' . $e->getMessage());

            return self::done($rowId, '', false, 'The move stopped unexpectedly (' . get_class($e) . '); the detail is in Plesk\'s log. Nothing was changed.');
        }
    }

    /**
     * Moves every order that is ready, at most BATCH at a time.
     *
     * @return array{moved:int,failed:int,left:int}
     */
    public static function moveAll(int $limit = self::BATCH): array
    {
        $rows  = self::rows();
        $ready = array_values(array_filter($rows, static fn (array $r): bool => $r['plan'] === 'ready'));
        $moved = 0;
        $fail  = 0;
        $tried = [];
        foreach (self::results() as $id => $result) {
            if (!$result['ok']) {
                $tried[$id] = true; // tried before and refused: last in the queue
            }
        }
        usort($ready, static fn (array $a, array $b): int => (int)isset($tried[$a['id']]) <=> (int)isset($tried[$b['id']]));
        foreach (array_slice($ready, 0, max(1, $limit)) as $row) {
            self::safeMove($row['id'])['ok'] ? $moved++ : $fail++;
        }

        return ['moved' => $moved, 'failed' => $fail, 'left' => max(0, count($ready) - $moved - $fail)];
    }

    /** @return array<int,array{at:int,ok:bool,message:string,domain:string}> what the last try said, by row */
    public static function results(): array
    {
        $data = json_decode((string)@file_get_contents(self::file()), true);
        $out  = [];
        foreach (is_array($data) ? $data : [] as $id => $entry) {
            if (is_array($entry)) {
                $out[(int)$id] = ['at' => (int)($entry['at'] ?? 0), 'ok' => (bool)($entry['ok'] ?? false), 'message' => (string)($entry['message'] ?? ''), 'domain' => (string)($entry['domain'] ?? '')];
            }
        }

        return $out;
    }

    public static function why(string $plan): string
    {
        return match ($plan) {
            'ready'     => 'Will be moved: the token goes to the domain\'s owner, the installed certificate stays.',
            'moved'     => 'Moved.',
            'replaced'  => 'Replaced by a newer order in the earlier version; nothing to move.',
            'ended'     => 'The order has ended; nothing to move.',
            'no_token'  => 'The earlier version has neither a token nor an order number for this order. The customer adds the token on the AutoInstall SSL page.',
            'bad_token' => 'The saved token cannot be read. The customer adds the token on the AutoInstall SSL page.',
            'gone'      => 'The domain is not on this server any more; skipped.',
            default     => '',
        };
    }

    /**
     * A 3.x token as this extension takes it: 3.x keeps the seller's 40-character token, here its unpadded
     * base64 form is used (what the customer gets today).
     */
    public static function token(string $saved): ?Token
    {
        $saved = trim($saved);
        foreach ([$saved, rtrim(base64_encode($saved), '=')] as $candidate) {
            try {
                $token = Token::parse($candidate);
                if ($token->vendor() === Token::VENDOR_TSS) {
                    return $token;
                }
            } catch (InvalidTokenException $e) {
                // try the other form
            }
        }

        return null;
    }

    /**
     * The storage entry 3.x made for this order ("<domain>-<order>" or "<domain>-<order>.<n>") becomes one of this
     * extension's own: once a later certificate has replaced it, the regular cleanup removes it, as 3.x did.
     * An entry with any other name was made by somebody else and is never removed from here.
     */
    private static function adopt(AccountStore $store, string $id, Modules_Autoinstallssl_Repository $repository, string $domain, string $order): void
    {
        try {
            $keyId = (string)($store->read()->get($id)?->keyId ?? '');
            $entry = ctype_digit($keyId) ? $repository->entry((int)$keyId) : null;
            if ($entry === null || $order === '' || preg_match('/^(www\.|\*\.)?' . preg_quote($domain, '/') . '-' . preg_quote($order, '/') . '(\.\d+)?$/i', $entry['name']) !== 1) {
                return;
            }
            $store->update(static function (StoreData $data) use ($id, $keyId): void {
                $record = $data->get($id);
                if ($record !== null) {
                    $record->ownsKey($keyId);
                    $data->put($record);
                }
            });
        } catch (Throwable $e) {
            // the order is moved all the same; the old entry just stays in Plesk
        }
    }

    /**
     * 3.x keeps a copy of every order's private key in a table of its own (ssl_auto, name <domain>-<order>). Once the
     * order is moved the key lives in Plesk's storage with its certificate, and 3.x no longer touches the order, so
     * the copy is removed. Only that one entry; a server without the table is fine.
     */
    /**
     * A replacement 3.x was waiting for can have a private key 3.x kept only in its own table (a renewal it linked
     * to the order before). When Plesk's storage has no key for the new certificate and that copy fits it, the copy
     * goes into Plesk's storage under the name 3.x gave its entries, so the certificate can be installed.
     */
    private static function keyFromOld(Modules_Autoinstallssl_Panel $panel, Modules_Autoinstallssl_Repository $repository, string $domain, string $order, string $certificate): void
    {
        try {
            if ($certificate === '' || self::orderNumber($order) === '' || $panel->keys()->findKeyFor([$certificate]) !== null) {
                return;
            }
            $base   = $domain . '-' . self::orderNumber($order);
            $kept   = pm_Bootstrap::getDbAdapter()->fetchRow('SELECT csr, pvt_key FROM ssl_auto WHERE name = ?', [$base]);
            $key    = is_array($kept) ? trim((string)($kept['pvt_key'] ?? '')) : '';
            $public = @openssl_pkey_get_public($certificate);
            $detail = $public === false ? false : openssl_pkey_get_details($public);
            if ($key === '' || !is_array($detail) || Modules_Autoinstallssl_Keys::publicPart($key) !== (string)($detail['key'] ?? '')) {
                return;
            }
            $site  = pm_Domain::getByName($domain);
            $taken = array_column($repository->entries((int)$site->getId()), 'name');
            $name  = $base;
            for ($n = 1; in_array($name, $taken, true) && $n < 50; $n++) {
                $name = $base . '.' . $n;
            }
            $csr = trim((string)($kept['csr'] ?? ''));
            $repository->create($site, $name, $key . "\n", $csr !== '' ? $csr . "\n" : \SslPlugin\Panel\LocalCsr::build($key, $domain));
        } catch (Throwable $e) {
            // without the key the move is refused below and the order stays as 3.x left it
            pm_Log::warn('autoinstallssl: the key the earlier version kept for ' . $domain . ' could not be put into Plesk: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    private static function dropOldKey(string $domain, string $order): void
    {
        if ($domain === '' || self::orderNumber($order) === '') {
            return;
        }
        try {
            $db = pm_Bootstrap::getDbAdapter();
            $db->delete('ssl_auto', $db->quoteInto('name = ?', $domain . '-' . self::orderNumber($order)));
        } catch (Throwable $e) {
            // no such table (3.x older than its key table, or removed): nothing to clean
        }
    }

    /** The order number of a row as the certificate service takes it, '' when it is not one */
    private static function orderNumber(string $order): string
    {
        $order = trim($order);

        return preg_match('/^[1-9][0-9]{0,14}$/', $order) === 1 ? $order : '';
    }

    /**
     * The token of an order 3.x has no usable token for, read from the order by its number with the reseller API
     * credentials (the same call that confirms a customer's token). Only an order of this reseller account answers.
     *
     * @return Token|string the token, or why it could not be read
     */
    private static function fetchToken(string $order, Environment $environment): Token|string
    {
        $order = self::orderNumber($order);
        if ($order === '') {
            return 'The earlier version has neither a token nor an order number for this order. The customer adds the token on the AutoInstall SSL page.';
        }
        $header = Credentials::load(Modules_Autoinstallssl_Core::credentialsFile())->header($environment->mode());
        if ($header === null) {
            return 'The earlier version has no token for this order, and no reseller API credentials are saved to read it with. Save them in Settings first.';
        }
        try {
            $answer = (new CurlTransport())->send(
                'GET',
                $environment->baseFor(Token::VENDOR_TSS) . '/certificates/tls/' . $order,
                ['Accept: application/json', 'Authorization: ' . $header, 'User-Agent: autoinstallssl-plesk/' . Modules_Autoinstallssl_Core::version()],
                null,
                Client::READ_TIMEOUT
            );
        } catch (TransportException $e) {
            return 'The certificate service did not answer when the token of this order was read. Please try again later.';
        }
        if ($answer->status === 401) {
            return 'The saved reseller API credentials were not accepted. Check them in Settings.';
        }
        $data = $answer->status === 200 ? json_decode($answer->body, true) : null;
        $item = is_array($data) && is_array($data['items'][0] ?? null) ? $data['items'][0] : [];
        $token = (string)($item['id'] ?? '') === $order ? self::token((string)($item['token'] ?? '')) : null;

        return $token ?? 'Order ' . $order . ' could not be read with your reseller API credentials (it may belong to another reseller account). The customer adds the token on the AutoInstall SSL page.';
    }

    private static function plainName(string $name): string
    {
        return strtolower((string)preg_replace('/^(www\.|\*\.)/i', '', trim($name)));
    }

    private static function ownerOf(string $domain): ?pm_Client
    {
        if ($domain === '') {
            return null;
        }
        try {
            return pm_Domain::getByName($domain)->getClient();
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function clientName(pm_Client $client): string
    {
        return Modules_Autoinstallssl_Job::ownerName(Modules_Autoinstallssl_Core::ownerKey((int)$client->getId()));
    }

    private static function file(): string
    {
        return rtrim(pm_Context::getVarDir(), '/\\') . '/migration.json';
    }

    /** @return array{ok:bool,message:string} */
    private static function done(int $rowId, string $domain, bool $ok, string $message): array
    {
        $all         = self::results();
        $all[$rowId] = ['at' => time(), 'ok' => $ok, 'message' => $message, 'domain' => $domain];
        $temp        = self::file() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, (string)json_encode($all, JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @chmod($temp, 0600);
            if (!@rename($temp, self::file())) {
                @unlink($temp);
            }
        }

        return ['ok' => $ok, 'message' => $message];
    }
}
