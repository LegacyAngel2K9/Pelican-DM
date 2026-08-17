<?php
declare(strict_types=1);
namespace App\Models;
use CodeIgniter\Model;
final class JobStepModel extends Model
{
    protected $table='job_steps'; protected $primaryKey='id'; protected $returnType='array'; protected $useAutoIncrement=true; protected $useTimestamps=true; protected $protectFields=true;
    protected $allowedFields=['job_id','step_key','name','sequence','progress_weight','status','message','started_at','finished_at'];
}
