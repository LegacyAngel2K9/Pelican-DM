<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ReleaseCheckCoordinator
{
    private const LOCK_NAME = 'pdm_release_check';
    private const SCHEDULED_ACTION = 'release.scheduled_check';

    public function __construct(
        private BaseConnection $database,
        private ReleaseMonitorService $monitor,
        private AutomaticUpdateService $automaticUpdates,
        private DailyReleaseSchedule $schedule,
        private AuditService $audit,
    ) {
    }

    /** @return array<string,mixed> */
    public function dailyState(?DateTimeImmutable $now = null): array
    {
        $window = $this->schedule->window($now);
        $today = $this->database->table('audit_logs')
            ->select('created_at')
            ->where('action', self::SCHEDULED_ACTION)
            ->where('created_at >=', $window['start_utc'])
            ->where('created_at <', $window['end_utc'])
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();
        $last = $this->database->table('audit_logs')
            ->select('created_at')
            ->where('action', self::SCHEDULED_ACTION)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $window + [
            'due'               => ! is_array($today),
            'last_scheduled_at' => is_array($last) ? (string) $last['created_at'] : null,
        ];
    }

    /** @return array<string,mixed> */
    public function run(string $trigger, ?int $actorUserId = null, ?string $ipAddress = null): array
    {
        $this->assertTrigger($trigger);

        if (! $this->acquireLock()) {
            return ['ran' => false, 'busy' => true, 'trigger' => $trigger];
        }

        try {
            return $this->runLocked($trigger, $actorUserId, $ipAddress);
        } finally {
            $this->releaseLock();
        }
    }

    /** @return array<string,mixed> */
    public function runDailyIfDue(?DateTimeImmutable $now = null): array
    {
        $state = $this->dailyState($now);
        if (! $state['due']) {
            return ['ran' => false, 'busy' => false, 'due' => false, 'schedule' => $state];
        }

        if (! $this->acquireLock()) {
            return ['ran' => false, 'busy' => true, 'due' => true, 'schedule' => $state];
        }

        try {
            // A second worker may have completed the daily check while this worker waited.
            $state = $this->dailyState($now);
            if (! $state['due']) {
                return ['ran' => false, 'busy' => false, 'due' => false, 'schedule' => $state];
            }

            return $this->runLocked('scheduled', null, null) + [
                'due'      => true,
                'schedule' => $state,
            ];
        } finally {
            $this->releaseLock();
        }
    }

    /** @return array<string,mixed> */
    private function runLocked(string $trigger, ?int $actorUserId, ?string $ipAddress): array
    {
        $results = $this->monitor->checkAll();
        $automatic = $this->automaticUpdates->scheduleAll(refreshReleases: false);
        $statuses = [];
        $hasFailures = (int) ($automatic['failed'] ?? 0) > 0;

        foreach ($results as $component => $result) {
            $status = (string) ($result['status'] ?? 'failed');
            $statuses[(string) $component] = $status;
            if (in_array($status, ['failed', 'rate_limited', 'deferred'], true)) {
                $hasFailures = true;
            }
        }

        $action = match ($trigger) {
            'manual'    => 'release.manual_check',
            'scheduled' => self::SCHEDULED_ACTION,
            'cli'       => 'release.cli_check',
        };
        $this->audit->record($actorUserId, $action, 'release_monitor', null, $ipAddress, [
            'trigger'            => $trigger,
            'component_statuses' => $statuses,
            'automatic'          => [
                'checked'      => (int) ($automatic['checked'] ?? 0),
                'scheduled'    => (int) ($automatic['scheduled'] ?? 0),
                'replaced'     => (int) ($automatic['replaced'] ?? 0),
                'deduplicated' => (int) ($automatic['deduplicated'] ?? 0),
                'failed'       => (int) ($automatic['failed'] ?? 0),
            ],
            'has_failures'       => $hasFailures,
        ]);

        return [
            'ran'          => true,
            'busy'         => false,
            'trigger'      => $trigger,
            'results'      => $results,
            'automatic'    => $automatic,
            'has_failures' => $hasFailures,
        ];
    }

    private function assertTrigger(string $trigger): void
    {
        if (! in_array($trigger, ['manual', 'scheduled', 'cli'], true)) {
            throw new InvalidArgumentException('Unknown release check trigger.');
        }
    }

    private function acquireLock(): bool
    {
        $row = $this->database->query(
            'SELECT GET_LOCK(?, 0) AS acquired',
            [self::LOCK_NAME],
        )->getRowArray();

        return is_array($row) && (int) ($row['acquired'] ?? 0) === 1;
    }

    private function releaseLock(): void
    {
        $this->database->query('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
    }
}
