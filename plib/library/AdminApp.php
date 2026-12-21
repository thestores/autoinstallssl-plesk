<?php

declare(strict_types=1);

use SslPlugin\Branding\Logo;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\LogBook;

/**
 * The administrator's side: turns a request into the HTML of the content area.
 *
 *   ?page=           every customer's certificates (POST do=run starts a background run now)
 *   ?page=settings   test mode, branding (name, logo, colour), links, validation and e-mail alerts (POST saves)
 *   ?page=log        what the background job did lately
 *   ?page=update     the installed version, a newer signed release, the last update (POST do=check looks now,
 *                    do=install starts the update in the background)
 *   ?page=migrate    the orders of the earlier version (3.x) with what happens to each (POST do=move one,
 *                    do=all every order that is ready)
 *   ?page=logs       every call to the certificate service and every noted problem, per customer
 *                    (&account= one customer, &problems=1 only problems, &download=1 as a text file)
 *
 * The numbers and the checks of the settings are the shared ones the cPanel plugin uses in WHM
 * (SslPlugin\Whm\Overview, SslPlugin\Whm\Settings); only the wording of the pages is Plesk's own.
 * Nothing in this class calls Plesk: what it needs from the panel is handed in.
 */
final class Modules_Autoinstallssl_AdminApp
{
    /** rows of the overview shown at once */
    public const PER_PAGE = 50;

    /**
     * @param \Closure():bool        $startRun  starts a background run, true when it was started
     * @param \Closure(string):string $ownerName the name to show for an entry of the overview file
     * @param \Closure(string):bool|null $startUpdate starts 'install' in the background, true when it was started
     * @param string[]|null          $only      null for the administrator; for a reseller the overview keys of
     *                                          the reseller and the reseller's customers: then only the list is
     *                                          shown, limited to them, and nothing can be started or changed
     */
    public function __construct(
        private readonly FormGuard $guard,
        private readonly View $view,
        private readonly \Closure $startRun,
        private readonly \Closure $ownerName,
        private readonly bool $scheduled,
        private readonly string $settingsFile,
        private readonly string $indexFile,
        private readonly string $logFile,
        private readonly string $version,
        private readonly string $logDir = '',
        private readonly ?\Closure $checkOne = null,
        private readonly ?array $only = null,
        private readonly ?Modules_Autoinstallssl_Updater $updater = null,
        private readonly ?\Closure $startUpdate = null,
        private readonly string $credentialsFile = '',
        private readonly ?\Closure $checkCredentials = null,
        private readonly bool $migration = false,
    ) {
    }

    /**
     * The log as a text file instead of a page, or null when the request is not for one.
     *
     * @param array<string,mixed> $query
     * @return array{name:string,type:string,body:string}|null
     */
    public function download(string $method, array $query): ?array
    {
        if ($this->only !== null || strtoupper($method) !== 'GET' || ($query['page'] ?? '') !== 'logs' || ($query['download'] ?? '') !== '1') {
            return null;
        }
        $filter = $this->logFilter($query);
        $lines  = [];
        foreach (LogBook::read($this->logDir, $filter['account'], $filter['problems'], 5000) as $entry) {
            $lines[] = implode(chr(9), [
                gmdate('Y-m-d H:i:s', (int)$entry['t']) . ' UTC',
                $entry['account'] === LogBook::SERVER ? 'server' : $filter['names'][$entry['account']] ?? $entry['account'],
                $entry['level'],
                $entry['what'],
                $entry['status'] > 0 ? (string)$entry['status'] : '',
                $entry['kind'] === 'gateway' ? $entry['seconds'] . 's' : '',
                $entry['trace'],
                $entry['text'],
            ]);
        }
        $head = 'Extension ' . $this->version . ', ' . count($lines) . ' entries, newest first';

        return ['name' => 'ssl-log-' . gmdate('Ymd-His') . '.txt', 'type' => 'text/plain; charset=utf-8', 'body' => implode(PHP_EOL, array_merge([$head], $lines)) . PHP_EOL];
    }

    /** @param array<string,mixed> $query */
    private function logs(array $query): string
    {
        $filter = $this->logFilter($query);

        return $this->view->render('plesk/logs', [
            'entries'  => LogBook::read($this->logDir, $filter['account'], $filter['problems'], 300),
            'accounts' => $filter['accounts'],
            'account'  => $filter['account'],
            'problems' => $filter['problems'],
            'names'    => $filter['names'],
            'version'  => $this->version,
        ]);
    }

