<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class SslCertificateModel extends Model
{
    protected $table = 'ssl_certificates';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id', 'server_id', 'domain', 'component', 'ssl_provider', 'certificate_issuer',
        'certificate_subject', 'fingerprint_sha256', 'valid_from', 'certificate_expiry',
        'auto_renew', 'renewal_mechanism', 'status', 'last_checked_at', 'last_dry_run_at', 'last_error',
    ];
}
