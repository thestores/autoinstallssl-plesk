<?php

declare(strict_types=1);

use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;

/**
 * What the extension gives to a Plesk backup and takes back from it (hooks/Backup/*).
 *
 * A customer's certificate list travels as text inside the backup itself: with a customer's backup the whole
 * list, with a subscription's backup the orders that cover names of that subscription. Private keys are not
 * part of it: they are in Plesk's own certificate storage, which Plesk backs up with the website.
 *
 * Plesk runs both as root, the lists belong to Plesk's own user: a backup only reads the list, a restore puts
 * what it got aside (queue()) and the extension's regular run brings it in (takeQueued()).
 *
 * Taking back never overwrites: an order the customer's list already has (same entry, or same token) stays as
 * it is, so an old backup cannot wind an order back. A list that comes to a customer who has none keeps the
 * mark of the server it was written on; on another server everything automatic then waits until the customer
 * confirms that this server looks after the certificates now (the old server may still be running). Orders
 * added to an existing list are looked at again first: is the key here, does the website serve the
 * certificate.
 */
final class Modules_Autoinstallssl_Backup
{
    public const FORMAT = 1;
    /** more than this is not taken from a backup (a list is a few kilobytes per order) */
    private const MAX_BYTES = 8388608;
    private const QUEUE = 'restore';

    /**
     * @param string[]|null $names only orders covering one of these names or a name below them; null = all
     * @return string '' when there is nothing to keep
     */
    public static function pack(int $clientId, ?array $names = null): string
    {
        Modules_Autoinstallssl_Core::boot();
        // Plesk runs a backup as root and the list belongs to Plesk's own user: it is read as it is, never opened
        // for writing here
        $file = rtrim(pm_Context::getVarDir(), '/\\') . '/owners/' . $clientId . '/' . AccountStore::DIR_NAME . '/store.json';
        if (!is_file($file) || is_link($file) || filesize($file) > self::MAX_BYTES) {
            return '';
        }
        $json = json_decode((string)file_get_contents($file), true);
        if (!is_array($json)) {
            return '';
        }
        $data = StoreData::fromArray($json);
        $rows = [];
        foreach ($data->all() as $record) {
            if ($names === null || self::covers($record, $names)) {
                $rows[] = $record->toArray();
            }
        }
        if ($rows === []) {
            return '';
        }
        $mail = $data->toArray()['alert_mail'] ?? null;

        return (string)json_encode(['format' => self::FORMAT, 'server_id' => $data->serverId, 'whole' => $names === null,
            'certificates' => $rows, 'keys' => self::keyNames($rows)] + (is_array($mail) && $names === null ? ['alert_mail' => $mail] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * What a restore hands over is put aside first: Plesk runs a restore as root, and the lists are written by
     * Plesk's own user only. The regular run (and the customer's next page) takes it from there.
     */
    public static function queue(int $clientId, string $config): void
    {
        if ($config === '' || strlen($config) > self::MAX_BYTES || $clientId <= 0) {
            return;
        }
        $var = rtrim(pm_Context::getVarDir(), '/\\');
        $dir = $var . '/' . self::QUEUE;
        $old = umask(0077);
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
                return;
            }
            $file = $dir . '/' . $clientId . '-' . bin2hex(random_bytes(6)) . '.json';
            if (@file_put_contents($file . '.tmp', $config, LOCK_EX) === false || !@rename($file . '.tmp', $file)) {
                @unlink($file . '.tmp');

                return;
            }
            // made by root: handed to the owner of the extension's folder, who alone reads it
            if (function_exists('posix_geteuid') && posix_geteuid() === 0 && ($owner = @fileowner($var)) !== false && $owner !== 0) {
                @chown($dir, $owner);
                @chown($file, $owner);
            }
        } finally {
            umask($old);
        }
        Modules_Autoinstallssl_Job::changed();
    }

