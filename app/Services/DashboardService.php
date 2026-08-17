<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Builds the tenant-scoped, read-only operations overview used by the UI.
 */
final readonly class DashboardService
{
    private const ACTIVE_JOB_STATUSES = ['queued', 'running', 'retrying', 'scheduled', 'pending'];

    public function __construct(private BaseConnection $database)
    {
    }

    /** @return array{metrics:array<string,int>,servers:list<array<string,mixed>>,recent_jobs:list<array<string,mixed>>,recent_updates:list<array<string,mixed>>} */
    public function overviewForUser(int $userId): array
    {
        $serverRows = $this->database->table('servers server')
            ->select('server.id, server.name, server.host, server.ssh_port, server.deployment_role, server.status, server.is_enabled, server.ssh_status, server.last_ssh_check_at, server.preflight_status, server.last_preflight_at, server.detected_os, server.detected_os_version')
            ->select('domain.domain')
            ->select('runtime.overall_health, runtime.ssh_health, runtime.panel_health, runtime.wings_health, runtime.docker_installed, runtime.docker_version, runtime.docker_service_status, runtime.docker_engine_status, runtime.docker_health, runtime.ssl_earliest_expiry, runtime.ssl_health, runtime.memory_total_bytes, runtime.memory_used_bytes, runtime.memory_usage_percent, runtime.memory_health, runtime.disk_total_bytes, runtime.disk_used_bytes, runtime.disk_usage_percent, runtime.disk_mount_point, runtime.disk_health, runtime.observed_at')
            ->join('server_domains domain', "domain.server_id = server.id AND domain.role = 'primary'", 'left')
            ->join('server_runtime_statuses runtime', 'runtime.server_id = server.id AND runtime.user_id = server.user_id', 'left')
            ->where('server.user_id', $userId)
            ->orderBy('server.name', 'ASC')
            ->get()
            ->getResultArray();

        $serverIds = array_values(array_map(static fn (array $row): int => (int) $row['id'], $serverRows));
        $components = $this->componentsByServer($userId, $serverIds);
        $allocations = $this->allocationsByServer($userId, $serverIds);
        $servers = [];
        $online = 0;
        $offline = 0;
        $unknown = 0;
        $serversWithUpdates = 0;

        foreach ($serverRows as $row) {
            $serverId = (int) $row['id'];
            $role = (string) ($row['deployment_role'] ?? 'unassigned');
            $sshHealth = $this->health($row['ssh_health'] ?? null);
            if ($sshHealth === 'healthy') {
                ++$online;
            } elseif ($sshHealth === 'critical') {
                ++$offline;
            } else {
                ++$unknown;
            }

            $relevantComponents = [];
            foreach (self::componentsForRole($role) as $componentName) {
                $relevantComponents[$componentName] = $components[$serverId][$componentName] ?? null;
            }
            if (array_filter($relevantComponents, static fn (?array $component): bool => ($component['status'] ?? null) === 'update_available') !== []) {
                ++$serversWithUpdates;
            }

            $memoryTotal = $this->nullableInt($row['memory_total_bytes'] ?? null);
            $diskTotal = $this->nullableInt($row['disk_total_bytes'] ?? null);
            $allocation = $allocations[$serverId] ?? null;
            $memoryAllocated = is_array($allocation) ? ((int) $allocation['memory_limit_mb'] * 1_048_576) : null;
            $diskAllocated = is_array($allocation) ? ((int) $allocation['disk_limit_mb'] * 1_048_576) : null;

            $servers[] = [
                'id'                       => $serverId,
                'name'                     => (string) $row['name'],
                'host'                     => (string) $row['host'],
                'ssh_port'                 => (int) $row['ssh_port'],
                'domain'                   => $row['domain'] === null ? null : (string) $row['domain'],
                'deployment_role'          => $role,
                'deployment_role_label'    => ServerService::DEPLOYMENT_ROLES[$role] ?? 'Not selected',
                'status'                   => (string) $row['status'],
                'is_enabled'               => (bool) $row['is_enabled'],
                'ssh_status'               => (string) $row['ssh_status'],
                'preflight_status'         => (string) $row['preflight_status'],
                'detected_os'              => $row['detected_os'] === null ? null : (string) $row['detected_os'],
                'detected_os_version'      => $row['detected_os_version'] === null ? null : (string) $row['detected_os_version'],
                'last_ssh_check_at'        => $row['last_ssh_check_at'] === null ? null : (string) $row['last_ssh_check_at'],
                'last_preflight_at'        => $row['last_preflight_at'] === null ? null : (string) $row['last_preflight_at'],
                'overall_health'           => $this->health($row['overall_health'] ?? null),
                'ssh_health'               => $sshHealth,
                'panel_health'             => $this->health($row['panel_health'] ?? null),
                'wings_health'             => $this->health($row['wings_health'] ?? null),
                'docker_installed'         => (bool) ($row['docker_installed'] ?? false),
                'docker_version'           => $row['docker_version'] === null ? null : (string) $row['docker_version'],
                'docker_service_status'    => (string) ($row['docker_service_status'] ?? 'unknown'),
                'docker_engine_status'     => (string) ($row['docker_engine_status'] ?? 'unknown'),
                'docker_health'            => $this->health($row['docker_health'] ?? null),
                'ssl_health'               => $this->health($row['ssl_health'] ?? null),
                'ssl_earliest_expiry'      => $row['ssl_earliest_expiry'] === null ? null : (string) $row['ssl_earliest_expiry'],
                'memory_total_bytes'       => $memoryTotal,
                'memory_used_bytes'        => $this->nullableInt($row['memory_used_bytes'] ?? null),
                'memory_usage_percent'     => $this->nullableFloat($row['memory_usage_percent'] ?? null),
                'memory_health'            => $this->health($row['memory_health'] ?? null),
                'memory_allocated_bytes'   => $memoryAllocated,
                'disk_total_bytes'         => $diskTotal,
                'disk_used_bytes'          => $this->nullableInt($row['disk_used_bytes'] ?? null),
                'disk_usage_percent'       => $this->nullableFloat($row['disk_usage_percent'] ?? null),
                'disk_health'              => $this->health($row['disk_health'] ?? null),
                'disk_allocated_bytes'     => $diskAllocated,
                'allocation_managed'       => is_array($allocation),
                'observed_at'              => $row['observed_at'] === null ? null : (string) $row['observed_at'],
                'components'               => $relevantComponents,
                'has_update'               => array_filter($relevantComponents, static fn (?array $component): bool => ($component['status'] ?? null) === 'update_available') !== [],
            ];
        }

        return [
            'metrics' => [
                'total_servers'   => count($servers),
                'online'          => $online,
                'offline'         => $offline,
                'unknown'         => $unknown,
                'update_available'=> $serversWithUpdates,
                'running_jobs'    => $this->jobCount($userId, self::ACTIVE_JOB_STATUSES),
                'failed_jobs'     => $this->jobCount($userId, ['failed']),
            ],
            'servers'        => $servers,
            'recent_jobs'    => $this->recentJobs($userId),
            'recent_updates' => $this->recentUpdates($userId),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function jobsForServer(int $serverId, int $userId, int $limit = 25): array
    {
        $owned = $this->database->table('servers')->where('id', $serverId)->where('user_id', $userId)->countAllResults();
        if ($owned !== 1) {
            return [];
        }

        $rows = $this->database->table('provisioning_jobs')
            ->select('id, server_id, type, status, progress_percent, attempts, max_attempts, available_at, started_at, finished_at, created_at')
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->orderBy('id', 'DESC')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->getResultArray();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['server_id'] = (int) $row['server_id'];
            $row['progress_percent'] = (float) $row['progress_percent'];
            $row['attempts'] = (int) $row['attempts'];
            $row['max_attempts'] = (int) $row['max_attempts'];
        }
        unset($row);

        return array_values($rows);
    }

    /** @return list<string> */
    public static function componentsForRole(string $role): array
    {
        return match ($role) {
            'panel'      => ['panel'],
            'node'       => ['wings'],
            'panel_node' => ['panel', 'wings'],
            default      => [],
        };
    }

    public static function formatCapacity(?int $bytes, int $decimals = 1): string
    {
        if ($bytes === null || $bytes < 0) {
            return '—';
        }

        foreach ([1_099_511_627_776 => 'TiB', 1_073_741_824 => 'GiB', 1_048_576 => 'MiB'] as $divisor => $unit) {
            if ($bytes >= $divisor || $unit === 'MiB') {
                return number_format($bytes / $divisor, $decimals, ',', ' ') . ' ' . $unit;
            }
        }

        return '0 MiB';
    }

    /** @param list<int> $serverIds @return array<int,array<string,array<string,mixed>>> */
    private function componentsByServer(int $userId, array $serverIds): array
    {
        if ($serverIds === []) {
            return [];
        }

        $rows = $this->database->table('server_components')
            ->select('server_id, component, status, installed, installed_version, latest_version, service_status, health_status, last_observed_at, last_update_at')
            ->where('user_id', $userId)
            ->whereIn('server_id', $serverIds)
            ->whereIn('component', ['panel', 'wings'])
            ->get()
            ->getResultArray();
        $result = [];
        foreach ($rows as $row) {
            $row['server_id'] = (int) $row['server_id'];
            $row['installed'] = (bool) $row['installed'];
            $result[(int) $row['server_id']][(string) $row['component']] = $row;
        }

        return $result;
    }

    /** @param list<int> $serverIds @return array<int,array<string,mixed>> */
    private function allocationsByServer(int $userId, array $serverIds): array
    {
        if ($serverIds === []) {
            return [];
        }

        $rows = $this->database->table('pelican_node_deployments')
            ->select('server_id, memory_limit_mb, disk_limit_mb, memory_total_bytes, disk_total_bytes, status, id')
            ->where('user_id', $userId)
            ->whereIn('server_id', $serverIds)
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();
        $result = [];
        foreach ($rows as $row) {
            $serverId = (int) $row['server_id'];
            if (! isset($result[$serverId])) {
                $result[$serverId] = $row;
            }
        }

        return $result;
    }

    /** @param list<string> $statuses */
    private function jobCount(int $userId, array $statuses): int
    {
        return $this->database->table('provisioning_jobs')
            ->where('user_id', $userId)
            ->whereIn('status', $statuses)
            ->countAllResults();
    }

    /** @return list<array<string,mixed>> */
    private function recentJobs(int $userId): array
    {
        $rows = $this->database->table('provisioning_jobs job')
            ->select('job.id, job.server_id, job.type, job.status, job.progress_percent, job.created_at, job.finished_at, server.name AS server_name')
            ->join('servers server', 'server.id = job.server_id AND server.user_id = job.user_id')
            ->where('job.user_id', $userId)
            ->orderBy('job.id', 'DESC')
            ->limit(8)
            ->get()
            ->getResultArray();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['server_id'] = (int) $row['server_id'];
            $row['progress_percent'] = (float) $row['progress_percent'];
        }
        unset($row);

        return array_values($rows);
    }

    /** @return list<array<string,mixed>> */
    private function recentUpdates(int $userId): array
    {
        $rows = $this->database->table('component_update_histories history')
            ->select('history.id, history.server_id, history.job_id, history.component, history.old_version, history.target_version, history.final_detected_version, history.trigger_type, history.status, history.started_at, history.finished_at, history.created_at, server.name AS server_name')
            ->join('servers server', 'server.id = history.server_id AND server.user_id = history.user_id')
            ->where('history.user_id', $userId)
            ->orderBy('history.id', 'DESC')
            ->limit(8)
            ->get()
            ->getResultArray();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['server_id'] = (int) $row['server_id'];
            $row['job_id'] = $row['job_id'] === null ? null : (int) $row['job_id'];
        }
        unset($row);

        return array_values($rows);
    }

    private function health(mixed $value): string
    {
        return in_array($value, ['healthy', 'warning', 'critical', 'unknown'], true) ? (string) $value : 'unknown';
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
