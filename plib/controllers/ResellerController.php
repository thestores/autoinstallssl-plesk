<?php

declare(strict_types=1);

use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;

/**
 * The reseller's overview: the certificates of the reseller and of the reseller's own customers, with their
 * state and expiry. Read only (decided 2026-12-10): nothing can be started or changed from here, no token is
 * shown, and each customer still manages their own certificates. A reseller sees nobody else's customers; the
 * list of customers comes from Plesk's own records, never from the request.
 */
class ResellerController extends pm_Controller_Action
{
    protected $_accessLevel = ['reseller'];

    public function init()
    {
        parent::init();
        Modules_Autoinstallssl_Core::boot();
        $this->view->pageTitle = \SslPlugin\Branding\Product::NAME;
    }

    public function indexAction()
    {
        $client = pm_Session::getClient();
        if (!$client->isReseller()) {
            throw new pm_Exception('Permission denied.');
        }
        $config = Modules_Autoinstallssl_Core::config();
        $var    = rtrim(pm_Context::getVarDir(), '/');
        $guard  = new FormGuard(Modules_Autoinstallssl_Core::sessionSecret(), 'plesk-reseller-' . (int)$client->getId());
        $view   = new View(Modules_Autoinstallssl_Core::dir() . '/templates', [
            'self'  => pm_Context::getActionUrl('reseller', 'index'),
            'pages' => pm_Context::getActionUrl('index', 'index'),
            'guard' => $guard,
        ]);

        try {
            $app = new Modules_Autoinstallssl_AdminApp(
                $guard,
                $view,
                static fn (): bool => false,
                Modules_Autoinstallssl_Job::ownerName(...),
                true,
                $var . '/config.json',
                $var . '/index.json',
                '',
                Modules_Autoinstallssl_Core::version(),
                '',
                null,
                self::accounts((int)$client->getId()),
            );
            // whatever the request says, a reseller only ever gets the list
            $content = $app->handle('GET', ['show' => (string)$this->getRequest()->getQuery('show', '')], []);
        } catch (Throwable $e) {
            pm_Log::err('autoinstallssl reseller: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $content = $view->render('cpanel/problem', ['title' => 'Something went wrong', 'text' => 'The page could not be shown. Please try again later.', 'code' => 'RESELLER-PAGE']);
        }

        $css = rtrim(pm_Context::getHtdocsDir(), '/') . '/assets/sslplugin.css';
        $this->view->content    = $content;
        $this->view->stylesheet = pm_Context::getBaseUrl() . 'assets/sslplugin.css?v=' . rawurlencode(Modules_Autoinstallssl_Core::version() . '-' . (string)(@filemtime($css) ?: 0));
        $this->view->accent     = $config->accentColour();
        $this->view->brand      = $config->brandName();
        $this->view->logo       = $config->logo();
        // a reseller is a customer of the hosting provider: the provider's name or logo when set, else the product's
        $this->view->product    = \SslPlugin\Branding\Product::banner(rtrim(pm_Context::getHtdocsDir(), '/\\') . '/assets');
        $this->view->wide       = true;
        $this->_helper->viewRenderer->setNoRender();
        $this->renderScript('index/index.phtml');
    }

    /**
     * The overview keys of the reseller and of the customers Plesk lists under this reseller.
     *
     * @return string[]
     */
    private static function accounts(int $resellerId): array
    {
        $keys = [Modules_Autoinstallssl_Core::ownerKey($resellerId)];
        $ids  = pm_Bootstrap::getDbAdapter()->fetchCol("SELECT id FROM clients WHERE vendor_id = ? AND type = 'client'", [$resellerId]);
        foreach ($ids as $id) {
            if ((int)$id > 0) {
                $keys[] = Modules_Autoinstallssl_Core::ownerKey((int)$id);
            }
        }

        return array_values(array_unique($keys));
    }
}
