<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\UserModel;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;
use Throwable;

final class AdminController extends BaseController
{
    public function index(): string
    {
        return view('admin/index', [
            'user' => Services::authService()->currentUser(),
        ]);
    }

    public function users(): string
    {
        $records = (new UserModel())->orderBy('created_at', 'DESC')->findAll(1_000);
        $users   = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            $users[] = [
                'id'           => (int) $record['id'],
                'email'        => (string) $record['email'],
                'display_name' => (string) $record['display_name'],
                'status'       => (string) $record['status'],
                'roles'        => Services::authorizationService()->rolesForUser((int) $record['id']),
                'created_at'   => (string) $record['created_at'],
            ];
        }

        return view('admin/users', [
            'user'  => Services::authService()->currentUser(),
            'users' => $users,
        ]);
    }

    public function releases(): string
    {
        return view('admin/releases', [
            'user'            => Services::authService()->currentUser(),
            'latest'          => Services::releaseMonitorService()->latestByComponent(),
            'recentChecks'    => Services::releaseMonitorService()->recentChecks(),
            'releaseSchedule' => Services::releaseCheckCoordinator()->dailyState(),
        ]);
    }

    public function checkReleases(): RedirectResponse
    {
        $user = Services::authService()->currentUser();
        if (! is_array($user)) {
            return redirect()->to(site_url('login'));
        }

        try {
            $result = Services::releaseCheckCoordinator()->run(
                'manual',
                (int) $user['id'],
                $this->request->getIPAddress(),
            );

            if (($result['busy'] ?? false) === true) {
                service('session')->setFlashdata('error', 'A release check is already running. Try again in a moment.');

                return redirect()->to(site_url('admin/releases'));
            }

            $parts = [];
            foreach ($result['results'] ?? [] as $component => $componentResult) {
                $parts[] = ucfirst((string) $component) . ': ' . (string) ($componentResult['status'] ?? 'failed');
            }
            $message = 'Release check completed' . ($parts === [] ? '.' : '. ' . implode(', ', $parts) . '.');
            service('session')->setFlashdata(($result['has_failures'] ?? true) ? 'error' : 'success', $message);
        } catch (Throwable) {
            service('session')->setFlashdata('error', 'The release check could not complete. Review the check history and application log.');
        }

        return redirect()->to(site_url('admin/releases'));
    }
}
