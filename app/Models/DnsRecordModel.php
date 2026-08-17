<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class DnsRecordModel extends Model
{
    protected $table = 'dns_records';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id', 'server_id', 'cloudflare_account_id', 'cloudflare_zone_id', 'dns_operation_id',
        'remote_record_identifier', 'type', 'name', 'content', 'ttl', 'proxied', 'managed_by_app',
        'remote_comment', 'status', 'observed_at', 'propagated_at',
    ];
}
