<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerComponentModel extends Model
{
    protected $table = 'server_components';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'server_id', 'user_id', 'component', 'status', 'installed', 'target_version', 'installed_version',
        'latest_version', 'version_checked_at', 'auto_update', 'auto_update_time', 'auto_update_timezone',
        'auto_update_last_local_date', 'auto_update_next_at',
        'service_status', 'health_status', 'installation_path', 'public_url', 'installed_at', 'installer_ready_at',
        'last_observed_at', 'last_update_at', 'last_error', 'metadata_json', 'app_key_ciphertext',
    ];
}
