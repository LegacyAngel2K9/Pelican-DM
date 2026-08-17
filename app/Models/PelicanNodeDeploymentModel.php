<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class PelicanNodeDeploymentModel extends Model
{
    protected $table = 'pelican_node_deployments';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id', 'server_id', 'pelican_panel_id', 'job_id', 'remote_node_id', 'remote_node_uuid',
        'status', 'display_name', 'fqdn', 'scheme', 'behind_proxy', 'daemon_listen_port',
        'daemon_sftp_port', 'daemon_base', 'upload_size_mb', 'memory_total_bytes', 'memory_limit_mb',
        'memory_overallocate', 'disk_total_bytes', 'disk_limit_mb', 'disk_overallocate', 'cpu_limit',
        'disk_filesystem', 'disk_mount_point', 'preflight_run_id', 'preflight_observed_at',
        'wings_config_ciphertext', 'configuration_retrieved_at', 'last_error',
    ];
}
