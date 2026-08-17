<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerObservationModel extends Model
{
    protected $table = 'server_observations';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = false;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = ['server_id', 'user_id', 'run_id', 'category', 'observation_key', 'value_json', 'observed_at'];
}
