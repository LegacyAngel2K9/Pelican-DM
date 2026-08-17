<?php
declare(strict_types=1);
namespace App\Jobs;
use App\Entities\JobException;
use App\Services\JobLogService;
use App\Services\JobQueueService;
use App\Services\JobStepService;
use App\Services\ServerLockService;
final readonly class JobExecutionContext
{
    public function __construct(public int $jobId,public int $serverId,private string $claimToken,private string $lockToken,private JobQueueService $queue,private ServerLockService $locks,private JobStepService $steps,private JobLogService $logs){}
    /** @param list<array{key:string,name:string,weight:int}> $plan */ public function initialize(array $plan):void{$this->steps->initialize($this->jobId,$plan);}
    public function step(string $key,string $status,string $message):void{$this->heartbeat();$this->steps->transition($this->jobId,$key,$status,$message);$this->logs->append($this->jobId,$status==='failed'?'error':'info',$message,$key);}
    public function log(string $level,string $message,?string $step=null):void{$this->logs->append($this->jobId,$level,$message,$step);}
    public function heartbeat(int $leaseSeconds=120):void{$this->queue->heartbeat($this->jobId,$this->claimToken,$leaseSeconds);if(!$this->locks->renew($this->serverId,$this->jobId,$this->lockToken,$leaseSeconds))throw new JobException('The server lock lease has expired or been taken over.');}
    public function cancellationRequested():bool{return $this->queue->cancellationRequested($this->jobId);}
}