    /**
     * @param array<string,mixed> $query
     * @return array{account:string,problems:bool,accounts:string[],names:array<string,string>}
     */
    private function logFilter(array $query): array
    {
        $accounts = $this->logDir !== '' ? LogBook::accounts($this->logDir) : [];
        $asked    = is_string($query['account'] ?? null) ? $query['account'] : '';
        $names    = [];
        foreach ($accounts as $account) {
            $names[$account] = $account === LogBook::SERVER ? 'Server' : ($this->ownerName)($account);
        }

        return [
            'account'  => in_array($asked, $accounts, true) ? $asked : '',
            'problems' => ($query['problems'] ?? '') === '1',
            'accounts' => $accounts,
            'names'    => $names,
        ];
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads uploaded files by field name, already read
     */
    public function handle(string $method, array $query, array $post, array $uploads = []): string
    {
        if ($this->only !== null) {
            // a reseller: the list and nothing else, whatever was asked for
            return $this->overview('GET', ['show' => $query['show'] ?? '', 'q' => $query['q'] ?? '', 'p' => $query['p'] ?? ''], []);
        }

        return match ($query['page'] ?? '') {
            'settings' => $this->settings($method, $post, $uploads),
            'logs'     => $this->logs($query),
            'update'   => $this->update($method, $post),
            'migrate'  => $this->migrate($method, $post),
            'log'      => $this->view->render('plesk/log', ['lines' => Modules_Autoinstallssl_Log::tail(200, $this->logFile), 'version' => $this->version]),
            default    => $this->overview($method, $query, $post),
        };
    }

    /**
     * The orders of the earlier version. The work itself is Modules_Autoinstallssl_Migration's.
     *
     * @param array<string,mixed> $post
     */
    private function migrate(string $method, array $post): string
    {
        if (!$this->migration) {
            return $this->overview('GET', [], []);
        }
        $flash = null;
        if (strtoupper($method) === 'POST') {
            $do = is_string($post['do'] ?? null) ? $post['do'] : '';
            $id = is_string($post['row'] ?? null) && ctype_digit($post['row']) ? (int)$post['row'] : 0;
            if ($do === 'move' && $id > 0 && $this->guard->accepts('migrate:' . $id, $method, $post)) {
                $result = Modules_Autoinstallssl_Migration::safeMove($id);
                $flash  = ['tone' => $result['ok'] ? 'success' : 'warning', 'title' => $result['ok'] ? 'The order was moved' : 'The order was not moved', 'text' => $result['message']];
            } elseif ($do === 'all' && $this->guard->accepts('migrate:all', $method, $post)) {
                $result = Modules_Autoinstallssl_Migration::moveAll();
                $flash  = [
                    'tone'  => $result['failed'] > 0 ? 'warning' : 'success',
                    'title' => $result['moved'] . ' moved' . ($result['failed'] > 0 ? ', ' . $result['failed'] . ' not moved' : ''),
                    'text'  => $result['left'] > 0 ? $result['left'] . ' more are ready: press the button again.' : 'The rows below say what happened to each order.',
                ];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }
        $old   = Modules_Autoinstallssl_Migration::oldEnvironment();
        $taken = Modules_Autoinstallssl_Migration::takeCredentials($this->credentialsFile);
        if ($taken !== [] && $flash === null) {
            $flash = ['tone' => 'info', 'title' => 'Reseller API credentials taken over', 'text' => 'The Partner Code and API key the earlier version had saved (' . implode(' and ', array_map(static fn (string $m): string => $m === 'sandbox' ? 'Test' : 'Live', $taken)) . ') are now saved in this extension too. You can see or replace them in Settings.'];
        }

        return $this->view->render('plesk/migrate', [
            'flash'    => $flash,
            'rows'     => Modules_Autoinstallssl_Migration::rows(),
            'results'  => Modules_Autoinstallssl_Migration::results(),
            'mismatch' => $old !== '' && $old !== Settings::current($this->settingsFile)['environment'],
            'oldTest'  => $old === 'sandbox',
            'credentials' => Credentials::load($this->credentialsFile)->pair($old !== '' ? $old : 'production') !== null,
        ]);
    }

    /** A released version newer than this one, as the daily look found it; '' when there is none or for a reseller. */
    private function newerVersion(): string
    {
        if ($this->updater === null || $this->only !== null) {
            return '';
        }
        try {
            $state = $this->updater->state();
        } catch (\Throwable $e) {
            return '';
        }

        return !empty($state['available']) && empty($state['running']) && is_string($state['latest'] ?? null) ? $state['latest'] : '';
    }

    /** @param array<string,mixed> $post */
    private function update(string $method, array $post): string
    {
        if ($this->updater === null) {
            return $this->overview('GET', [], []);
        }
        $flash = null;
        if (strtoupper($method) === 'POST') {
            $do = is_string($post['do'] ?? null) ? $post['do'] : '';
            if ($do === 'check' && $this->guard->accepts('update:check', $method, $post)) {
                $state = $this->updater->check();
                $flash = ($state['check_error'] ?? '') !== ''
                    ? ['tone' => 'danger', 'title' => 'The look for a new version did not work', 'text' => (string)$state['check_error']]
                    : ($state['available']
                        ? ['tone' => 'info', 'title' => 'Version ' . (string)$state['latest'] . ' is available', 'text' => 'Its signature was checked.']
                        : ['tone' => 'success', 'title' => 'You have the newest version', 'text' => 'Nothing newer has been released.']);
            } elseif ($do === 'install' && $this->guard->accepts('update:install', $method, $post)) {
                $flash = $this->startUpdate !== null && ($this->startUpdate)('install')
                    ? ['tone' => 'success', 'title' => 'The update was started', 'text' => 'It takes about a minute. Reload this page to see the result.']
                    : ['tone' => 'danger', 'title' => 'The update could not be started', 'text' => 'Start it from the command line: plesk bin extension --exec autoinstallssl update.php install'];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }

        return $this->view->render('plesk/update', [
            'flash'     => $flash,
            'state'     => $this->updater->state(),
            'automatic' => Settings::current($this->settingsFile)['updates'] === 'auto',
            'signing'   => \SslPlugin\Update\Signature::available(),
        ]);
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    private function overview(string $method, array $query, array $post): string
    {
        $flash = null;
        if (strtoupper($method) === 'POST') {
            $one = is_string($post['account'] ?? null) ? $post['account'] : '';
            if (($post['do'] ?? '') === 'check' && $this->checkOne !== null && $this->guard->accepts('check', $method, $post)) {
                $who   = preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $one) === 1 ? ($this->ownerName)($one) : 'This customer';
                $flash = match (($this->checkOne)($one)) {
                    'done'   => ['tone' => 'success', 'title' => 'Checked', 'text' => $who . ': every order was asked about again, and whatever was ready was proven or installed. The rows below are up to date.'],
                    'busy'   => ['tone' => 'info', 'title' => 'A run is going on right now', 'text' => 'It checks every customer, this one too. Reload this page in a minute.'],
                    'gone'   => ['tone' => 'warning', 'title' => 'Nothing to check', 'text' => 'This customer has no certificates here any more.'],
                    default  => ['tone' => 'danger', 'title' => 'The check stopped', 'text' => $who . ': something went wrong. The Runs page says what; the Logs page shows the calls that were made.'],
                };
            } elseif (($post['do'] ?? '') === 'run' && $this->guard->accepts('run', $method, $post)) {
                $flash = ($this->startRun)()
                    ? ['tone' => 'success', 'title' => 'A run was started', 'text' => 'Every customer is checked now. Reload this page in a minute to see the result.']
                    : ['tone' => 'danger', 'title' => 'The run could not be started', 'text' => 'The next scheduled run will do the same within five minutes.'];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }
        $overview = Overview::load($this->indexFile);
        $counts   = $overview->counts;
        $names    = [];
        $rows     = [];
        foreach ($overview->rows as $row) {
            if ($this->only !== null && !in_array((string)$row['account'], $this->only, true)) {
                continue;
            }
            $names[$row['account']] ??= ($this->ownerName)((string)$row['account']);
            $rows[] = ['owner' => $names[$row['account']]] + $row;
        }
        if ($this->only !== null) {
            // the numbers above the list count the same rows the reseller sees, by the rules of the shared overview
            $counts = ['accounts' => count($names), 'certificates' => count($rows), 'active' => 0, 'progress' => 0, 'problems' => 0, 'expiring' => 0, 'renewals' => 0];
            foreach ($rows as $row) {
                $counts[match ($row['tone']) {
                    'success' => 'active',
                    'info'    => 'progress',
                    default   => 'problems',
                }]++;
                if ($row['installed'] && $row['days'] !== null && $row['days'] <= Overview::EXPIRING_DAYS) {
                    $counts['expiring']++;
                }
                if ($row['installed'] && ($row['order_days'] ?? null) !== null && $row['order_days'] <= Overview::EXPIRING_DAYS) {
                    $counts['renewals']++;
                }
            }
        }
        // "need attention" = what the counter above the list counts, plus anything that ends within 30 days
        $attention = ($query['show'] ?? '') === 'attention';
        $all       = count($rows);
        if ($attention) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array($r['tone'], ['danger', 'warning'], true)
                || $r['problem'] !== '' || ($r['days'] !== null && $r['days'] <= 30) || (($r['order_days'] ?? null) !== null && $r['order_days'] <= 30)));
        }

        // a server with many customers: find by customer or domain name, and no more than PER_PAGE rows at once
        $find = trim(mb_substr(is_string($query['q'] ?? null) ? $query['q'] : '', 0, 100));
        if ($find !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => mb_stripos((string)$r['owner'], $find) !== false || mb_stripos((string)$r['name'], $find) !== false));
        }
        $found  = count($rows);
        $pages  = max(1, (int)ceil($found / self::PER_PAGE));
        $pageNo = min($pages, max(1, (int)(is_scalar($query['p'] ?? null) ? $query['p'] : 1)));
        $rows   = array_slice($rows, ($pageNo - 1) * self::PER_PAGE, self::PER_PAGE);

