<?php

declare(strict_types=1);

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\View\View;
use SslPlugin\Web\App;
use SslPlugin\Web\FormGuard;

/**
 * The customer pages. This controller only connects the parts and hands the result to Plesk's frame; what
 * happens is decided in the shared SslPlugin\Web\App, the same code the cPanel plugin shows.
 * Nothing here names the seller: the customer side is white-label.
 */
class IndexController extends pm_Controller_Action
{
    /** customers and resellers use the extension too, not only the administrator */
    protected $_accessLevel = ['admin', 'reseller', 'client'];

    public function init()
    {
        parent::init();
        Modules_Autoinstallssl_Core::boot();
        // the customer pages speak the language the signed-in user has chosen in Plesk, where there is a translation
        Modules_Autoinstallssl_Text::forSession();
        $this->view->pageTitle = \SslPlugin\Branding\Product::NAME;
    }

    public function indexAction()
    {
        $config = Modules_Autoinstallssl_Core::config();
        $self   = pm_Context::getActionUrl('index', 'index');
        $client = pm_Session::getClient();
        // The administrator can open a customer's list and work there in the customer's name: what is ordered
        // there is the customer's. Nobody else gets another list, whatever the address says.
        $admin  = $client->isAdmin() ? $client : null;
        $asked  = $admin !== null ? (int)$this->getRequest()->getParam('as', 0) : 0;
        $acting = false;
        if ($asked > 0 && $asked !== (int)$client->getId()) {
            try {
                $other = pm_Client::getByClientId($asked);
                if (!$other->isAdmin()) {
                    $client = $other;
                    $acting = true;
                    $self  .= '/as/' . $asked;
                }
            } catch (\Throwable $e) {
                // no such customer: the administrator's own list
            }
        }
        $this->view->owners    = $admin !== null ? self::owners() : [];
        $this->view->ownerId   = $acting ? (int)$client->getId() : 0;
        $this->view->ownerName = $acting ? Modules_Autoinstallssl_Job::ownerName(Modules_Autoinstallssl_Job::KEY . (int)$client->getId()) : '';
        $this->view->ownUrl    = pm_Context::getActionUrl('index', 'index');
        $guard  = new FormGuard(Modules_Autoinstallssl_Core::sessionSecret(), 'plesk-' . ($acting ? (int)$admin->getId() . '-as-' : '') . (int)$client->getId());
        $view   = new View(Modules_Autoinstallssl_Core::dir() . '/templates', ['self' => $self, 'guard' => $guard]);

        $log = null;
        try {
            if ($acting) {
                // the hosting provider decides here: the plan's switch is for the customer's own sessions
                $limits = new Modules_Autoinstallssl_Guard($client, false);
            } elseif ($admin !== null) {
                $kept = [];
                try {
                    foreach ((new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current()))->read()->all() as $one) {
                        foreach ((array)$one->names as $name) {
                            $kept[] = (string)$name;
                        }
                        foreach ((array)($one->installed['names'] ?? []) as $name) {
                            $kept[] = (string)$name;
                        }
                    }
                } catch (\Throwable $e) {
                    // an unreadable list is reported by the shared page below
                }
                $limits = Modules_Autoinstallssl_Guard::forAdminsOwnList($client, $kept);
            } else {
                $limits = new Modules_Autoinstallssl_Guard($client);
            }
            if (!$limits->allowed()) {
                // the hosting plan does not include the extension (or there is no website in it yet)
                $this->show($view->render('cpanel/problem', ['title' => Modules_Autoinstallssl_Text::t('Not available'), 'text' => Modules_Autoinstallssl_Text::t('SSL certificates are not part of your hosting plan, or there is no website in it yet.'), 'code' => 'PLAN']), $config);

                return;
            }
            $request = $this->getRequest();
            try {
                // a certificate list that a restore from a Plesk backup put aside for this customer
                Modules_Autoinstallssl_Backup::takeQueued((int)$client->getId());
            } catch (\Throwable $e) {
                // the regular run brings it in
            }
            $store   = new AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), ServerId::current());
            // every call to the certificate service is noted with its trace ID, for the administrator's log page
            $log     = new \SslPlugin\Support\ActivityLog($store->directory());
            $app     = new App(
                $store,
                new Client(new CurlTransport(), $config->environment(), $log->gateway(...), Modules_Autoinstallssl_Core::broker((int)$client->getId())),
                $config,
                $guard,
                $view,
                new Modules_Autoinstallssl_Panel($limits, (string)$client->getProperty('email')),
                \SslPlugin\Panel\WebLook::fetch(...),
            );
            $method  = $request->isPost() ? 'POST' : 'GET';
            // a download is sent instead of a page: no Plesk frame around it
            $app->offersDownloads = true;
            $file = $app->download($method, $request->getQuery(), $request->getPost());
            if ($file !== null) {
                $this->send($file);
            }
            $query = (array)$request->getQuery();
            $post  = (array)$request->getPost();
            // Plesk only: the website's redirect to HTTPS and HSTS, below the certificate's page
            $https = null;
            $flash = null;
            $id    = is_string($query['id'] ?? null) ? $query['id'] : '';
            if (($query['page'] ?? '') === 'view' && $id !== '') {
                $https = new Modules_Autoinstallssl_Https($limits, new Modules_Autoinstallssl_Domains($limits, (string)$client->getProperty('email')));
                if ($method === 'POST' && ($post['do'] ?? '') === 'https') {
                    $flash  = $this->switchHttps($https, $store->read()->get($id), $guard, $post);
                    $method = 'GET'; // the shared page below is only shown
                    $post   = [];
                }
            }
            $content = $app->handle($method, $query, $post);
            $record  = $https !== null ? $store->read()->get($id) : null;
            // a name that was asked for and is not in the installed certificate (the authority leaves out a
            // "www." name without a DNS record, for one): said on the page, above the names
            $left = $record !== null && $method === 'GET' ? self::leftOut($record) : null;
            if ($left !== null) {
                $notice  = $view->part('notice', $left);
                $at      = strpos($content, '<div class="sp-grid sp-grid--2">');
                $content = $at === false ? $notice . $content : substr($content, 0, $at) . $notice . "\n" . substr($content, $at);
            }
            $sites   = $record !== null ? $https->sites($record) : [];
            if ($sites !== []) {
                $content .= $view->render('plesk/https', [
                    'id'            => $id,
                    'sites'         => $sites,
                    'hstsAvailable' => $https->hstsAvailable(),
                    'test'          => $record->environment !== 'production',
                    'flash'         => $flash,
                ]);
            }
        } catch (Throwable $e) {
            // never a blank page or a PHP error for the customer; the detail goes to Plesk's log
            pm_Log::err('autoinstallssl: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $log?->note('error', 'A page could not be shown (' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            $content = $view->render('cpanel/problem', ['title' => Modules_Autoinstallssl_Text::t('Something went wrong'), 'text' => Modules_Autoinstallssl_Text::t('The page could not be shown.'), 'code' => 'PAGE']);
        }

        $this->show($content, $config);
    }

    /**
     * Sends a file of a certificate and ends the request. Never kept by the browser or anything between:
     * the file may hold the private key.
     *
     * @param array{name:string,type:string,body:string} $file
     */
    private function send(array $file): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $file['type']);
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $file['name']) . '"');
        header('Content-Length: ' . strlen($file['body']));
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        echo $file['body'];
        exit;
    }

    /**
     * One of the two switches of a website, asked for on the certificate's page.
     *
     * @param array<string,mixed> $post
     * @return array{tone:string,title:string,text:string}
     */
    private function switchHttps(Modules_Autoinstallssl_Https $https, ?\SslPlugin\Store\Record $record, FormGuard $guard, array $post): array
    {
        $what = ($post['what'] ?? '') === 'hsts' ? 'hsts' : 'redirect';
        $on   = ($post['to'] ?? '') === 'on';
        if ($record === null || !$guard->accepts('https', 'POST', $post)) {
            return ['tone' => 'warning', 'title' => Modules_Autoinstallssl_Text::t('Nothing was changed'), 'text' => Modules_Autoinstallssl_Text::t('The page was open for too long. Please try again.')];
        }
        if ($what === 'hsts' && $on && $record->environment !== 'production') {
            return ['tone' => 'warning', 'title' => Modules_Autoinstallssl_Text::t('Nothing was changed'), 'text' => Modules_Autoinstallssl_Text::t('HSTS cannot be switched on for a test certificate: browsers do not trust it and would lock visitors out.')];
        }
        try {
            $name = $https->set($record, (int)($post['site'] ?? 0), $what, $on);
        } catch (Throwable $e) {
            pm_Log::err('autoinstallssl: https switch: ' . get_class($e) . ': ' . $e->getMessage());

            return ['tone' => 'danger', 'title' => Modules_Autoinstallssl_Text::t('Plesk did not make the change'), 'text' => Modules_Autoinstallssl_Text::t('Try it in the website\'s own settings in Plesk (Hosting, or SSL/TLS Certificates), or ask your hosting provider.')];
        }
        $text = $what === 'hsts'
            ? (Modules_Autoinstallssl_Text::t($on ? 'Browsers that visit {name} now remember for six months to use HTTPS only.' : 'HSTS is off for {name}. A browser that already remembered it learns that on its next visit.', ['name' => $name]))
            : (Modules_Autoinstallssl_Text::t($on ? 'Visitors who open http://{name} are sent to https:// now.' : '{name} can be opened over http:// again.', ['name' => $name]));

        return ['tone' => 'success', 'title' => Modules_Autoinstallssl_Text::t($what === 'hsts' ? ($on ? 'HSTS is on' : 'HSTS is off') : ($on ? 'The redirect is on' : 'The redirect is off')), 'text' => $text];
    }

    /**
     * The names a certificate was ordered for that the installed certificate does not have.
     *
     * @return array{tone:string,title:string,text:string}|null
     */
    private static function leftOut(\SslPlugin\Store\Record $record): ?array
    {
        $has = array_map('strtolower', array_map('strval', (array)($record->installed['names'] ?? [])));
        if ($has === [] || $record->stage !== 'issued') {
            return null;
        }
        $missing = [];
        foreach ((array)$record->names as $name) {
            $name = strtolower((string)$name);
            $dot  = strpos($name, '.');
            // covered by itself, or by a wildcard of the certificate one level above
            if ($name === '' || in_array($name, $has, true) || ($dot !== false && $name[0] !== '*' && in_array('*' . substr($name, $dot), $has, true))) {
                continue;
            }
            $missing[] = $name;
        }
        if ($missing === []) {
            return null;
        }
        $noDns = true;
        foreach ($missing as $name) {
            $host = ltrim($name, '*.');
            try {
                if (@checkdnsrr($host . '.', 'A') || @checkdnsrr($host . '.', 'AAAA') || @checkdnsrr($host . '.', 'CNAME')) {
                    $noDns = false;
                }
            } catch (\Throwable $e) {
                $noDns = false;
            }
        }
        $names = implode(', ', $missing);

        return [
            'tone'  => 'warning',
            'title' => Modules_Autoinstallssl_Text::t('Not in this certificate: {names}', ['names' => $names]),
            'text'  => $noDns
                ? Modules_Autoinstallssl_Text::t('The certificate authority could not check this address, because it does not point to any server (it has no A, AAAA or CNAME record), so the certificate was issued without it. Visitors who open that address get a browser warning. If you use the address, point it to this server and then use Replace now below to get a certificate that has it.')
                : Modules_Autoinstallssl_Text::t('The certificate authority issued the certificate without it. Visitors who open that address get a browser warning. Use Replace now below to ask for a certificate that has it.'),
        ];
    }

    /**
     * The customers and resellers the administrator can open the list of.
     *
     * @return array<int,string> Plesk ID => name (login)
     */
    private static function owners(): array
    {
        $out = [];
        try {
            foreach (pm_Client::getAll() as $one) {
                if (!$one->isAdmin()) {
                    $out[(int)$one->getId()] = Modules_Autoinstallssl_Job::ownerName(Modules_Autoinstallssl_Job::KEY . (int)$one->getId());
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    private function show(string $content, Config $config): void
    {
        $css = rtrim(pm_Context::getHtdocsDir(), '/') . '/assets/sslplugin.css';
        $this->view->content    = $content;
        $this->view->stylesheet = pm_Context::getBaseUrl() . 'assets/sslplugin.css?v=' . rawurlencode(Modules_Autoinstallssl_Core::version() . '-' . (string)(@filemtime($css) ?: 0));
        $this->view->accent     = $config->accentColour();
        $this->view->brand      = $config->brandName();
        $this->view->logo       = $config->logo();
        // shown only while the hosting provider has set no name and no logo of its own
        $this->view->product    = \SslPlugin\Branding\Product::banner(rtrim(pm_Context::getHtdocsDir(), '/\\') . '/assets');
        // the administrator gets a way back to the server-wide pages
        $this->view->adminUrl   = pm_Session::getClient()->isAdmin() ? pm_Context::getActionUrl('admin', 'index') : '';
    }
}
