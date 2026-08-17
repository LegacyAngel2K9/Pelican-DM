<?php
declare(strict_types=1);
namespace App\Services;
use CodeIgniter\Database\BaseConnection;
final readonly class ServerLockService
{
    public function __construct(private BaseConnection $db){}
    public function acquire(int $serverId,int $jobId,string $owner,int $lease=120):?string{$token=bin2hex(random_bytes(32));$now=gmdate('Y-m-d H:i:s');$exp=gmdate('Y-m-d H:i:s',time()+$lease);$sql="INSERT INTO server_locks(server_id,job_id,owner,lock_token,lease_expires_at,heartbeat_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE job_id=IF(lease_expires_at<=VALUES(updated_at),VALUES(job_id),job_id),owner=IF(lease_expires_at<=VALUES(updated_at),VALUES(owner),owner),lock_token=IF(lease_expires_at<=VALUES(updated_at),VALUES(lock_token),lock_token),lease_expires_at=IF(lease_expires_at<=VALUES(updated_at),VALUES(lease_expires_at),lease_expires_at),heartbeat_at=IF(lease_expires_at<=VALUES(updated_at),VALUES(heartbeat_at),heartbeat_at),updated_at=IF(lease_expires_at<=VALUES(updated_at),VALUES(updated_at),updated_at)";$this->db->query($sql,[$serverId,$jobId,$owner,$token,$exp,$now,$now,$now]);$r=$this->db->table('server_locks')->select('lock_token')->where('server_id',$serverId)->get()->getRowArray();return is_array($r)&&hash_equals($token,(string)$r['lock_token'])?$token:null;}
    public function renew(int $serverId,int $jobId,string $token,int $lease=120):bool{$now=gmdate('Y-m-d H:i:s');$this->db->table('server_locks')->where(['server_id'=>$serverId,'job_id'=>$jobId,'lock_token'=>$token])->update(['lease_expires_at'=>gmdate('Y-m-d H:i:s',time()+$lease),'heartbeat_at'=>$now,'updated_at'=>$now]);return $this->db->table('server_locks')->where(['server_id'=>$serverId,'job_id'=>$jobId,'lock_token'=>$token])->countAllResults()===1;}
    public function release(int $serverId,int $jobId,string $token):void{$this->db->table('server_locks')->where(['server_id'=>$serverId,'job_id'=>$jobId,'lock_token'=>$token])->delete();}
}