        return $this->view->render('plesk/overview', [
            'flash'     => $flash,
            'find'      => $find,
            'found'     => $found,
            'pageNo'    => $pageNo,
            'pageCount' => $pages,
            'rows'      => $rows,
            'all'       => $all,
            'attention' => $attention,
            'canCheck'  => $this->checkOne !== null && $this->only === null,
            'readOnly'  => $this->only !== null,
            'counts'    => $counts,
            'writtenAt' => $overview->writtenAt,
            'scheduled' => $this->scheduled,
            'sandbox'   => $this->only === null && Settings::current($this->settingsFile)['environment'] === 'sandbox',
            'version'   => $this->version,
            'migration' => $this->migration && $this->only === null,
            'newer'     => $this->newerVersion(),
        ]);
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads
     */
    private function settings(string $method, array $post, array $uploads = []): string
    {
        $dir   = dirname($this->settingsFile);
        $saved = Settings::current($this->settingsFile);
        $state = ['values' => $saved, 'errors' => [], 'flash' => null, 'version' => $this->version, 'logoUri' => Logo::dataUri($dir, $saved['logo'])]
            + $this->credentialState(Credentials::load($this->credentialsFile));
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('plesk/settings', $state);
        }
        if (($post['do'] ?? '') === 'credentials') {
            return $this->credentials($method, $post, $state);
        }
        if (!$this->guard->accepts('settings', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'Nothing was saved', 'text' => 'The page was open for too long. Please check the form and save again.'];

            return $this->view->render('plesk/settings', $state);
        }

