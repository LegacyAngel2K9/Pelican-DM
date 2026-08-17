<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class PelicanWingsOperationModel extends Model
{
    protected $table = 'pelican_wings_operations';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id', 'server_id', 'node_deployment_id', 'job_id', 'target_release_id', 'operation',
        'status', 'target_tag', 'target_version', 'architecture', 'acme_email', 'binary_backup_path',
        'mutation_started_at', 'completed_at', 'last_error',
    ];
}
