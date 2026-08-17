<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\JobException;
use App\Models\ComponentUpdateHistoryModel;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;

final readonly class UpdateHistoryService
{
    private const COMPONENTS = ['panel', 'wings'];
    private const TRIGGERS = ['automatic', 'manual', 'administrator', 'installer'];

    public function __construct(
        private ComponentUpdateHistoryModel $histories,
        private BaseConnection $database,
        private SecretRedactionService $redactor,
    ) {
    }

    public function createQueued(
        int $userId,
        int $serverId,
        string $component,
        ?string $oldVersion,
        string $targetVersion,
        string $trigger,
    ): int {
        $this->validate($component, $targetVersion, $trigger);
        $historyId = $this->histories->insert([
            'user_id' => $userId,
            'server_id' => $serverId,
            'component' => $component,
            'old_version' => $this->version($oldVersion),
            'target_version' => $this->version($targetVersion),
            'trigger_type' => $trigger,
            'status' => 'queued',
        ], true);
        if ($historyId === false) {
            throw new JobException('The update history record could not be created.');
        }

        return (int) $historyId;
    }

    public function attachJob(int $historyId, int $jobId): void
    {
        if (! $this->histories->update($historyId, ['job_id' => $jobId])) {
            throw new JobException('The update history record could not be linked to the job.');
        }
    }

    /** @return array<string, mixed> */
    public function ensureForJob(
        int $jobId,
        int $userId,
        int $serverId,
        string $component,
        ?string $oldVersion,
        string $targetVersion,
        string $trigger = 'manual',
    ): array {
        $row = $this->histories->where('job_id', $jobId)->first();
        if (is_array($row)) {
            return $row;
        }
        $historyId = $this->createQueued($userId, $serverId, $component, $oldVersion, $targetVersion, $trigger);
        $this->attachJob($historyId, $jobId);

        return $this->requiredForJob($jobId, $userId, $serverId, $component);
    }

    /** @return array<string, mixed> */
    public function requiredForJob(int $jobId, int $userId, int $serverId, string $component): array
    {
        $row = $this->histories->where('job_id', $jobId)->where('user_id', $userId)
            ->where('server_id', $serverId)->where('component', $component)->first();
        if (! is_array($row)) {
            throw new JobException('The update history record is missing or does not belong to the job.');
        }

        return $row;
    }

    public function markRunning(int $historyId, ?string $oldVersion, string $targetVersion, ?string $backupPath = null): void
    {
        $fields = [
            'status' => 'running',
            'old_version' => $this->version($oldVersion),
            'target_version' => $this->version($targetVersion),
            'started_at' => gmdate('Y-m-d H:i:s'),
            'finished_at' => null,
            'last_error' => null,
        ];
        if ($backupPath !== null) {
            $fields['backup_path'] = mb_substr($backupPath, 0, 512, 'UTF-8');
        }
        if (! $this->histories->update($historyId, $fields)) {
            throw new JobException('The update history record could not be started.');
        }
    }

    public function setBackupPath(int $historyId, string $backupPath): void
    {
        if (! $this->histories->update($historyId, ['backup_path' => mb_substr($backupPath, 0, 512, 'UTF-8')])) {
            throw new JobException('The backup reference could not be saved.');
        }
    }

    public function replaceTarget(int $historyId, string $targetVersion): void
    {
        $targetVersion = $this->version($targetVersion);
        if ($targetVersion === null) {
            throw new JobException('The update target could not be replaced before execution.');
        }
        $this->database->table('component_update_histories')->where('id', $historyId)
            ->where('status', 'queued')->update([
                'target_version' => $targetVersion,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        if ($this->database->affectedRows() !== 1) {
            throw new JobException('The update target could not be replaced before execution.');
        }
    }

    public function defer(int $historyId, string $error): void
    {
        if (! $this->histories->update($historyId, [
            'status' => 'queued',
            'finished_at' => null,
            'last_error' => mb_substr($this->redactor->redact($error), 0, 4_000, 'UTF-8'),
        ])) {
            throw new JobException('The update history record could not be deferred for retry.');
        }
    }

    public function cancel(int $historyId, string $reason): void
    {
        if (! $this->histories->update($historyId, [
            'status' => 'cancelled',
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'last_error' => mb_substr($this->redactor->redact($reason), 0, 4_000, 'UTF-8'),
        ])) {
            throw new JobException('The update history record could not be cancelled.');
        }
    }

    public function complete(int $historyId, string $finalVersion): void
    {
        $row = $this->histories->find($historyId);
        $finalVersion = $this->version($finalVersion);
        if (! is_array($row) || $finalVersion === null
            || ! hash_equals((string) $row['target_version'], $finalVersion)) {
            throw new JobException('The actual final version does not match the update target.');
        }
        if (! $this->histories->update($historyId, [
            'status' => 'completed',
            'final_detected_version' => $finalVersion,
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'last_error' => null,
        ])) {
            throw new JobException('The update history record could not be completed.');
        }
    }

    public function fail(int $historyId, string $error, ?string $finalVersion = null): void
    {
        $this->histories->update($historyId, [
            'status' => 'failed',
            'final_detected_version' => $this->version($finalVersion),
            'finished_at' => gmdate('Y-m-d H:i:s'),
            'last_error' => mb_substr($this->redactor->redact($error), 0, 4_000, 'UTF-8'),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $serverId, int $userId, int $limit = 25): array
    {
        $rows = $this->database->table('component_update_histories history')
            ->select('history.*, job.status AS job_status, job.started_at AS job_started_at, job.finished_at AS job_finished_at')
            ->join('provisioning_jobs job', 'job.id = history.job_id', 'left')
            ->where('history.server_id', $serverId)->where('history.user_id', $userId)
            ->orderBy('history.id', 'DESC')->limit(max(1, min(100, $limit)))->get()->getResultArray();

        return array_values(array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['job_id'] = $row['job_id'] === null ? null : (int) $row['job_id'];
            $historyStatus = (string) $row['status'];
            $jobStatus = is_string($row['job_status'] ?? null) ? $row['job_status'] : null;
            if ($historyStatus === 'completed') {
                $row['effective_status'] = 'completed';
            } elseif (in_array($jobStatus, ['failed', 'cancelled'], true)) {
                $row['effective_status'] = $jobStatus;
            } elseif ($historyStatus === 'queued' && in_array($jobStatus, ['running', 'retrying'], true)) {
                $row['effective_status'] = $jobStatus;
            } else {
                $row['effective_status'] = $historyStatus;
            }
            $started = $row['job_started_at'] ?? $row['started_at'];
            $finished = $row['job_finished_at'] ?? $row['finished_at'];
            $row['effective_started_at'] = $started;
            $row['effective_finished_at'] = $finished;
            $row['duration_seconds'] = is_string($started) && is_string($finished)
                ? max(0, strtotime($finished . ' UTC') - strtotime($started . ' UTC'))
                : null;

            return $row;
        }, $rows));
    }

    private function validate(string $component, string $targetVersion, string $trigger): void
    {
        if (! in_array($component, self::COMPONENTS, true)
            || ! in_array($trigger, self::TRIGGERS, true)
            || $this->version($targetVersion) === null) {
            throw new JobException('The update history record contains invalid fields.');
        }
    }

    private function version(?string $version): ?string
    {
        if ($version === null) {
            return null;
        }
        $version = preg_replace('/\Av(?=\d)/i', '', trim($version)) ?? '';
        if ($version === '' || strlen($version) > 191 || preg_match('/\A[0-9A-Za-z][0-9A-Za-z.+() _-]*\z/', $version) !== 1) {
            throw new JobException('The update version has an invalid format.');
        }

        return $version;
    }
}
