<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

final class RoleFilter implements FilterInterface
{
    /**
     * @param list<string>|null $arguments
     */
    public function before(RequestInterface $request, $arguments = null): ?ResponseInterface
    {
        $userId = Services::authService()->userId();

        if ($userId === null) {
            return redirect()->to(site_url('login'));
        }

        $requiredRoles = is_array($arguments) ? $arguments : [];

        foreach ($requiredRoles as $role) {
            if (Services::authorizationService()->hasRole($userId, $role)) {
                return null;
            }
        }

        return service('response')
            ->setStatusCode(403)
            ->setBody(view('errors/forbidden'));
    }

    /**
     * @param list<string>|null $arguments
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void
    {
    }
}
