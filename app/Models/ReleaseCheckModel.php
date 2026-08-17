<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ReleaseCheckModel extends Model
{
    protected $table = 'release_checks';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'component', 'status', 'http_status', 'etag', 'rate_limit_limit',
        'rate_limit_remaining', 'rate_limit_reset_at', 'retry_after_at',
        'release_count', 'error_message', 'checked_at', 'created_at',
    ];
}
