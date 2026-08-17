<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class UserModel extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'email',
        'display_name',
        'password_hash',
        'status',
        'last_login_at',
    ];

    /**
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $user = $this->where('email', self::normalizeEmail($email))->first();

        return is_array($user) ? $user : null;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }
}
