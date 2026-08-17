<?php
declare(strict_types=1);
namespace App\Services;
use App\Entities\NonRetryableJobException;
use App\Jobs\JobExecutionContext;
use App\Jobs\JobExecutorInterface;
use Throwable;
final readonly class JobWorkerService
{
    public function __construct(private JobQueueService $queue,private ServerLockService $locks,private JobStepService $steps,private JobLogService $logs,private JobExecutorInterface $executor,private AuditService $audit){}
    public function runNext(string $workerId):bool
    {
        $job=$this->queue->claimNext($workerId);if($job===null)return false;$id=(int)$job['id'];$server=(int)$job['server_id'];$claim=(string)$job['claim_token'];$lock=$this->locks->acquire($server,$id,$workerId);
        if($lock===null){$this->queue->releaseForLockContention($id,$claim);return true;}
        try{if($this->queue->cancellationRequested($id)){$this->queue->cancel($id,$claim);return true;}$this->queue->markStarted($id,$claim);$this->logs->append($id,'info','Worker started job '.$job['type'].'.');$context=new JobExecutionContext($id,$server,$claim,$lock,$this->queue,$this->locks,$this->steps,$this->logs);$this->executor->execute($job,$context);if($this->queue->cancellationRequested($id)){$this->queue->cancel($id,$claim);$this->logs->append($id,'warning','The job was cancelled.');}else{$this->queue->complete($id,$claim);$this->logs->append($id,'info','The job completed.');}$this->audit->record((int)$job['user_id'],'job.finished','provisioning_job',$id,null,['status'=>$this->queue->cancellationRequested($id)?'cancelled':'completed']);}
        catch(Throwable$e){$message=$e->getMessage()!==''?$e->getMessage():'The job failed.';$this->steps->failRunning($id,$message);if($this->queue->cancellationRequested($id)){$this->logs->append($id,'warning','The job was cancelled.');$this->queue->cancel($id,$claim);$this->audit->record((int)$job['user_id'],'job.finished','provisioning_job',$id,null,['status'=>'cancelled']);}else{$this->logs->append($id,'error',$message);$this->queue->failOrRetry($job,$claim,$message,!$e instanceof NonRetryableJobException);}}
        finally{$this->locks->release($server,$id,$lock);}return true;
    }
}
