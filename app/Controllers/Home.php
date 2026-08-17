<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class Home extends BaseController
{
    public function index(): RedirectResponse
    {
        return redirect()->to(Services::authService()->isAuthenticated() ? site_url('dashboard') : site_url('login'));
    }
}
