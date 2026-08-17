<?php
declare(strict_types=1);
namespace App\Models;
use CodeIgniter\Model;
final class JobLogModel extends Model
{
    protected $table='job_logs'; protected $primaryKey='id'; protected $returnType='array'; protected $useAutoIncrement=true; protected $useTimestamps=false; protected $protectFields=true;
    protected $allowedFields=['job_id','sequence','level','step_key','message','created_at'];
}
