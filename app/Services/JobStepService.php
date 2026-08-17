<?php
declare(strict_types=1);
namespace App\Services;
use App\Entities\JobException;
use App\Models\JobStepModel;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
final readonly class JobStepService
{
    public function __construct(private JobStepModel $steps,private BaseConnection $db,private SecretRedactionService $redactor){}
    /** @param list<array{key:string,name:string,weight:int}> $plan */
    public function initialize(int $jobId,array $plan): void { foreach($plan as $i=>$s){if($this->steps->where('job_id',$jobId)->where('step_key',$s['key'])->countAllResults()===0)$this->steps->insert(['job_id'=>$jobId,'step_key'=>$s['key'],'name'=>$s['name'],'sequence'=>$i+1,'progress_weight'=>$s['weight'],'status'=>'pending']);} $this->recalculate($jobId); }
    public function transition(int $jobId,string $key,string $status,string $message): void { if(!in_array($status,['running','completed','failed','skipped'],true))throw new JobException('Invalid step status.');$row=$this->steps->where('job_id',$jobId)->where('step_key',$key)->first();if(!is_array($row))throw new JobException('The job step does not exist.');$now=gmdate('Y-m-d H:i:s');$f=['status'=>$status,'message'=>mb_substr($this->redactor->redact($message),0,4000,'UTF-8')];if($status==='running'&&$row['started_at']===null)$f['started_at']=$now;if(in_array($status,['completed','failed','skipped'],true))$f['finished_at']=$now;$this->steps->update((int)$row['id'],$f);$this->recalculate($jobId);}
    public function failRunning(int $jobId,string $message): void { $rows=$this->steps->where('job_id',$jobId)->where('status','running')->findAll();foreach($rows as $r)if(is_array($r))$this->transition($jobId,(string)$r['step_key'],'failed',$message); }
    /** @return list<array<string,mixed>> */ public function list(int $jobId):array{return $this->steps->where('job_id',$jobId)->orderBy('sequence','ASC')->findAll();}
    private function recalculate(int $jobId):void{$rows=$this->steps->where('job_id',$jobId)->findAll();$total=0;$done=0;foreach($rows as$r){if(!is_array($r))continue;$w=(int)$r['progress_weight'];$total+=$w;if($r['status']==='completed')$done+=$w;}$p=$total===0?0:round($done/$total*100,2);$this->db->table('provisioning_jobs')->where('id',$jobId)->update(['progress_percent'=>$p,'updated_at'=>gmdate('Y-m-d H:i:s')]);}
}
