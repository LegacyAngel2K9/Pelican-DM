<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerModel extends Model
{
    protected $table = 'servers';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id', 'name', 'host', 'ssh_port', 'ssh_credential_id', 'sudo_password_ciphertext',
        'cloudflare_account_id', 'timezone', 'notes', 'deployment_role', 'status', 'is_enabled',
        'ssh_status', 'last_ssh_check_at', 'preflight_status', 'last_preflight_at',
        'detected_os', 'detected_os_version',
    ];
}
