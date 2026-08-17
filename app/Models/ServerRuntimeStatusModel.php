<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerRuntimeStatusModel extends Model
{
    protected $table = 'server_runtime_statuses';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'server_id', 'user_id', 'overall_health', 'ssh_health', 'panel_health', 'panel_http_status',
        'wings_health', 'wings_http_status', 'docker_installed', 'docker_version', 'docker_service_status',
        'docker_engine_status', 'docker_health', 'ssl_earliest_expiry', 'ssl_health', 'memory_total_bytes',
        'memory_used_bytes', 'memory_usage_percent', 'memory_health', 'disk_total_bytes', 'disk_used_bytes',
        'disk_usage_percent', 'disk_mount_point', 'disk_health', 'observed_at', 'last_error',
    ];
}
