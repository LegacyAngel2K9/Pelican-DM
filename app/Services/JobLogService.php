<?php
declare(strict_types=1);
namespace App\Services;
use App\Entities\JobException;
use App\Models\JobLogModel;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use Throwable;
final readonly class JobLogService
{
    public function __construct(private JobLogModel $logs,private BaseConnection $db,private SecretRedactionService $redactor){}
    public function append(int $jobId,string $level,string $message,?string $step=null):void{$level=in_array($level,['debug','info','warning','error'],true)?$level:'info';$this->db->transBegin();try{$r=$this->db->query('SELECT COALESCE(MAX(sequence),0) AS seq FROM job_logs WHERE job_id=? FOR UPDATE',[$jobId])->getRowArray();$seq=(int)($r['seq']??0)+1;$ok=$this->logs->insert(['job_id'=>$jobId,'sequence'=>$seq,'level'=>$level,'step_key'=>$step,'message'=>mb_substr($this->redactor->redact($message),0,65000,'UTF-8'),'created_at'=>gmdate('Y-m-d H:i:s')],true);if($ok===false||!$this->db->transCommit())throw new JobException('The job log could not be saved.');}catch(Throwable$e){$this->db->transRollback();if($e instanceof JobException)throw$e;throw new JobException('The job log could not be saved.',previous:$e);}}
    /** @return list<array<string,mixed>> */
    public function list(int $jobId, int $after = 0): array
    {
        return $this->safeRows(
            $this->logs->where('job_id', $jobId)->where('sequence >', $after)->orderBy('sequence', 'ASC')->findAll(1000),
        );
    }

    /** @return list<array<string,mixed>> */
    public function tail(int $jobId, int $limit = 500): array
    {
        $limit = max(1, min(1000, $limit));
        $rows  = $this->logs->where('job_id', $jobId)->orderBy('sequence', 'DESC')->findAll($limit);

        return array_reverse($this->safeRows($rows));
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private function safeRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $row['id']       = (int) $row['id'];
            $row['job_id']   = (int) $row['job_id'];
            $row['sequence'] = (int) $row['sequence'];
            $row['message']  = $this->redactor->redact((string) $row['message']);
        }
        unset($row);

        return $rows;
    }
}
