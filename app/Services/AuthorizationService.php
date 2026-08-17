<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

final readonly class AuthorizationService
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function hasRole(int $userId, string $role): bool
    {
        return $this->database
            ->table('user_roles')
            ->join('roles', 'roles.id = user_roles.role_id')
            ->where('user_roles.user_id', $userId)
            ->where('roles.name', strtolower(trim($role)))
            ->countAllResults() > 0;
    }

    /**
     * @return list<string>
     */
    public function rolesForUser(int $userId): array
    {
        $rows = $this->database
            ->table('user_roles')
            ->select('roles.name')
            ->join('roles', 'roles.id = user_roles.role_id')
            ->where('user_roles.user_id', $userId)
            ->orderBy('roles.name', 'ASC')
            ->get()
            ->getResultArray();

        return array_values(array_map(
            static fn (array $row): string => (string) $row['name'],
            $rows,
        ));
    }
}