    /**
     * Brings in what restores put aside: all of it, or one customer's. Never as root.
     *
     * @return int files taken
     */
    public static function takeQueued(?int $onlyClient = null): int
    {
        $dir = rtrim(pm_Context::getVarDir(), '/\\') . '/' . self::QUEUE;
        if (!is_dir($dir) || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            return 0;
        }
        $taken = 0;
        foreach ((array)scandir($dir) as $name) {
            if (!is_string($name) || preg_match('/^([1-9][0-9]{0,9})-[0-9a-f]{12}\.json$/D', $name, $m) !== 1 || ($onlyClient !== null && (int)$m[1] !== $onlyClient)) {
                continue;
            }
            $file = $dir . '/' . $name;
            // two runs never take the same file: whoever renames it has it
            $mine = $file . '.' . getmypid();
            if (is_link($file) || !@rename($file, $mine)) {
                continue;
            }
            try {
                $client = pm_Client::getByClientId((int)$m[1]);
                $result = self::unpack($client, (string)@file_get_contents($mine));
                self::note('customer ' . Modules_Autoinstallssl_Core::ownerKey((int)$m[1]), $result);
                $taken++;
            } catch (\Throwable $e) {
                // the customer is not there (any more), or the list cannot be written now: nothing is brought in
                self::note('customer ' . Modules_Autoinstallssl_Core::ownerKey((int)$m[1]) . ' failed', ['added' => 0, 'kept' => 0]);
            }
            @unlink($mine);
        }

        return $taken;
    }

