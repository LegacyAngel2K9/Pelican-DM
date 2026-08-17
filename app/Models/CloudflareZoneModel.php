<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class CloudflareZoneModel extends Model
{
    protected $table = 'cloudflare_zones';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id', 'cloudflare_account_id', 'zone_identifier', 'account_identifier', 'name',
        'status', 'paused', 'dns_write_status', 'is_active', 'observed_at',
    ];
}
