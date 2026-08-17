<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerFingerprintModel extends Model
{
    protected $table = 'server_fingerprints';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = false;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'server_id', 'algorithm', 'fingerprint_sha256', 'public_key', 'status',
        'trusted_by_user_id', 'trusted_at', 'last_seen_at', 'revoked_at', 'created_at',
    ];
}
