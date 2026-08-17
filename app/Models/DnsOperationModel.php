<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class DnsOperationModel extends Model
{
    protected $table = 'dns_operations';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id', 'server_id', 'cloudflare_account_id', 'cloudflare_zone_id', 'job_id',
        'domain', 'status', 'proxied', 'verify_renewal', 'desired_records_json', 'propagation_status',
        'mutation_started_at', 'completed_at', 'last_error',
    ];
}
