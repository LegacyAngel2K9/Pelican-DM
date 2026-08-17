<?php
declare(strict_types=1);
namespace App\Models;
use CodeIgniter\Model;
final class ProvisioningJobModel extends Model
{
    protected $table='provisioning_jobs'; protected $primaryKey='id'; protected $returnType='array';
    protected $useAutoIncrement=true; protected $useTimestamps=true; protected $protectFields=true;
    protected $allowedFields=['user_id','server_id','type','status','priority','payload_json','progress_percent','attempts','max_attempts','available_at','claimed_by','claim_token','claimed_at','claim_expires_at','heartbeat_at','cancel_requested_at','started_at','finished_at','last_error'];
}
