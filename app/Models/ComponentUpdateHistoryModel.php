<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ComponentUpdateHistoryModel extends Model
{
    protected $table = 'component_update_histories';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'user_id', 'server_id', 'job_id', 'component', 'old_version', 'target_version',
        'final_detected_version', 'trigger_type', 'status', 'backup_path', 'started_at',
        'finished_at', 'last_error',
    ];
}
