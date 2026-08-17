<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\JobException;
use App\Entities\NonRetryableJobException;
use App\Models\ServerComponentModel;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Throwable;

final readonly class AutomaticUpdateService
{
    private const ACTIVE = ['pending', 'scheduled', 'queued', 'running', 'retrying'];
    private const REPLACEABLE = ['pending', 'scheduled', 'queued'];

    public function __construct(
        private BaseConnection $database,
        private ServerComponentModel $components,
        private ServerService $servers,
        private ReleaseMonitorService $releaseMonitor,
        private PelicanVersionComparator $versions,
        private AutomaticUpdateSchedule $schedule,
        private PanelUpdateService $panelUpdates,
        private WingsLifecycleService $wingsUpdates,
        private WingsReleaseArtifactService $wingsReleases,
        private UpdateHistoryService $history,
        private AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function policyStateForUser(int $serverId, int $userId, string $component): array
    {
        $row = $this->ownedComponent($serverId, $userId, $component);
        $nextAt = is_string($row['auto_update_next_at'] ?? null) ? $row['auto_update_next_at'] : null;
        $nextLocal = null;
        if ($nextAt !== null) {
            try {
                $nextLocal = (new DateTimeImmutable($nextAt, new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone((string) ($row['auto_update_timezone'] ?? 'Europe/Oslo')))
                    ->format('Y-m-d H:i T');
            } catch (Throwable) {
                $nextLocal = null;
            }
        }

        return [
            'component' => $component,
            'enabled' => (bool) $row['auto_update'],
            'time' => substr((string) ($row['auto_update_time'] ?? '00:00:00'), 0, 5),
            'timezone' => (string) ($row['auto_update_timezone'] ?? 'Europe/Oslo'),
            'next_at' => $nextAt,
            'next_local' => $nextLocal,
            'last_local_date' => $row['auto_update_last_local_date'] ?? null,
        ];
    }

    public function savePolicyForUser(
        int $serverId,
        int $userId,
        string $component,
        bool $enabled,
        string $time,
        string $timezone,
        ?string $ipAddress = null,
    ): void {
        $row = $this->ownedComponent($serverId, $userId, $component);
        if (! (bool) $row['installed']) {
            throw new NonRetryableJobException('Automatic updates can only be enabled for an installed component.');
        }
        if ($enabled && ((string) ($row['status'] ?? '') === 'update_failed'
            || (string) ($row['health_status'] ?? '') === 'critical')) {
            throw new NonRetryableJobException(
                'The component requires manual recovery and a fresh status check before automatic updates can be enabled.',
            );
        }
        $time = $this->schedule->time($time);
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new NonRetryableJobException('Select a valid IANA time zone.');
        }
        $oldEnabled = (bool) $row['auto_update'];
        $oldTime = substr((string) ($row['auto_update_time'] ?? '00:00:00'), 0, 5);
        $oldTimezone = (string) ($row['auto_update_timezone'] ?? 'Europe/Oslo');
        $policyChanged = $oldEnabled !== $enabled || $oldTime !== $time || $oldTimezone !== $timezone;
        $fields = [
            'auto_update' => $enabled ? 1 : 0,
            'auto_update_time' => $time . ':00',
            'auto_update_timezone' => $timezone,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($policyChanged) {
            $fields['auto_update_last_local_date'] = null;
            $fields['auto_update_next_at'] = null;
        }
        if (! $this->components->update((int) $row['id'], $fields)) {
            throw new JobException('The automatic update policy could not be saved.');
        }
        if ($policyChanged) {
            $reason = $enabled
                ? 'The automatic update schedule changed and will be recalculated.'
                : 'The automatic update policy was disabled.';
            $this->cancelReplaceableAutomaticJob($serverId, $userId, $component, $reason);
        }
        $this->audit->record($userId, 'component.auto_update_policy_changed', 'server_component', (int) $row['id'], $ipAddress, [
            'server_id' => $serverId, 'component' => $component, 'enabled' => $enabled,
            'time' => $time, 'timezone' => $timezone,
        ]);
    }

    /** @return array{checked:int,scheduled:int,replaced:int,deduplicated:int,cancelled:int,skipped:int,failed:int,errors:list<string>} */
    public function scheduleAll(?DateTimeImmutable $nowUtc = null, bool $refreshReleases = true): array
    {
        $nowUtc ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($refreshReleases) {
            $this->releaseMonitor->checkAll();
        }
        $this->synchronizeLatestStates();
        $result = [
            'checked' => 0, 'scheduled' => 0, 'replaced' => 0, 'deduplicated' => 0,
            'cancelled' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => [],
        ];
        $rows = $this->database->table('server_components component')
            ->select('component.*, server.is_enabled, server.deployment_role')
            ->join('servers server', 'server.id = component.server_id')
            ->where('component.auto_update', 1)->where('component.installed', 1)->where('server.is_enabled', 1)
            ->orderBy('component.server_id', 'ASC')->orderBy('component.component', 'ASC')->get()->getResultArray();

        foreach ($rows as $row) {
            ++$result['checked'];
            try {
                $outcome = $this->scheduleRow($row, $nowUtc);
                ++$result[$outcome];
            } catch (Throwable $exception) {
                ++$result['failed'];
                $result['errors'][] = sprintf(
                    'Server %d %s: %s', (int) $row['server_id'], (string) $row['component'], $exception->getMessage(),
                );
            }
        }

        return $result;
    }

    public function synchronizeLatestStates(): void
    {
        $latest = $this->releaseMonitor->latestByComponent();
        $rows = $this->database->table('server_components')->where('installed', 1)->get()->getResultArray();
        $now = gmdate('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $component = (string) $row['component'];
            $latestVersion = is_array($latest[$component] ?? null) ? (string) $latest[$component]['version'] : null;
            if ($latestVersion === null) {
                continue;
            }
            $comparison = $this->versions->compare(
                is_string($row['installed_version'] ?? null) ? $row['installed_version'] : null,
                $latestVersion,
            );
            $fields = ['latest_version' => $latestVersion, 'version_checked_at' => $now, 'updated_at' => $now];
            if (! in_array((string) $row['status'], ['updating', 'update_failed'], true)) {
                $fields['status'] = $comparison === null ? 'installed_unknown_version'
                    : ($comparison < 0 ? 'update_available' : 'installed');
            }
            $this->components->update((int) $row['id'], $fields);
        }
    }

    /** @param array<string, mixed> $row */
    private function scheduleRow(array $row, DateTimeImmutable $nowUtc): string
    {
        $serverId = (int) $row['server_id'];
        $userId = (int) $row['user_id'];
        $component = (string) $row['component'];
        $target = is_string($row['latest_version'] ?? null) ? $row['latest_version'] : null;
        $installed = is_string($row['installed_version'] ?? null) ? $row['installed_version'] : null;
        $active = $this->activeUpdateJob($serverId, $userId, $component);
        if (! $this->roleAllows((string) $row['deployment_role'], $component)) {
            $cancelled = false;
            if (is_array($active) && (string) $active['trigger_type'] === 'automatic' && $this->replaceable($active)) {
                $this->cancelJob($active, 'Automatic updates were disabled because the component is not included in the server role.');
                $cancelled = true;
            }
            $this->components->update((int) $row['id'], [
                'auto_update' => 0,
                'auto_update_last_local_date' => null,
                'auto_update_next_at' => null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->audit->record($userId, 'component.auto_update_disabled_by_role', 'server_component', (int) $row['id'], null, [
                'server_id' => $serverId, 'component' => $component,
                'deployment_role' => (string) $row['deployment_role'],
            ]);

            return $cancelled ? 'cancelled' : 'skipped';
        }
        if ((string) ($row['status'] ?? '') === 'update_failed'
            || (string) ($row['health_status'] ?? '') === 'critical') {
            $this->components->update((int) $row['id'], ['auto_update_next_at' => null]);

            return is_array($active) ? 'deduplicated' : 'skipped';
        }

        if (! $this->versions->updateAvailable($installed, $target)) {
            if (is_array($active) && (string) $active['trigger_type'] === 'automatic' && $this->replaceable($active)) {
                $this->cancelJob($active, 'The component is already at the target version or newer.');
                $this->components->update((int) $row['id'], ['auto_update_next_at' => null]);

                return 'cancelled';
            }

            if (is_array($active)) {
                return 'deduplicated';
            }

            return 'skipped';
        }
        if (is_array($active)) {
            if ((string) $active['trigger_type'] !== 'automatic') {
                return 'deduplicated';
            }
            if (! $this->replaceable($active) || hash_equals((string) $active['target_version'], (string) $target)) {
                return 'deduplicated';
            }
            $this->replaceTarget($active, $row, (string) $target);

            return 'replaced';
        }

        $next = $this->schedule->next(
            $nowUtc,
            substr((string) ($row['auto_update_time'] ?? '00:00:00'), 0, 5),
            (string) ($row['auto_update_timezone'] ?? 'Europe/Oslo'),
            is_string($row['auto_update_last_local_date'] ?? null) ? $row['auto_update_last_local_date'] : null,
        );
        if ($component === 'panel') {
            $this->panelUpdates->scheduleAutomaticForUser($serverId, $userId, $next['utc']);
        } else {
            $this->wingsUpdates->scheduleAutomaticForUser($serverId, $userId, $next['utc']);
        }
        $this->components->update((int) $row['id'], [
            'target_version' => $target,
            'auto_update_last_local_date' => $next['local_date'],
            'auto_update_next_at' => $next['utc'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->audit->record($userId, 'component.auto_update_scheduled', 'server_component', (int) $row['id'], null, [
            'server_id' => $serverId, 'component' => $component, 'target_version' => $target,
            'available_at_utc' => $next['utc'], 'local_date' => $next['local_date'],
            'timezone' => (string) $row['auto_update_timezone'], 'dst_adjusted' => $next['dst_adjusted'],
        ]);

        return 'scheduled';
    }

    /** @return array<string, mixed>|null */
    private function activeUpdateJob(int $serverId, int $userId, string $component): ?array
    {
        $types = $component === 'panel' ? ['install_panel', 'update_panel'] : ['install_wings', 'update_wings'];
        $row = $this->database->table('provisioning_jobs job')
            ->select('history.id AS history_id, history.target_version, history.trigger_type, job.id AS job_id, job.status AS job_status, job.claim_token, job.payload_json')
            ->join('component_update_histories history', 'history.job_id = job.id AND history.component = ' . $this->database->escape($component), 'left')
            ->where('job.server_id', $serverId)->where('job.user_id', $userId)
            ->whereIn('job.type', $types)->whereIn('job.status', self::ACTIVE)
            ->orderBy('job.id', 'DESC')->get()->getRowArray();

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $job */
    private function replaceTarget(array $job, array $componentRow, string $target): void
    {
        $this->database->transBegin();
        try {
            $lockedJob = $this->database->query(
                'SELECT status, claim_token FROM provisioning_jobs WHERE id = ? FOR UPDATE',
                [(int) $job['job_id']],
            )->getRowArray();
            if (! is_array($lockedJob)
                || ! in_array((string) $lockedJob['status'], self::REPLACEABLE, true)
                || $lockedJob['claim_token'] !== null) {
                throw new JobException('The scheduled job started concurrently; the target was not changed.');
            }
            try {
                $payload = json_decode((string) $job['payload_json'], true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new JobException('The scheduled job has an invalid payload.', previous: $exception);
            }
            $artifact = null;
            $operation = null;
            if (isset($payload['operation_id'])) {
                $operation = $this->database->table('pelican_wings_operations')
                    ->where('id', (int) $payload['operation_id'])->get()->getRowArray();
                if (! is_array($operation)) {
                    throw new JobException('The scheduled Wings operation is missing.');
                }
                $artifact = $this->wingsReleases->latest((string) $operation['architecture']);
                if (! hash_equals($target, $artifact->version)) {
                    throw new JobException('The Wings target and release artifact do not match.');
                }
            }
            $this->history->replaceTarget((int) $job['history_id'], $target);
            $now = gmdate('Y-m-d H:i:s');
            if (is_array($operation) && $artifact !== null) {
                $updated = $this->database->table('pelican_wings_operations')->where('id', (int) $operation['id'])->update([
                    'target_release_id' => $artifact->releaseId, 'target_tag' => $artifact->tag,
                    'target_version' => $artifact->version, 'last_error' => null, 'updated_at' => $now,
                ]);
                if (! $updated) {
                    throw new JobException('The Wings operation target could not be replaced.');
                }
            }
            if (! $this->components->update((int) $componentRow['id'], [
                'target_version' => $target, 'updated_at' => $now,
            ])) {
                throw new JobException('The component target could not be replaced.');
            }
            $this->audit->record(
                (int) $componentRow['user_id'], 'component.auto_update_target_replaced',
                'server_component', (int) $componentRow['id'], null,
                [
                    'server_id' => (int) $componentRow['server_id'],
                    'component' => (string) $componentRow['component'],
                    'job_id' => (int) $job['job_id'],
                    'old_target_version' => (string) $job['target_version'],
                    'target_version' => $target,
                ],
            );
            if (! $this->database->transCommit()) {
                throw new JobException('The target replacement transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    private function cancelReplaceableAutomaticJob(int $serverId, int $userId, string $component, string $reason): void
    {
        $active = $this->activeUpdateJob($serverId, $userId, $component);
        if (is_array($active) && (string) $active['trigger_type'] === 'automatic' && $this->replaceable($active)) {
            $this->cancelJob($active, $reason);
        }
    }

    /** @param array<string, mixed> $job */
    private function cancelJob(array $job, string $reason): void
    {
        $this->database->transBegin();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $this->database->query(
                'SELECT id FROM provisioning_jobs WHERE id = ? FOR UPDATE',
                [(int) $job['job_id']],
            );
            $this->database->table('provisioning_jobs')->where('id', (int) $job['job_id'])
                ->whereIn('status', self::REPLACEABLE)->where('claim_token IS NULL', null, false)->update([
                    'status' => 'cancelled', 'finished_at' => $now, 'last_error' => $reason, 'updated_at' => $now,
                ]);
            if ($this->database->affectedRows() !== 1) {
                throw new JobException('The scheduled job started concurrently and could not be cancelled.');
            }
            $this->history->cancel((int) $job['history_id'], $reason);
            try {
                $payload = json_decode((string) $job['payload_json'], true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new JobException('The scheduled job has an invalid payload.', previous: $exception);
            }
            if (isset($payload['operation_id'])) {
                $this->database->table('pelican_wings_operations')->where('id', (int) $payload['operation_id'])
                    ->whereIn('status', ['queued', 'error'])->update([
                        'status' => 'cancelled', 'last_error' => $reason, 'updated_at' => $now,
                    ]);
            }
            if (! $this->database->transCommit()) {
                throw new JobException('The cancellation transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    /** @param array<string, mixed> $job */
    private function replaceable(array $job): bool
    {
        return in_array((string) $job['job_status'], self::REPLACEABLE, true)
            && ($job['claim_token'] ?? null) === null;
    }

    /** @return array<string, mixed> */
    private function ownedComponent(int $serverId, int $userId, string $component): array
    {
        $server = $this->servers->executionRecordForUser($serverId, $userId);
        $this->assertRole((string) ($server['deployment_role'] ?? ''), $component);
        $row = $this->components->where('server_id', $serverId)->where('user_id', $userId)
            ->where('component', $component)->first();
        if (! is_array($row)) {
            throw new NonRetryableJobException('The component must first be detected by a read-only preflight.');
        }

        return $row;
    }

    private function assertRole(string $role, string $component): void
    {
        if (! $this->roleAllows($role, $component)) {
            throw new NonRetryableJobException('The component is not included in the selected server role.');
        }
    }

    private function roleAllows(string $role, string $component): bool
    {
        $allowed = $component === 'panel' ? ['panel', 'panel_node'] : ($component === 'wings' ? ['node', 'panel_node'] : []);

        return in_array($role, $allowed, true);
    }
}