    /**
     * @return array{added:int,kept:int} orders brought into the customer's list, orders it already had
     */
    public static function unpack(pm_Client $client, string $config): array
    {
        $result = ['added' => 0, 'kept' => 0];
        $pack   = $config === '' || strlen($config) > self::MAX_BYTES ? null : json_decode($config, true);
        if (!is_array($pack) || ($pack['format'] ?? 0) !== self::FORMAT || !is_array($pack['certificates'] ?? null)) {
            return $result;
        }
        Modules_Autoinstallssl_Core::boot();
        $records = [];
        foreach ($pack['certificates'] as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && preg_match('/^[0-9a-f]{16}$/D', $row['id']) && is_string($row['token'] ?? null) && $row['token'] !== '') {
                $records[] = Record::fromArray($row);
            }
        }
        if ($records === []) {
            return $result;
        }
        $moved  = self::movedKeys((int)$client->getId(), is_array($pack['keys'] ?? null) ? $pack['keys'] : []);
        $from   = is_string($pack['server_id'] ?? null) ? $pack['server_id'] : '';
        $folder = Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId());
        $store  = new AccountStore($folder, ServerId::current());
        $fresh  = false;

        $store->update(static function (StoreData $data) use ($records, $pack, &$fresh, $moved, &$result): void {
            // asked under the list's lock: a page adding a token at the same moment is not missed
            $fresh = $data->all() === [];
            foreach ($records as $record) {
                if ($data->get($record->id) !== null || $data->findByFingerprint($record->tokenFingerprint()) !== null) {
                    $result['kept']++;
                    continue;
                }
                // nothing that was running when the backup was made is running now
                $record->operation = null;
                self::renumber($record, $moved);
                if (!$fresh && $record->stage === 'issued') {
                    $record->unseenSince = time();
                }
                $data->put($record);
                $result['added']++;
            }
            $mail = $pack['alert_mail'] ?? null;
            if ($fresh && is_array($mail)) {
                $data->mailsOff = ($mail['off'] ?? false) === true;
                $data->mailTo   = is_string($mail['to'] ?? null) && filter_var($mail['to'], FILTER_VALIDATE_EMAIL) !== false ? $mail['to'] : '';
            }
        });
        if ($fresh && $result['added'] > 0 && $from !== '' && !hash_equals($from, ServerId::current())) {
            self::markServer($store, $from);
        }
        if ($result['added'] > 0) {
            Modules_Autoinstallssl_Job::changed();
        }

        return $result;
    }

    /**
     * The list keeps the mark of the server it came from. AccountStore itself only ever writes its own server's
     * mark (that is the point of it), so this one line is changed in the saved file, under the store's own lock.
     */
    private static function markServer(AccountStore $store, string $serverId): void
    {
        $file = $store->directory() . '/store.json';
        $lock = @fopen($store->directory() . '/store.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return;
        }
        try {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data) && isset($data['certificates'])) {
                $data['server_id'] = $serverId;
                $temp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
                $old  = umask(0077);
                if (@file_put_contents($temp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false || !@rename($temp, $file)) {
                    @unlink($temp);
                }
                umask($old);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The orders name their private keys by the number Plesk's certificate storage gave them. A restored website
     * gets its storage entries back under new numbers, so the backup also says what each entry is called (the
     * extension gives every entry a name of its own, with date, time and a random end).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,string> storage number => entry name
     */
    private static function keyNames(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach (array_merge([$row['key_id'] ?? '', $row['installed']['key_id'] ?? ''], (array)($row['own_key_ids'] ?? [])) as $id) {
                if (is_scalar($id) && ctype_digit((string)$id)) {
                    $ids[(int)$id] = true;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach (pm_Bootstrap::getDbAdapter()->fetchAll('SELECT id, name FROM certificates WHERE id IN (' . implode(',', array_keys($ids)) . ')') as $row) {
            $names[(string)(int)$row['id']] = (string)$row['name'];
        }

        return $names;
    }

    /**
     * @param array<mixed,mixed> $names what keyNames() wrote into the backup
     * @return array<string,string> old storage number => the number the same entry has now, where it changed
     */
    private static function movedKeys(int $clientId, array $names): array
    {
        if ($names === []) {
            return [];
        }
        $now = [];
        $rows = pm_Bootstrap::getDbAdapter()->fetchAll(
            'SELECT c.id, c.name FROM certificates c JOIN Repository r ON r.component_id = c.id JOIN domains d ON d.cert_rep_id = r.rep_id WHERE d.cl_id = ' . $clientId
        );
        foreach ($rows as $row) {
            // a name that is there twice says nothing
            $now[(string)$row['name']] = isset($now[(string)$row['name']]) ? 0 : (int)$row['id'];
        }
        $moved = [];
        foreach ($names as $old => $name) {
            $new = is_string($name) ? ($now[$name] ?? 0) : 0;
            if ($new > 0 && ctype_digit((string)$old) && (string)$new !== (string)$old) {
                $moved[(string)$old] = (string)$new;
            }
        }

        return $moved;
    }

    /** @param array<string,string> $moved */
    private static function renumber(Record $record, array $moved): void
    {
        if ($moved === []) {
            return;
        }
        $record->keyId     = $moved[$record->keyId] ?? $record->keyId;
        $record->ownKeyIds = array_values(array_unique(array_map(static fn (string $id): string => $moved[$id] ?? $id, $record->ownKeyIds)));
        if (is_array($record->installed) && isset($record->installed['key_id'])) {
            $record->installed['key_id'] = $moved[(string)$record->installed['key_id']] ?? $record->installed['key_id'];
        }
    }

    /** @param string[] $names */
    private static function covers(Record $record, array $names): bool
    {
        foreach (array_merge($record->names, (array)($record->installed['sites'] ?? [])) as $own) {
            $own = strtolower(ltrim((string)$own, '*.'));
            foreach ($names as $name) {
                $name = strtolower($name);
                if ($name !== '' && ($own === $name || str_ends_with($own, '.' . $name))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** One line in the extension's job log, so a hosting provider can see what a restore brought. */
    public static function note(string $what, array $result): void
    {
        @file_put_contents(rtrim(pm_Context::getVarDir(), '/\\') . '/job.log', gmdate('Y-m-d H:i:s') . ' restore ' . $what . ': ' . $result['added'] . ' orders brought back, ' . $result['kept'] . " already here\n", FILE_APPEND | LOCK_EX);
    }
}
