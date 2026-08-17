<?php
declare(strict_types=1);
namespace App\Services;
use App\Jobs\WorkerIdentity;
use App\Entities\JobException;
use App\Entities\JobNotFoundException;
use App\Models\ProvisioningJobModel;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use JsonException;
use Throwable;
final readonly class JobQueueService
{
    private const ACTIVE=['pending','scheduled','queued','running','retrying'];
    public function __construct(private ProvisioningJobModel $jobs,private BaseConnection $db,private SecretRedactionService $redactor,private AuditService $audit){}
    public function enqueuePreflight(int $userId,int $serverId,?string $ip=null): int
    {
        $this->db->transBegin();
        try {
            $server=$this->db->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE',[$serverId,$userId])->getRowArray();
            if(!is_array($server)) throw new JobException('The server does not exist or does not belong to your account.');
            $existing=$this->jobs->where('user_id',$userId)->where('server_id',$serverId)->where('type','preflight')->whereIn('status',self::ACTIVE)->orderBy('id','DESC')->first();
            if(is_array($existing)){ $this->db->transCommit(); return (int)$existing['id']; }
            $now=gmdate('Y-m-d H:i:s');
            $id=$this->jobs->insert(['user_id'=>$userId,'server_id'=>$serverId,'type'=>'preflight','status'=>'queued','payload_json'=>'{}','available_at'=>$now,'max_attempts'=>3],true);
            if($id===false) throw new JobException('The preflight job could not be created.');
            $id=(int)$id; $this->audit->record($userId,'job.queued','provisioning_job',$id,$ip,['type'=>'preflight','server_id'=>$serverId]);
            if(!$this->db->transCommit()) throw new JobException('The job transaction failed.'); return $id;
        } catch(Throwable $e){$this->db->transRollback(); if($e instanceof JobException) throw $e; throw new JobException('The preflight job could not be created.',previous:$e);}
    }
    public function enqueueStatusRefresh(int $userId, int $serverId, ?string $ip = null): int
    {
        $this->db->transBegin();
        try {
            $server = $this->db->query(
                'SELECT id FROM servers WHERE id = ? AND user_id = ? AND is_enabled = 1 FOR UPDATE',
                [$serverId, $userId],
            )->getRowArray();
            if (! is_array($server)) {
                throw new JobException('The server does not exist, is disabled, or does not belong to the account.');
            }
            $existing = $this->jobs->where('user_id', $userId)->where('server_id', $serverId)
                ->where('type', 'refresh_status')->whereIn('status', self::ACTIVE)->orderBy('id', 'DESC')->first();
            if (is_array($existing)) {
                $this->db->transCommit();

                return (int) $existing['id'];
            }
            $jobId = $this->jobs->insert([
                'user_id' => $userId,
                'server_id' => $serverId,
                'type' => 'refresh_status',
                'status' => 'queued',
                'payload_json' => '{}',
                'available_at' => gmdate('Y-m-d H:i:s'),
                'max_attempts' => 3,
            ], true);
            if ($jobId === false) {
                throw new JobException('The status refresh could not be queued.');
            }
            $jobId = (int) $jobId;
            $this->audit->record($userId, 'job.queued', 'provisioning_job', $jobId, $ip, [
                'type' => 'refresh_status', 'server_id' => $serverId,
            ]);
            if (! $this->db->transCommit()) {
                throw new JobException('The status job transaction failed.');
            }

            return $jobId;
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception instanceof JobException
                ? $exception
                : new JobException('The status refresh could not be queued.', previous: $exception);
        }
    }
    /** @param array<string,mixed> $payload */
    public function enqueuePanelInstallation(int $userId,int $serverId,array $payload,?string $ip=null): int
    {
        $this->db->transBegin();
        try {
            $server=$this->db->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE',[$serverId,$userId])->getRowArray();
            if(!is_array($server)) throw new JobException('The server does not exist or does not belong to your account.');
            $existing=$this->jobs->where('user_id',$userId)->where('server_id',$serverId)->where('type','install_panel')->whereIn('status',self::ACTIVE)->orderBy('id','DESC')->first();
            if(is_array($existing)){ $this->db->transCommit(); return (int)$existing['id']; }
            try{$encoded=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}catch(JsonException $e){throw new JobException('The Panel job payload could not be encoded.',previous:$e);}
            $now=gmdate('Y-m-d H:i:s');
            $id=$this->jobs->insert(['user_id'=>$userId,'server_id'=>$serverId,'type'=>'install_panel','status'=>'queued','payload_json'=>$encoded,'available_at'=>$now,'max_attempts'=>3],true);
            if($id===false) throw new JobException('The Panel installation could not be queued.');
            $id=(int)$id;$this->audit->record($userId,'job.queued','provisioning_job',$id,$ip,['type'=>'install_panel','server_id'=>$serverId,'target_version'=>$payload['target_version']??null]);
            if(!$this->db->transCommit()) throw new JobException('The job transaction failed.');return $id;
        }catch(Throwable $e){$this->db->transRollback();if($e instanceof JobException)throw $e;throw new JobException('The Panel installation could not be queued.',previous:$e);}
    }
    public function enqueueNodeCreation(int $userId, int $serverId, int $deploymentId, ?string $ip = null): int
    {
        $this->db->transBegin();
        try {
            $server = $this->db->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE', [$serverId, $userId])->getRowArray();
            if (! is_array($server)) {
                throw new JobException('The server does not exist or does not belong to your account.');
            }

            $deployment = $this->db->table('pelican_node_deployments')
                ->where('id', $deploymentId)->where('server_id', $serverId)->where('user_id', $userId)->get()->getRowArray();
            if (! is_array($deployment)) {
                throw new JobException('The node plan does not exist or does not belong to your account.');
            }

            $existing = $this->jobs->where('user_id', $userId)->where('server_id', $serverId)
                ->where('type', 'create_node')->whereIn('status', self::ACTIVE)->orderBy('id', 'DESC')->first();
            if (is_array($existing)) {
                $this->db->transCommit();

                return (int) $existing['id'];
            }

            $payload = json_encode(['schema' => 1, 'deployment_id' => $deploymentId], JSON_THROW_ON_ERROR);
            $now = gmdate('Y-m-d H:i:s');
            $jobId = $this->jobs->insert([
                'user_id' => $userId, 'server_id' => $serverId, 'type' => 'create_node', 'status' => 'queued',
                'payload_json' => $payload, 'available_at' => $now, 'max_attempts' => 3,
            ], true);
            if ($jobId === false) {
                throw new JobException('Node creation could not be queued.');
            }

            $jobId = (int) $jobId;
            $this->audit->record($userId, 'job.queued', 'provisioning_job', $jobId, $ip, [
                'type' => 'create_node', 'server_id' => $serverId, 'deployment_id' => $deploymentId,
            ]);
            if (! $this->db->transCommit()) {
                throw new JobException('The node job transaction failed.');
            }

            return $jobId;
        } catch (Throwable $e) {
            $this->db->transRollback();
            if ($e instanceof JobException) {
                throw $e;
            }

            throw new JobException('Node creation could not be queued.', previous: $e);
        }
    }
    public function enqueueWingsOperation(
        int $userId,
        int $serverId,
        int $operationId,
        string $operation,
        ?string $ip = null,
        ?string $availableAt = null,
    ): int
    {
        if (! in_array($operation, ['install', 'update'], true)) {
            throw new JobException('Invalid Wings operation.');
        }
        $type = $operation === 'install' ? 'install_wings' : 'update_wings';
        $this->db->transBegin();
        try {
            $server = $this->db->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE', [$serverId, $userId])->getRowArray();
            if (! is_array($server)) {
                throw new JobException('The server does not exist or does not belong to your account.');
            }
            $operationRow = $this->db->table('pelican_wings_operations')->where([
                'id' => $operationId, 'server_id' => $serverId, 'user_id' => $userId, 'operation' => $operation,
            ])->get()->getRowArray();
            if (! is_array($operationRow)) {
                throw new JobException('The Wings operation does not exist or does not belong to your account.');
            }
            $existing = $this->jobs->where('user_id', $userId)->where('server_id', $serverId)
                ->whereIn('type', ['install_wings', 'update_wings'])->whereIn('status', self::ACTIVE)
                ->orderBy('id', 'DESC')->first();
            if (is_array($existing)) {
                $this->db->transCommit();

                return (int) $existing['id'];
            }
            $payload = json_encode(['schema' => 1, 'operation_id' => $operationId], JSON_THROW_ON_ERROR);
            $now = gmdate('Y-m-d H:i:s');
            $availableAt = $this->scheduledAt($availableAt, $now);
            $jobId = $this->jobs->insert([
                'user_id' => $userId, 'server_id' => $serverId, 'type' => $type,
                'status' => $availableAt === $now ? 'queued' : 'scheduled',
                'payload_json' => $payload, 'available_at' => $availableAt, 'max_attempts' => 3,
            ], true);
            if ($jobId === false) {
                throw new JobException('The Wings operation could not be queued.');
            }
            $jobId = (int) $jobId;
            $this->audit->record($userId, 'job.queued', 'provisioning_job', $jobId, $ip, [
                'type' => $type, 'server_id' => $serverId, 'wings_operation_id' => $operationId,
            ]);
            if (! $this->db->transCommit()) {
                throw new JobException('The Wings job transaction failed.');
            }

            return $jobId;
        } catch (Throwable $exception) {
            $this->db->transRollback();
            if ($exception instanceof JobException) {
                throw $exception;
            }

            throw new JobException('The Wings operation could not be queued.', previous: $exception);
        }
    }
    public function enqueuePanelUpdate(
        int $userId,
        int $serverId,
        int $historyId,
        ?string $ip = null,
        ?string $availableAt = null,
    ): int
    {
        $this->db->transBegin();
        try {
            $server = $this->db->query(
                'SELECT id FROM servers WHERE id = ? AND user_id = ? AND is_enabled = 1 FOR UPDATE',
                [$serverId, $userId],
            )->getRowArray();
            $history = $this->db->table('component_update_histories')->where([
                'id' => $historyId, 'server_id' => $serverId, 'user_id' => $userId, 'component' => 'panel',
            ])->get()->getRowArray();
            if (! is_array($server) || ! is_array($history) || (string) $history['status'] !== 'queued') {
                throw new JobException('The Panel update does not exist, is disabled, or does not belong to the account.');
            }
            $existing = $this->jobs->where('user_id', $userId)->where('server_id', $serverId)
                ->whereIn('type', ['install_panel', 'update_panel'])->whereIn('status', self::ACTIVE)->orderBy('id', 'DESC')->first();
            if (is_array($existing)) {
                throw new JobException('A Panel update is already active for this server.');
            }
            $payload = json_encode(['schema' => 1, 'history_id' => $historyId], JSON_THROW_ON_ERROR);
            $now = gmdate('Y-m-d H:i:s');
            $availableAt = $this->scheduledAt($availableAt, $now);
            $jobId = $this->jobs->insert([
                'user_id' => $userId, 'server_id' => $serverId, 'type' => 'update_panel',
                'status' => $availableAt === $now ? 'queued' : 'scheduled',
                'payload_json' => $payload, 'available_at' => $availableAt, 'max_attempts' => 3,
            ], true);
            if ($jobId === false) {
                throw new JobException('The Panel update could not be queued.');
            }
            $jobId = (int) $jobId;
            $this->audit->record($userId, 'job.queued', 'provisioning_job', $jobId, $ip, [
                'type' => 'update_panel', 'server_id' => $serverId, 'history_id' => $historyId,
                'target_version' => $history['target_version'],
            ]);
            if (! $this->db->transCommit()) {
                throw new JobException('The Panel update transaction failed.');
            }

            return $jobId;
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception instanceof JobException
                ? $exception
                : new JobException('The Panel update could not be queued.', previous: $exception);
        }
    }
    public function enqueueDnsOperation(int $userId, int $serverId, int $operationId, ?string $ip = null): int
    {
        return $this->enqueuePhaseElevenJob(
            $userId, $serverId, 'configure_dns', ['schema' => 1, 'operation_id' => $operationId], $ip,
            function () use ($operationId, $serverId, $userId): bool {
                return $this->db->table('dns_operations')->where([
                    'id' => $operationId, 'server_id' => $serverId, 'user_id' => $userId,
                ])->countAllResults() === 1;
            },
        );
    }
    public function enqueueSslConfiguration(
        int $userId,
        int $serverId,
        string $acmeEmail,
        string $domain,
        bool $verifyRenewal,
        ?string $ip = null,
    ): int
    {
        return $this->enqueuePhaseElevenJob(
            $userId, $serverId, 'configure_ssl', [
                'schema' => 1,
                'acme_email' => $acmeEmail,
                'domain' => $domain,
                'verify_renewal' => $verifyRenewal,
            ], $ip,
            static fn (): bool => true,
        );
    }
    /** @param array<string,mixed> $payload @param callable():bool $validate */
    private function enqueuePhaseElevenJob(
        int $userId, int $serverId, string $type, array $payload, ?string $ip, callable $validate,
    ): int {
        $this->db->transBegin();
        try {
            $server = $this->db->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE', [$serverId, $userId])->getRowArray();
            if (! is_array($server) || ! $validate()) {
                throw new JobException('The DNS/SSL operation does not exist or does not belong to your account.');
            }
            $existing = $this->jobs->where('user_id', $userId)->where('server_id', $serverId)
                ->where('type', $type)->whereIn('status', self::ACTIVE)->orderBy('id', 'DESC')->first();
            if (is_array($existing)) {
                $this->db->transCommit();
                return (int) $existing['id'];
            }
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $jobId = $this->jobs->insert([
                'user_id' => $userId, 'server_id' => $serverId, 'type' => $type, 'status' => 'queued',
                'payload_json' => $encoded, 'available_at' => gmdate('Y-m-d H:i:s'), 'max_attempts' => 3,
            ], true);
            if ($jobId === false) {
                throw new JobException('The DNS/SSL job could not be queued.');
            }
            $jobId = (int) $jobId;
            $this->audit->record($userId, 'job.queued', 'provisioning_job', $jobId, $ip, [
                'type' => $type, 'server_id' => $serverId,
            ]);
            if (! $this->db->transCommit()) {
                throw new JobException('The DNS/SSL job transaction failed.');
            }
            return $jobId;
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception instanceof JobException ? $exception : new JobException('The DNS/SSL job could not be queued.', previous: $exception);
        }
    }
    /** @return list<array<string,mixed>> */
    public function listForUser(int $userId): array { return $this->listVisibleTo($userId, false); }
    /** @return list<array<string,mixed>> */
    public function listVisibleTo(int $viewerId, bool $canManageAll = false): array
    {
        if (! $canManageAll) {
            $this->jobs->where('user_id', $viewerId);
        }

        return array_values(array_map(
            fn (array $row): array => $this->safe($row),
            array_filter($this->jobs->orderBy('id', 'DESC')->findAll(100), 'is_array'),
        ));
    }
    /** @return array<string,mixed> */
    public function findForUser(int $id,int $userId): array { return $this->findVisibleTo($id, $userId, false); }
    /** @return array<string,mixed> */
    public function findVisibleTo(int $id, int $viewerId, bool $canManageAll = false): array
    {
        $this->jobs->where('id', $id);
        if (! $canManageAll) {
            $this->jobs->where('user_id', $viewerId);
        }

        $row = $this->jobs->first();
        if (! is_array($row)) {
            throw new JobNotFoundException();
        }

        return $this->safe($row);
    }
    /** @return array<string,mixed>|null */
    public function claimNext(string $worker,int $leaseSeconds=120): ?array
    {
        $this->recoverExpiredClaims(); $now=gmdate('Y-m-d H:i:s'); $expires=gmdate('Y-m-d H:i:s',time()+$leaseSeconds); $token=bin2hex(random_bytes(32));
        $this->db->query("UPDATE provisioning_jobs SET claimed_by=?,claim_token=?,claimed_at=?,claim_expires_at=?,heartbeat_at=?,updated_at=? WHERE status IN ('pending','scheduled','queued','retrying') AND available_at<=? AND claim_token IS NULL AND cancel_requested_at IS NULL ORDER BY priority DESC,available_at ASC,id ASC LIMIT 1",[$worker,$token,$now,$expires,$now,$now,$now]);
        if($this->db->affectedRows()!==1)return null; $r=$this->jobs->where('claim_token',$token)->first(); return is_array($r)?$r:null;
    }
    public function markStarted(int $id,string $token): void { $now=gmdate('Y-m-d H:i:s'); $this->guardedUpdate($id,$token,['status'=>'running','attempts'=>new \CodeIgniter\Database\RawSql('attempts + 1'),'started_at'=>new \CodeIgniter\Database\RawSql('COALESCE(started_at, '.$this->db->escape($now).')'),'heartbeat_at'=>$now]); }
    public function heartbeat(int $id,string $token,int $leaseSeconds=120): void { $this->guardedUpdate($id,$token,['heartbeat_at'=>gmdate('Y-m-d H:i:s'),'claim_expires_at'=>gmdate('Y-m-d H:i:s',time()+$leaseSeconds)]); }
    public function complete(int $id,string $token): void { $this->guardedUpdate($id,$token,['status'=>'completed','progress_percent'=>100,'finished_at'=>gmdate('Y-m-d H:i:s'),'last_error'=>null,'claim_token'=>null,'claimed_by'=>null,'claim_expires_at'=>null]); }
    public function cancel(int $id,string $token): void { $this->guardedUpdate($id,$token,['status'=>'cancelled','finished_at'=>gmdate('Y-m-d H:i:s'),'claim_token'=>null,'claimed_by'=>null,'claim_expires_at'=>null]); }
    public function failOrRetry(array $job,string $token,string $error,bool $retryable): void
    {
        $attempts=(int)$job['attempts']+1; $error=mb_substr($this->redactor->redact($error),0,4000,'UTF-8');
        if($retryable&&$attempts<(int)$job['max_attempts']){$delay=min(900,30*(2**max(0,$attempts-1)));$this->guardedUpdate((int)$job['id'],$token,['status'=>'retrying','available_at'=>gmdate('Y-m-d H:i:s',time()+$delay),'last_error'=>$error,'claim_token'=>null,'claimed_by'=>null,'claim_expires_at'=>null]);return;}
        $this->guardedUpdate((int)$job['id'],$token,['status'=>'failed','last_error'=>$error,'finished_at'=>gmdate('Y-m-d H:i:s'),'claim_token'=>null,'claimed_by'=>null,'claim_expires_at'=>null]);
    }
    public function releaseForLockContention(int $id,string $token): void { $this->guardedUpdate($id,$token,['status'=>'retrying','available_at'=>gmdate('Y-m-d H:i:s',time()+10),'claim_token'=>null,'claimed_by'=>null,'claim_expires_at'=>null]); }
    public function cancellationRequested(int $id): bool { return $this->db->table('provisioning_jobs')->where('id',$id)->where('cancel_requested_at IS NOT NULL',null,false)->countAllResults()>0; }
    public function requestCancellation(int $id,int $userId,?string $ip=null,bool $canManageAll=false): void
    {
        $this->jobs->where('id', $id);
        if (! $canManageAll) {
            $this->jobs->where('user_id', $userId);
        }
        $r=$this->jobs->first(); if(!is_array($r))throw new JobNotFoundException(); if(in_array($r['status'],['completed','failed','cancelled'],true))throw new JobException('The job has already finished.');
        $now=gmdate('Y-m-d H:i:s'); $fields=['cancel_requested_at'=>$now]; if($r['status']!=='running'&&$r['claim_token']===null)$fields+=['status'=>'cancelled','finished_at'=>$now]; $this->jobs->update($id,$fields); $this->audit->record($userId,'job.cancellation_requested','provisioning_job',$id,$ip);
    }
    public function recoverExpiredClaims(): void { $now=gmdate('Y-m-d H:i:s'); $this->db->query("UPDATE provisioning_jobs SET status=IF(cancel_requested_at IS NULL,'retrying','cancelled'),available_at=?,claim_token=NULL,claimed_by=NULL,claim_expires_at=NULL,finished_at=IF(cancel_requested_at IS NULL,finished_at,?),updated_at=? WHERE claim_token IS NOT NULL AND claim_expires_at<?",[$now,$now,$now,$now]); }
    private function scheduledAt(?string $availableAt, string $now): string
    {
        if ($availableAt === null) {
            return $now;
        }
        $availableAt = trim($availableAt);
        if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $availableAt) !== 1 || $availableAt <= $now) {
            throw new JobException('The scheduled update time must be a future UTC timestamp.');
        }

        return $availableAt;
    }
    /** @param array<string,mixed> $fields */
    private function guardedUpdate(int $id,string $token,array $fields): void { $this->jobs->where('id',$id)->where('claim_token',$token); if(!$this->jobs->update(null,$fields))throw new JobException('The job lease has expired or been taken over.');$owned=$this->db->table('provisioning_jobs')->where('id',$id)->where('claim_token',$token)->countAllResults()===1;if(!$owned&&!array_key_exists('claim_token',$fields))throw new JobException('The job lease has expired or been taken over.'); }
    /** @return array<string,mixed> */
    private function safe(array $r): array { unset($r['payload_json'],$r['claim_token']); $r['id']=(int)$r['id'];$r['user_id']=(int)$r['user_id'];$r['server_id']=(int)$r['server_id'];$r['attempts']=(int)$r['attempts'];$r['max_attempts']=(int)$r['max_attempts'];$r['progress_percent']=(float)$r['progress_percent'];$r['claimed_by']=WorkerIdentity::display($r['claimed_by']??null);return $r; }
}
