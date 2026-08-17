<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class SshCredentialModel extends Model
{
    protected $table = 'ssh_credentials';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'name',
        'ssh_username',
        'ssh_port',
        'auth_type',
        'password_ciphertext',
        'private_key_ciphertext',
        'private_key_passphrase_ciphertext',
    ];
}
