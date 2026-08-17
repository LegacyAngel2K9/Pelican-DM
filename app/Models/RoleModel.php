<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class RoleModel extends Model
{
    protected $table = 'roles';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = ['name', 'display_name'];

    /**
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        $role = $this->where('name', strtolower(trim($name)))->first();

        return is_array($role) ? $role : null;
    }
}
