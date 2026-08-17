<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class CredentialDashboardController extends BaseController
{
    public function index(): string|RedirectResponse
    {
        $user = Services::authService()->currentUser();

        if ($user === null) {
            return redirect()->to(site_url('login'));
        }

        return view('credentials/index', [
            'user'               => $user,
            'sshCredentials'     => Services::sshCredentialService()->listForUser($user['id']),
            'cloudflareAccounts' => Services::cloudflareAccountService()->listForUser($user['id']),
            'pelicanPanels'      => Services::pelicanPanelService()->listForUser($user['id']),
        ]);
    }
}
