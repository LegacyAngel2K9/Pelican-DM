<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class DashboardController extends BaseController
{
    public function index(): string|RedirectResponse
    {
        $user = Services::authService()->currentUser();

        if ($user === null) {
            return redirect()->to(site_url('login'));
        }

        $latestVersions = Services::releaseMonitorService()->latestByComponent();
        return view('dashboard/index', [
            'user'           => $user,
            'overview'       => Services::dashboardService()->overviewForUser((int) $user['id']),
            'latestVersions' => $latestVersions,
        ]);
    }
}
