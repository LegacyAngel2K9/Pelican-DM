<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class CloudflareAccountModel extends Model
{
    protected $table = 'cloudflare_accounts';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'name',
        'account_identifier',
        'api_token_ciphertext',
        'token_identifier',
        'token_status',
        'token_expires_at',
        'accessible_zone_count',
        'dns_write_status',
        'connection_status',
        'last_validated_at',
        'last_validation_error',
    ];
}
