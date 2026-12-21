<?php

declare(strict_types=1);

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Panel\WebLook;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Worker\AccountJob;
use SslPlugin\Worker\Index;

/**
 * The unattended run: moves every certificate on this server one step on without anyone opening a page
 * (validation, install, replacement before the end). What happens to a certificate is decided in the shared
 * SslPlugin\Worker\AccountJob, the same code the cPanel plugin runs; this class only goes from one Plesk user
 * to the next and gives each run a panel that is limited to that user.
 *
 * Plesk runs the task as its own user for everybody, so the limit is the guard: each owner's run gets a guard
 * built for that owner and nothing else. The plan permission is not asked here: it decides who may use the
 * pages, and a certificate that is already there is kept alive either way.
 */
final class Modules_Autoinstallssl_Job
{
    /** a run stops starting new owners after this many seconds; those left go first on the next run */
    public const BUDGET = 420;

    private const MARK = 'job.ran';

    /** left by the event listener: Plesk reported a change to a domain or a customer */
    private const CHANGED = 'sites.changed';

    /** without any event the websites and their owners are looked at this often (seconds) */
    private const LOOK_EVERY = 86400;

    /** how a Plesk user is named in the overview file: c<client ID> */
    public const KEY = 'c';

    /**
     * Plesk users that have a certificate list here, the one waiting longest first.
     *
     * @return int[]
     */
    public static function owners(): array
    {
        $base = rtrim(pm_Context::getVarDir(), '/') . '/owners';
        $list = [];
        foreach (is_dir($base) ? (array)scandir($base) : [] as $name) {
            if (!is_string($name) || preg_match('/^[1-9][0-9]{0,9}$/', $name) !== 1 || !is_dir($base . '/' . $name . '/' . AccountStore::DIR_NAME)) {
                continue;
            }
            $list[(int)$name] = (int)@filemtime($base . '/' . $name . '/' . AccountStore::DIR_NAME . '/' . self::MARK);
        }
        asort($list);

        return array_keys($list);
    }

    /**
     * One owner's run.
     *
     * @return array{ran:bool,certificates:array<int,array<string,mixed>>}
     */
    public static function runFor(pm_Client $client, bool $checkSites = false): array
    {
        // mails and notes to a customer are written in the language that customer has chosen in Plesk
        Modules_Autoinstallssl_Text::forClient($client);
        $config = Modules_Autoinstallssl_Core::config();
        $store  = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current());
        // the administrator's own list reaches the same websites as on its page, not every website of the server
        $panel  = new Modules_Autoinstallssl_Panel(Modules_Autoinstallssl_Guard::forOwner($client, $store->read(), false), (string)$client->getProperty('email'));
        $log    = new \SslPlugin\Support\ActivityLog($store->directory());
        $api    = new Client(new CurlTransport(), $config->environment(), $log->gateway(...), Modules_Autoinstallssl_Core::broker((int)$client->getId()));
        $label  = $config->brandName() !== '' ? $config->brandName() : 'SSL plugin';
        $keys   = $panel->keys($label);
        $sites  = $panel->domains();
        $job    = new AccountJob(
            $store,
            $api,
            new Enroller($api, $store, $keys),
            new Prover($api, $store, $sites, $panel->proofFiles(), $panel->proofZones(), WebLook::fetch(...), $config, Prover::systemLookup()),
            new Installer($api, $store, $panel->keys(), $sites, $panel->sites()),
            $keys,
            new Reissuer($api, $store, $keys),
            new Alerts($store, new Modules_Autoinstallssl_NoticeMailer(self::mailer(), self::ownerName(self::KEY . (int)$client->getId())), static fn (): string => $sites->contactEmail(), $config),
            $sites,
        );

