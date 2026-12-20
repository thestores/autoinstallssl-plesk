<?php

declare(strict_types=1);

use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;

/**
 * The administrator's pages: overview of every customer's certificates, settings, log. Administrator only:
 * Plesk refuses everybody else before this code runs, and the page checks again by itself.
 * It only connects the parts; what happens is decided in Modules_Autoinstallssl_AdminApp.
 */
class AdminController extends pm_Controller_Action
{
    protected $_accessLevel = 'admin';

    public function init()
    {
        parent::init();
        Modules_Autoinstallssl_Core::boot();
        $this->view->pageTitle = \SslPlugin\Branding\Product::NAME;
    }

    public function indexAction()
    {
        $client = pm_Session::getClient();
        if (!$client->isAdmin()) {
            throw new pm_Exception('Permission denied.');
        }
        $config = Modules_Autoinstallssl_Core::config();
        $var    = rtrim(pm_Context::getVarDir(), '/');
        $guard  = new FormGuard(Modules_Autoinstallssl_Core::sessionSecret(), 'plesk-admin-' . (int)$client->getId());
        $view   = new View(Modules_Autoinstallssl_Core::dir() . '/templates', [
            'self'  => pm_Context::getActionUrl('admin', 'index'),
            'pages' => pm_Context::getActionUrl('index', 'index'),
            'guard' => $guard,
        ]);

        try {
            $request = $this->getRequest();
            $app     = new Modules_Autoinstallssl_AdminApp(
                $guard,
                $view,
                Modules_Autoinstallssl_Job::startInBackground(...),
                Modules_Autoinstallssl_Job::ownerName(...),
                Modules_Autoinstallssl_Job::scheduled(),
                $var . '/config.json',
                $var . '/index.json',
                Modules_Autoinstallssl_Log::file(),
                Modules_Autoinstallssl_Core::version(),
                Modules_Autoinstallssl_Core::logFolder(),
                Modules_Autoinstallssl_Job::runOne(...),
                null,
                Modules_Autoinstallssl_Updater::forPlesk(),
                Modules_Autoinstallssl_Job::startUpdate(...),
                Modules_Autoinstallssl_Core::credentialsFile(),
                null,
                Modules_Autoinstallssl_Migration::available(),
            );
            // the log as a file is sent instead of a page: no Plesk frame around it
            $file = $app->download($request->isPost() ? 'POST' : 'GET', $request->getQuery());
            if ($file !== null) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                header('Content-Type: ' . $file['type']);
                header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $file['name']) . '"');
                header('Content-Length: ' . strlen($file['body']));
                header('Cache-Control: no-store, private');
                header('X-Content-Type-Options: nosniff');
                echo $file['body'];
                exit;
            }
            // an uploaded logo is read here, where PHP knows it really is an upload; the app only sees its content
            $uploads = [];
            $file    = $_FILES['logo'] ?? null;
            if (is_array($file) && is_int($file['error'] ?? null)) {
                $error = $file['error'];
                $bytes = '';
                if ($error === UPLOAD_ERR_OK) {
                    $path = (string)($file['tmp_name'] ?? '');
                    if (is_uploaded_file($path) && (int)@filesize($path) <= \SslPlugin\Branding\Logo::MAX_UPLOAD) {
                        $bytes = (string)@file_get_contents($path);
                    } else {
                        $error = UPLOAD_ERR_FORM_SIZE;
                    }
                }
                $uploads['logo'] = ['error' => $error, 'bytes' => $bytes];
            }
            $content = $app->handle($request->isPost() ? 'POST' : 'GET', $request->getQuery(), $request->getPost(), $uploads);
            $config  = Modules_Autoinstallssl_Core::config(); // a colour saved a moment ago shows at once
        } catch (Throwable $e) {
            pm_Log::err('autoinstallssl admin: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $content = $view->render('cpanel/problem', ['title' => 'Something went wrong', 'text' => 'The page could not be shown. The detail is in Plesk\'s log (panel.log).', 'code' => 'ADMIN-PAGE']);
        }

        $css = rtrim(pm_Context::getHtdocsDir(), '/') . '/assets/sslplugin.css';
        $this->view->content    = $content;
        $this->view->stylesheet = pm_Context::getBaseUrl() . 'assets/sslplugin.css?v=' . rawurlencode(Modules_Autoinstallssl_Core::version() . '-' . (string)(@filemtime($css) ?: 0));
        $this->view->accent     = $config->accentColour();
        $this->view->brand      = '';
        // the administrator sees the product's own name and logo, whatever the customers see
        $this->view->product    = \SslPlugin\Branding\Product::banner(rtrim(pm_Context::getHtdocsDir(), '/\\') . '/assets', 'plesk');
        $this->view->wide       = true;
        // the same frame as the customer pages
        $this->_helper->viewRenderer->setNoRender();
        $this->renderScript('index/index.phtml');
    }
}