        $checked = Settings::fromForm($post);
        // the logo: kept as it is, taken away, or replaced by an uploaded picture that passed the check
        $checked['values']['logo'] = isset($post['logo_remove']) ? '' : $saved['logo'];
        $picture = null;
        $upload  = $uploads['logo'] ?? null;
        if (is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int)$upload['error'] !== UPLOAD_ERR_OK) {
                $checked['errors']['logo'] = 'The picture did not arrive (it may be larger than 1 MB). Please try again.';
            } else {
                try {
                    $picture = Logo::prepare((string)($upload['bytes'] ?? ''));
                } catch (\InvalidArgumentException $e) {
                    $checked['errors']['logo'] = $e->getMessage();
                }
            }
        }
        $state['values'] = $checked['values'];
        $state['errors'] = $checked['errors'];
        if ($checked['errors'] !== []) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'Nothing was saved.'];

            return $this->view->render('plesk/settings', $state);
        }
        if ($picture !== null) {
            $name = Logo::store($picture['bytes'], $picture['extension'], $dir);
            if ($name === '') {
                $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The logo could not be written.'];

                return $this->view->render('plesk/settings', $state);
            }
            $checked['values']['logo'] = $state['values']['logo'] = $name;
        }
        if (!Settings::save($checked['values'], $this->settingsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The settings file could not be written.'];
        } else {
            // the shared code makes the file world-readable for cPanel; here only Plesk reads it
            @chmod($this->settingsFile, 0600);
            Logo::clean($dir, $checked['values']['logo']);
            $state['logoUri'] = Logo::dataUri($dir, $checked['values']['logo']);
            $state['flash'] = ['tone' => 'success', 'title' => 'Settings saved', 'text' => 'They apply to every customer from the next page view.'];
        }

        return $this->view->render('plesk/settings', $state);
    }

    /**
     * Saves the reseller API credentials for TheSSLStore tokens. Per environment: a new Partner Code + API key replace the saved pair,
     * an empty key keeps the saved key for the same Partner Code, "remove" forgets the pair. Every saved pair is
     * tried against the certificate service afterwards, so a typo shows at once.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $state
     */
    private function credentials(string $method, array $post, array $state): string
    {
        if (!$this->guard->accepts('credentials', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'The credentials were not saved', 'text' => 'The page was open for too long. Please enter them again.'];

            return $this->view->render('plesk/settings', $state);
        }
        $text   = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $now    = Credentials::load($this->credentialsFile);
        $next   = $now;
        $errors = [];
        foreach ([Environment::PRODUCTION, Environment::SANDBOX] as $mode) {
            $code = $text('tss_code_' . $mode);
            $key  = $text('tss_key_' . $mode);
            $old  = $now->pair($mode);
            if (isset($post['tss_remove_' . $mode])) {
                $next = $next->with($mode, null);
                continue;
            }
            if ($code === '' && $key === '') {
                continue;
            }
            if ($key === '' && $old !== null && $old['code'] === $code) {
                continue;
            }
            if ($key === '') {
                $errors['tss_key_' . $mode] = 'Please enter the API key that belongs to this Partner Code.';
                continue;
            }
            if (!Credentials::valid($code, $key)) {
                $errors['tss_code_' . $mode] = 'The Partner Code or the API key contains characters they never have. Please copy them again.';
                continue;
            }
            $next = $next->with($mode, ['code' => $code, 'key' => $key]);
        }
        if ($errors !== []) {
            $state['credentialErrors'] = $errors;
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'The credentials were not saved.'];

            return $this->view->render('plesk/settings', $state);
        }
        if (!$next->save($this->credentialsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The credentials could not be saved', 'text' => 'The file could not be written.'];

            return $this->view->render('plesk/settings', $state);
        }

        $state  = $this->credentialState($next) + $state;
        $checks = [];
        foreach ([Environment::PRODUCTION => 'Live', Environment::SANDBOX => 'Test'] as $mode => $label) {
            $header = $next->header($mode);
            if ($header === null) {
                continue;
            }
            $result   = $this->tryCredentials($mode, $header);
            $checks[] = $label . ': ' . ($result === true ? 'accepted' : ($result === false ? 'NOT accepted - please check the Partner Code and the API key' : 'could not be tried now (no answer)'));
        }
        $refused = array_filter($checks, static fn (string $line): bool => str_contains($line, 'NOT'));
        $state['flash'] = [
            'tone'  => $refused !== [] ? 'warning' : 'success',
            'title' => 'Credentials saved',
            'text'  => $checks === [] ? 'No credentials are saved now.' : implode('. ', $checks) . '.',
        ];

        return $this->view->render('plesk/settings', $state);
    }

    /** @return array{credentialHints:array<string,string>,credentialCodes:array<string,string>,credentialErrors:array<string,string>} */
    private function credentialState(Credentials $credentials): array
    {
        return [
            'credentialHints'  => [Environment::PRODUCTION => $credentials->hint(Environment::PRODUCTION), Environment::SANDBOX => $credentials->hint(Environment::SANDBOX)],
            'credentialCodes'  => [Environment::PRODUCTION => (string)($credentials->pair(Environment::PRODUCTION)['code'] ?? ''), Environment::SANDBOX => (string)($credentials->pair(Environment::SANDBOX)['code'] ?? '')],
            'credentialErrors' => [],
        ];
    }

    private function tryCredentials(string $mode, string $header): ?bool
    {
        if ($this->checkCredentials !== null) {
            return ($this->checkCredentials)($mode, $header);
        }
        try {
            $answer = (new CurlTransport())->send('GET', (new Environment($mode))->baseFor(Token::VENDOR_TSS) . '/products', ['Accept: application/json', 'Authorization: ' . $header], null, 30);
        } catch (TransportException) {
            return null;
        }

        return $answer->status === 200 ? true : ($answer->status === 401 || $answer->status === 403 ? false : null);
    }
}
