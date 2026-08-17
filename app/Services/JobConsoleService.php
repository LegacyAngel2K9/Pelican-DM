<?php

declare(strict_types=1);

namespace App\Services;

final readonly class JobConsoleService
{
    private const TERMINAL_STATUSES = ['completed', 'failed', 'cancelled'];

    public function __construct(
        private JobQueueService $jobs,
        private JobStepService $steps,
        private JobLogService $logs,
    ) {
    }

    /** @return array{job:array<string,mixed>,steps:list<array<string,mixed>>,logs:list<array<string,mixed>>,cursor:int,terminal:bool,generated_at:string} */
    public function batchForViewer(int $jobId, int $viewerId, bool $canManageAll, int $after = 0): array
    {
        $after = max(0, $after);
        $job   = $this->jobs->findVisibleTo($jobId, $viewerId, $canManageAll);
        $logs  = $this->logs->list($jobId, $after);
        $cursor = $after;

        foreach ($logs as $log) {
            $cursor = max($cursor, (int) $log['sequence']);
        }

        return [
            'job'          => $this->jobSnapshot($job),
            'steps'        => $this->stepSnapshots($this->steps->list($jobId)),
            'logs'         => $logs,
            'cursor'       => $cursor,
            'terminal'     => in_array((string) $job['status'], self::TERMINAL_STATUSES, true),
            'generated_at' => gmdate('c'),
        ];
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    private function jobSnapshot(array $job): array
    {
        return array_intersect_key($job, array_flip([
            'id', 'server_id', 'type', 'status', 'progress_percent', 'attempts', 'max_attempts',
            'available_at', 'claimed_by', 'heartbeat_at', 'cancel_requested_at', 'started_at',
            'finished_at', 'last_error', 'created_at', 'updated_at',
        ]));
    }

    /** @param list<array<string,mixed>> $steps @return list<array<string,mixed>> */
    private function stepSnapshots(array $steps): array
    {
        return array_values(array_map(
            static fn (array $step): array => array_intersect_key($step, array_flip([
                'step_key', 'name', 'sequence', 'progress_weight', 'status', 'message',
                'started_at', 'finished_at',
            ])),
            $steps,
        ));
    }
}
