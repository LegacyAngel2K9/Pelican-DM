<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class PelicanPanelNodeModel extends Model
{
    protected $table = 'pelican_panel_nodes';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'pelican_panel_id', 'user_id', 'remote_node_id', 'uuid', 'name', 'fqdn', 'scheme',
        'behind_proxy', 'maintenance_mode', 'daemon_listen_port', 'daemon_sftp_port',
        'memory_mb', 'disk_mb', 'cpu_percent', 'matched_server_id', 'match_source', 'observed_at',
    ];
}