        try {
            $report = $job->run($checkSites);
            $panel->sites()->mailCatchUp();
            self::nobodyToTell($client, $store, $config, $sites->contactEmail());

            return $report;
        } catch (Throwable $e) {
            $log->note('error', 'The background run stopped (' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')');

            throw $e;
        } finally {
            @touch($store->directory() . '/' . self::MARK);
            Modules_Autoinstallssl_Text::use('en'); // the language is process-wide: the next owner starts in English
            Modules_Autoinstallssl_Core::collectLog((int)$client->getId(), $log);
        }
    }

    /**
     * A customer with no contact address in Plesk (and none set on the Alerts page) gets no alert mail. The
     * administrator is told in Plesk's notification list instead, once per occasion, so a problem does not wait
     * unseen. Nothing here ever stops a run.
     */
    private static function nobodyToTell(pm_Client $client, AccountStore $store, \SslPlugin\Config $config, string $contact): void
    {
        try {
            if (!$config->alertsOn()) {
                return;
            }
            $data = $store->read();
            // switched off by the customer, or somebody does get the mail (the customer or the provider's copy address)
            if ($data->mailsOff || Alerts::recipients($data, $contact, $config->alertCopy())[0] !== '') {
                return;
            }
            $file = $store->directory() . '/nobody-told.json';
            $told = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
            $told = is_array($told) ? $told : [];
            $now  = time();
            $new  = 0;
            Modules_Autoinstallssl_Text::use('en'); // the administrator's list is in English
            foreach ($data->all() as $record) {
                foreach (Alerts::due($record, $data, $now, $store->isFromAnotherServer($data)) as $key => $message) {
                    $mark = $record->id . ':' . $key;
                    if (isset($told[$mark]) || $new >= 5) {
                        continue;
                    }
                    (new pm_Notification())->send(Modules_Autoinstallssl_Notice_Alert::ID, [
                        'subject' => mb_substr(trim((string)preg_replace('/[<>&"\s]+/', ' ', self::ownerName(self::KEY . (int)$client->getId()) . ': ' . $message['subject'])), 0, 240),
                        'text'    => 'This customer has no contact address in Plesk, so nobody was told by e-mail: '
                            . mb_substr(trim((string)preg_replace('/\s+/', ' ', implode(' ', $message['lines']))), 0, 500),
                    ]);
                    $told[$mark] = $now;
                    $new++;
                }
            }
            if ($new > 0) {
                // occasions older than a year are forgotten, so the file stays small
                $told = array_filter($told, static fn ($at): bool => is_int($at) && $at > $now - 366 * 86400);
                // written whole or not at all: a half-written file would tell the administrator again
                $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
                if (@file_put_contents($temp, (string)json_encode($told)) !== false && !@rename($temp, $file)) {
                    @unlink($temp);
                }
            }
        } catch (Throwable $e) {
            pm_Log::warn('autoinstallssl: note for the administrator: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /** How alert mail leaves this server: sendmail on Linux, Plesk's own mail tool on Windows. */
    public static function mailer(): \SslPlugin\Alert\Mailer
    {
        $name = Modules_Autoinstallssl_Core::config()->brandName();
        if (Modules_Autoinstallssl_Core::onWindows()) {
            return new Modules_Autoinstallssl_WindowsMailer($name, Modules_Autoinstallssl_WindowsMailer::binary(), self::sender(), rtrim(pm_Context::getVarDir(), '/\\') . DIRECTORY_SEPARATOR . 'tmp');
        }

        return new SendmailMailer($name, '/usr/sbin/sendmail', self::sender());
    }

    /**
     * The address alert mails come from: the server administrator's, as set in Plesk. The job runs as Plesk's own
     * system user, which has no mailbox, so mail from it could not be answered and its bounces went nowhere.
     */
    public static function sender(): string
    {
        try {
            $email = trim((string)pm_Client::getByLogin('admin')->getProperty('email'));

            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * Every owner, one after the other. One owner failing never stops the others; only one run at a time.
     *
     * @return array{started:bool,owners:int,ran:int,failed:int,gone:int,left:int,seconds:int}
     */
    public static function runAll(int $budget = self::BUDGET): array
    {
        $var    = rtrim(pm_Context::getVarDir(), '/');
        $result = ['started' => false, 'owners' => 0, 'ran' => 0, 'failed' => 0, 'gone' => 0, 'left' => 0, 'seconds' => 0];
        $lock   = @fopen($var . '/job.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $result; // the previous run is still going
        }
        $start  = time();
        // Plesk reported a change (or a day has passed): every owner's run looks whether its websites are still
        // there. An order never changes hands by itself: after a domain went to another customer the order stays
        // in the list of the customer who added the token, shown as no longer installed. The certificate itself
        // stays on the website (Plesk moves it with the domain); to manage it the new owner adds a token.
        $look   = self::lookDue($var);
        try {
            // certificate lists that a restore from a Plesk backup put aside
            Modules_Autoinstallssl_Backup::takeQueued();
        } catch (\Throwable $e) {
            // the next run tries again
        }
        try {
            // installed over the earlier version 3.x: its orders come over, a few per run
            Modules_Autoinstallssl_Takeover::moveEarlier();
        } catch (\Throwable $e) {
            // the administrator sees what is left under "Move from 3.x"
        }
        $owners = self::owners();
        $index  = [];
        $result = ['started' => true, 'owners' => count($owners)] + $result;
        try {
            foreach ($owners as $position => $id) {
                if (time() - $start >= $budget) {
                    $result['left'] = count($owners) - $position;
                    break;
                }
                try {
                    $client = pm_Client::getByClientId($id);
                } catch (Throwable $e) {
                    $result['gone']++; // the Plesk user was removed: nothing runs for it, and its data goes
                    self::forget($id);

                    continue;
                }
                try {
                    $report = self::runFor($client, $look);
                    $result['ran'] += $report['ran'] ? 1 : 0;
                    // by client ID, not by login: a Plesk login may be an e-mail address or change later
                    $index[self::KEY . $id] = Index::clean($report);
                } catch (Throwable $e) {
                    $result['failed']++;
                    pm_Log::err('autoinstallssl job, user ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                    Modules_Autoinstallssl_Log::add('error', self::ownerName(self::KEY . $id) . ': ' . $e->getMessage());
                }
            }
            if ($result['left'] === 0) {
                // the overview for the provider's own pages; only written by a run that reached everybody
                Index::write($index, $var . '/index.json');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $result['seconds'] = time() - $start;
        Modules_Autoinstallssl_Log::add('run', $result['owners'] . ' customers with certificates, ' . $result['ran'] . ' checked, ' . $result['failed'] . ' failed'
            . ($result['gone'] > 0 ? ', ' . $result['gone'] . ' no longer in Plesk' : '') . ($result['left'] > 0 ? ', ' . $result['left'] . ' left for the next run' : '') . ', ' . $result['seconds'] . ' s');

        return $result;
    }

    /**
     * Called by the event listener, possibly as root: only leaves the note. The regular run (every five minutes)
     * finds it and looks at the websites; nothing is started from inside Plesk's own action.
     */
    public static function changed(): void
    {
        $note = rtrim(pm_Context::getVarDir(), '/') . '/' . self::CHANGED;
        @touch($note);
        @chmod($note, 0666); // made by root at times: Plesk's own user must be able to take it away
    }

    /**
     * One customer's check, asked for by the administrator on the overview: the same run the scheduler does,
     * for this customer only, and the customer's rows in the overview are brought up to date.
     *
     * @return string done | busy (a run is going on, it covers this customer too) | gone | failed
     */
    public static function runOne(string $key): string
    {
        if (preg_match('/^' . self::KEY . '[1-9][0-9]{0,9}$/', $key) !== 1) {
            return 'gone';
        }
        $id   = (int)substr($key, strlen(self::KEY));
        $var  = rtrim(pm_Context::getVarDir(), '/');
        $lock = @fopen($var . '/job.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return 'busy';
        }
        try {
            if (!in_array($id, self::owners(), true)) {
                return 'gone';
            }
            try {
                $client = pm_Client::getByClientId($id);
            } catch (Throwable $e) {
                return 'gone'; // the regular run takes its data away
            }
            $rows = Index::clean(self::runFor($client, true));
            // the overview's file keeps its own time: that says when a run last reached everybody
            $file = $var . '/index.json';
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data) && is_array($data['accounts'] ?? null)) {
                $data['accounts'][$key] = $rows;
                $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
                $json = json_encode(['written_at' => (int)($data['written_at'] ?? 0), 'accounts' => (object)$data['accounts']], JSON_UNESCAPED_SLASHES);
                if ($json !== false && @file_put_contents($temp, $json, LOCK_EX) !== false) {
                    @chmod($temp, 0600);
                    if (!@rename($temp, $file)) {
                        @unlink($temp);
                    }
                }
            }
            Modules_Autoinstallssl_Log::add('run', self::ownerName($key) . ': checked on the administrator\'s request');

            return 'done';
        } catch (Throwable $e) {
            pm_Log::err('autoinstallssl check, user ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            Modules_Autoinstallssl_Log::add('error', self::ownerName($key) . ': ' . $e->getMessage());

            return 'failed';
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Is a look at the websites due: an event left its note, or the last look is a day ago. Takes the note away. */
    private static function lookDue(string $var): bool
    {
        $note = $var . '/' . self::CHANGED;
        $last = $var . '/sites.looked';
        if (!is_file($note) && time() - (int)@filemtime($last) < self::LOOK_EVERY) {
            return false;
        }
        @unlink($note);
        @touch($last);

        return true;
    }

    /** The data of a Plesk user that no longer exists: tokens and certificate list go; Plesk removed the rest itself. */
    private static function forget(int $id): void
    {
        try {
            // only when Plesk's own database says so: a failed lookup alone must never cost anybody their list
            $rows = pm_Bootstrap::getDbAdapter()->fetchOne('SELECT COUNT(*) FROM clients WHERE id = ?', [$id]);
            if ($rows === false || $rows === null || (int)$rows !== 0 || (int)pm_Bootstrap::getDbAdapter()->fetchOne('SELECT COUNT(*) FROM clients') < 1) {
                return;
            }
        } catch (Throwable $e) {
            return;
        }
        $folder = rtrim(pm_Context::getVarDir(), '/') . '/owners/' . $id;
        $inner  = $folder . '/' . AccountStore::DIR_NAME;
        foreach (is_dir($inner) ? (array)scandir($inner) : [] as $name) {
            if (is_string($name) && $name !== '.' && $name !== '..' && is_file($inner . '/' . $name)) {
                @unlink($inner . '/' . $name);
            }
        }
        @rmdir($inner);
        @rmdir($folder);
        \SslPlugin\Worker\LogBook::forget(Modules_Autoinstallssl_Core::ownerKey($id), Modules_Autoinstallssl_Core::logFolder());
        if (!is_dir($folder)) {
            Modules_Autoinstallssl_Log::add('removed', 'The certificate list of removed user #' . $id . ' was cleared.');
        }
    }

    /** The name to show for an entry of the overview file: "Name (login)", or what is left when the user is gone. */
    public static function ownerName(string $key): string
    {
        if (preg_match('/^' . self::KEY . '[1-9][0-9]{0,9}$/', $key) !== 1) {
            return $key; // a file written by 0.5.0 or older names the login itself
        }
        $id = (int)substr($key, strlen(self::KEY));
        try {
            $client = pm_Client::getByClientId($id);
            $name   = trim((string)$client->getProperty('pname'));
            $login  = (string)$client->getProperty('login');

            return $name !== '' && $name !== $login ? $name . ' (' . $login . ')' : $login;
        } catch (Throwable $e) {
            return 'Removed user #' . $id;
        }
    }

    /** Starts a run now, detached, so the page that asked answers at once. The run's own lock keeps two apart. */
    public static function startInBackground(): bool
    {
        return self::startScript('job.php');
    }

    /** Starts the update in the background: 'install' or 'check'. */
    public static function startUpdate(string $what): bool
    {
        return in_array($what, ['install', 'check'], true) && self::startScript('update.php', $what);
    }

    /** Starts one of the extension's own scripts and lets go of it at once; the argument is a fixed word. */
    private static function startScript(string $name, string $argument = ''): bool
    {
        $windows = Modules_Autoinstallssl_Core::onWindows();
        $plib    = rtrim(pm_Context::getPlibDir(), '/\\');
        $php     = dirname($plib, 3) . '/bin/php' . ($windows ? '.exe' : '');
        $script  = $plib . '/scripts/' . $name;
        if (!is_file($script) || !is_file($php) || !function_exists('exec') || preg_match('/^[a-z]*$/', $argument) !== 1) {
            return false;
        }
        if ($windows) {
            // "start /B" lets go of the new process at once; both paths are Plesk's own, quoted as a whole
            $php    = str_replace('/', '\\', $php);
            $script = str_replace('/', '\\', $script);
            if (str_contains($php . $script, '"') || str_contains($php . $script, '%')) {
                return false;
            }
            $handle = @popen('start "" /B "' . $php . '" -dauto_prepend_file=sdk.php "' . $script . '"' . ($argument !== '' ? ' ' . $argument : '') . ' >NUL 2>&1', 'r');
            if ($handle === false) {
                return false;
            }
            pclose($handle);

            return true;
        }
        exec('nohup ' . escapeshellarg($php) . ' -dauto_prepend_file=sdk.php ' . escapeshellarg($script) . ($argument !== '' ? ' ' . escapeshellarg($argument) : '') . ' >/dev/null 2>&1 &');

        return true;
    }

    /** Is the task in Plesk's scheduler. */
    public static function scheduled(): bool
    {
        try {
            return pm_Scheduler::getInstance()->listTasks() !== [];
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The tasks in Plesk's scheduler: the run every five minutes, at minutes of its own so servers do not all call at once, and the daily look for an update. */
    public static function schedule(): void
    {
        self::unschedule();
        $first = random_int(0, 4);
        $task  = new pm_Scheduler_Task();
        $task->setSchedule([
            'minute' => implode(',', array_map(static fn (int $n): int => $first + 5 * $n, range(0, 11))),
            'hour'   => '*',
            'dom'    => '*',
            'month'  => '*',
            'dow'    => '*',
        ]);
        $task->setCmd('job.php');
        pm_Scheduler::getInstance()->putTask($task);

        // once a day, at a time of its own: look for a newer signed release (and install it when Settings say so)
        $daily = new pm_Scheduler_Task();
        $daily->setSchedule(['minute' => (string)random_int(0, 59), 'hour' => (string)random_int(0, 23), 'dom' => '*', 'month' => '*', 'dow' => '*']);
        $daily->setCmd('update.php');
        $daily->setArguments(['check', '--auto']);
        pm_Scheduler::getInstance()->putTask($daily);
    }

    public static function unschedule(): void
    {
        $scheduler = pm_Scheduler::getInstance();
        foreach ($scheduler->listTasks() as $task) {
            $scheduler->removeTask($task);
        }
    }
}
