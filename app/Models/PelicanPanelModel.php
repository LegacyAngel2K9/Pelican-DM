<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class PelicanPanelModel extends Model
{
    protected $table = 'pelican_panels';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'name',
        'base_url',
        'application_api_key_ciphertext',
        'connection_status',
        'tls_status',
        'observed_version',
        'permissions_json',
        'matched_server_id',
        'matched_server_source',
        'last_validated_at',
        'last_validation_error',
    ];
}
