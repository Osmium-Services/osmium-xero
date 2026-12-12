<?php

declare(strict_types=1);

namespace Osmium\Services\Xero\Controllers;

use Osmium\Core\Library\Header;
use Osmium\Core\Library\OsmiumPDO;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Services\Xero\Models\XeroConfig;
use Osmium\Services\Xero\Models\XeroService;

/**
 * Xero settings controller - credentials, OAuth2 connection and status.
 *
 * Routes:
 *   - index()    → /admin/settings/xero/           (status + settings form)
 *   - connect()  → /admin/settings/xero/connect/   (redirects to Xero)
 *   - callback() → /admin/settings/xero/callback/  (Xero redirects back here)
 *   - action()   → /admin/settings/xero/action/    (disconnect, test_connection)
 */
class XeroController extends AdminController
{
    private const STATE_SESSION_KEY = 'xero_oauth_state';
    private const FLASH_KEY = 'xero_flash';

    public function index(): void
    {
        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        if ($isPost) $this->handleSubmit();

        $error = $this->osmium->getStashedParam(key: 'error', default: null);
        $justConnected = $this->osmium->getStashedParam(key: 'connected', default: null);
        $this->osmium->clearStashedQuerystring();

        $config = (array) XeroConfig::get();
        $connection = $this->xero()->getConnection();

        $this->data['admin']['xero'] = [
            'clientId' => $config['clientId'],
            'hasSecret' => $config['clientSecret'] !== '',
            'redirectUri' => $config['redirectUri'] ?: $this->suggestedRedirectUri(),
            'salesAccountCode' => $config['salesAccountCode'],
            'allowedTenantName' => $config['allowedTenantName'],
            'clientConfigured' => $config['clientId'] !== '' && $config['clientSecret'] !== '',
            'connected' => $connection !== null,
            'tenantName' => $connection['tenant_name'] ?? null,
            'connectedAt' => $connection['connected_at'] ?? null,
            'error' => $error,
            'justConnected' => $justConnected !== null,
        ];
        $this->data['admin']['flash'] = $_SESSION[self::FLASH_KEY] ?? null;
        unset($_SESSION[self::FLASH_KEY]);

        $this->setView('xero/index.phtml');
    }

    /**
     * Start the OAuth2 flow - redirects the admin to Xero's consent screen.
     */
    public function connect(): void
    {
        $state = \bin2hex(\random_bytes(16));
        $_SESSION[self::STATE_SESSION_KEY] = $state;

        $this->header()->redirect(targetURL: $this->xero()->getAuthorizationUrl(state: $state));
    }

    /**
     * OAuth2 redirect target - exchanges the code Xero sent back for tokens.
     */
    public function callback(): void
    {
        // Xero's ?code=&state= never reach $_GET here - the framework's global
        // stashQuerystring() already stripped them into $_SESSION['qs'] and
        // 302'd to this same clean URL before this method ever runs.
        $returnedState = (string) $this->osmium->getStashedParam(key: 'state', default: '');
        $error = (string) $this->osmium->getStashedParam(key: 'error', default: '');
        $code = (string) $this->osmium->getStashedParam(key: 'code', default: '');
        $this->osmium->clearStashedQuerystring();

        $expectedState = $_SESSION[self::STATE_SESSION_KEY] ?? '';
        unset($_SESSION[self::STATE_SESSION_KEY]);

        $stateInvalid = empty($expectedState) || !\hash_equals($expectedState, $returnedState);
        if ($stateInvalid) $this->redirect('settings/xero/?error=' . \rawurlencode('Invalid OAuth state'));

        if ($error) $this->redirect('settings/xero/?error=' . \rawurlencode($error));

        $codeMissing = empty($code);
        if ($codeMissing) $this->redirect('settings/xero/?error=' . \rawurlencode('No authorization code returned'));

        try {
            $this->xero()->completeAuthorization(code: $code);
        } catch (\Exception $e) {
            $this->redirect('settings/xero/?error=' . \rawurlencode($e->getMessage()));
        }

        $this->redirect('settings/xero/?connected=1');
    }

    /**
     * Action endpoint - disconnect and test_connection.
     */
    public function action(): void
    {
        \header('Content-Type: application/json');

        $isPostMethod = $_SERVER['REQUEST_METHOD'] === 'POST';
        if (!$isPostMethod) $this->admin->jsonError('Method not allowed');

        $input = $this->admin->auth->getJsonInput();
        $action = $input['action'] ?? '';

        $invalidToken = !$this->admin->auth->validateCsrfJson($input);
        if ($invalidToken) {
            $this->admin->jsonError('Invalid request token. Please refresh the page and try again.');
        }

        match ($action) {
            'test_connection' => $this->testConnection(),
            'disconnect' => $this->disconnect(),
            default => $this->admin->jsonError('Unknown action'),
        };
    }

    private function handleSubmit(): void
    {
        $csrfValid = $this->admin->auth->validateCsrf();
        if (!$csrfValid) $this->flashAndRedirect('danger', 'Invalid form submission. Please try again.');

        $current = XeroConfig::get();

        $postedSecret = \trim($_POST['client_secret'] ?? '');
        $clientSecret = $postedSecret === '' ? (string) $current->clientSecret : $postedSecret; // Blank keeps the stored secret

        XeroConfig::save([
            'clientId' => \trim($_POST['client_id'] ?? ''),
            'clientSecret' => $clientSecret,
            'redirectUri' => \trim($_POST['redirect_uri'] ?? ''),
            'salesAccountCode' => \trim($_POST['sales_account_code'] ?? '') ?: '200',
            'allowedTenantName' => \trim($_POST['allowed_tenant_name'] ?? ''),
        ]);

        $this->admin->model->changelog->log(
            description: 'Updated Xero settings',
            recordType: 'settings',
        );

        $this->flashAndRedirect('success', 'Settings saved successfully!');
    }

    private function testConnection(): void
    {
        $result = $this->xero()->testConnection();

        if ($result['success']) {
            $this->admin->jsonSuccess($result);
        }

        $this->admin->jsonError($result['message']);
    }

    private function disconnect(): void
    {
        $this->xero()->disconnect();

        $this->admin->model->changelog->log(
            description: 'Disconnected Xero',
            recordType: 'xero_connection',
            recordId: 0,
        );

        $this->admin->jsonSuccess(['success' => true]);
    }

    private function xero(): XeroService
    {
        return XeroConfig::buildService($this->database());
    }

    private function suggestedRedirectUri(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';

        return "{$scheme}://{$_SERVER['HTTP_HOST']}{$this->data['admin']['basePath']}settings/xero/callback/";
    }

    private function flashAndRedirect(string $type, string $text): void
    {
        $_SESSION[self::FLASH_KEY] = ['type' => $type, 'text' => $text];
        $this->redirect('settings/xero/');
    }

    private function database(): OsmiumPDO
    {
        $database = $this->osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) {
            throw new \LogicException('Database is not available.');
        }

        return $database;
    }

    private function header(): Header
    {
        $header = $this->osmium->header;
        $isMissing = $header === null;
        if ($isMissing) {
            throw new \LogicException('Header is not available.');
        }

        return $header;
    }
}
