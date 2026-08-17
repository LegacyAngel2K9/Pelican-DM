<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerIpAddressModel extends Model
{
    protected $table = 'server_ip_addresses';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'server_id', 'user_id', 'family', 'address', 'prefix_length', 'interface_name',
        'scope', 'is_public', 'is_active', 'first_seen_at', 'last_seen_at', 'removed_at',
    ];
}
