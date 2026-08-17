<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\ServerException;
use App\Models\ServerModel;
use App\Models\ServerRuntimeStatusModel;
use App\Provisioning\Pelican\PelicanVersionDetector;
use App\Provisioning\Preflight\PreflightCommandSet;
use App\Provisioning\Preflight\PreflightParser;
use App\Provisioning\Status\ServerStatusCommandSet;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final readonly class ServerStatusRefreshService
{
    private const HEALTH_STATES = ['healthy', 'warning', 'critical', 'unknown'];

    public function __construct(
        private ServerService $servers,
        private ServerModel $serverModel,
        private ServerRuntimeStatusModel $statuses,
        private BaseConnection $database,
        private SshHostKeyService $ssh,
        private PelicanVersionDetector $versionDetector,
        private PelicanComponentStateService $componentStates,
        private PreflightParser $parser,
        private SecretRedactionService $redactor,
        private AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function refreshForUser(int $serverId, int $userId, ?callable $progress = null): array
    {
        $server = $this->servers->executionRecordForUser($serverId, $userId);
        $domain = $this->servers->primaryDomainForUser($serverId, $userId);
        $role = (string) ($server['deployment_role'] ?? 'unassigned');
        $checkPanel = in_array($role, ['panel', 'panel_node'], true);
        $checkWings = in_array($role, ['node', 'panel_node'], true);
        $session = null;

        try {
            $this->notify($progress, 'connecting', 'running', 'Connecting to the server with a verified SSH host key.');
            $session = $this->ssh->connectVerifiedForUser($serverId, $userId);
            $this->notify($progress, 'connecting', 'completed', 'The SSH connection has been verified.');

            $this->notify($progress, 'versions', 'running', 'Reading the actual OS, Panel, and Wings versions.');
            $osResult = $session->execute(PreflightCommandSet::OS_DETECTION, 30);
            if ($osResult->exitStatus !== null && $osResult->exitStatus !== 0) {
                throw new ServerException('The operating system could not be read during the status refresh.');
            }
            $os = $this->parser->parseOsRelease($this->redactor->redact($osResult->output));
            $components = $this->versionDetector->inspect($session);
            $this->notify($progress, 'versions', 'completed', sprintf(
                'Actual status read: Panel %s, Wings %s.',
                $components['panel']['state'],
                $components['wings']['state'],
            ));

            $this->notify($progress, 'runtime', 'running', 'Checking Docker, RAM, disk, local HTTPS endpoints, and SSL.');
            $runtimeResult = $session->execute(
                ServerStatusCommandSet::inspect($domain, $checkPanel, $checkWings, $this->wingsPort($serverId, $userId)),
                120,
            );
            if ($runtimeResult->exitStatus !== null && $runtimeResult->exitStatus !== 0) {
                throw new ServerException('Read-only runtime status could not be read from the server.');
            }
            $runtime = $this->parseRuntime($runtimeResult->output, $components, $role);
            $this->notify($progress, 'runtime', 'completed', 'Runtime and health checks completed.');

            $this->notify($progress, 'persisting', 'running', 'Saving the latest observed status.');
            $now = gmdate('Y-m-d H:i:s');
            $this->componentStates->observe($serverId, $userId, $components, $now);
            if (! $this->serverModel->update($serverId, [
                'detected_os' => strtolower((string) ($os['id'] ?? 'unknown')),
                'detected_os_version' => (string) ($os['version_id'] ?? 'unknown'),
            ])) {
                throw new ServerException('The server OS status could not be updated.');
            }
            $this->persistStatus($serverId, $userId, $runtime + [
                'observed_at' => $now,
                'last_error' => null,
            ]);
            $this->refreshExistingCertificates($serverId, $userId, $runtime, $now);
            $this->audit->record($userId, 'server.status_refreshed', 'server', $serverId, null, [
                'overall_health' => $runtime['overall_health'],
                'panel_health' => $runtime['panel_health'],
                'wings_health' => $runtime['wings_health'],
                'docker_health' => $runtime['docker_health'],
            ]);
            $this->notify($progress, 'persisting', 'completed', 'The latest observed status has been saved.');

            return $runtime + ['observed_at' => $now];
        } catch (Throwable $exception) {
            $message = $this->redactor->redact($exception->getMessage() !== '' ? $exception->getMessage() : 'The status refresh failed.');
            $this->persistFailure($serverId, $userId, $message, $session !== null);
            $this->audit->record($userId, 'server.status_refresh_failed', 'server', $serverId, null);

            if ($exception instanceof ServerException) {
                throw $exception;
            }

            throw new ServerException('Server status could not be refreshed.', previous: $exception);
        } finally {
            $session?->close();
        }
    }

    /** @return array<string, mixed>|null */
    public function statusForUser(int $serverId, int $userId): ?array
    {
        $this->servers->executionRecordForUser($serverId, $userId);
        $row = $this->statuses->where('server_id', $serverId)->where('user_id', $userId)->first();

        return is_array($row) ? $this->safeStatus($row) : null;
    }

    /** @return array{healthy:int,warning:int,critical:int,unknown:int} */
    public function healthCountsForUser(int $userId): array
    {
        $counts = array_fill_keys(self::HEALTH_STATES, 0);
        $rows = $this->database->table('servers s')
            ->select("COALESCE(r.overall_health, 'unknown') AS overall_health", false)
            ->join('server_runtime_statuses r', 'r.server_id = s.id', 'left')
            ->where('s.user_id', $userId)->where('s.is_enabled', 1)->get()->getResultArray();
        foreach ($rows as $row) {
            $health = in_array($row['overall_health'] ?? null, self::HEALTH_STATES, true)
                ? (string) $row['overall_health']
                : 'unknown';
            ++$counts[$health];
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    private function parseRuntime(string $output, array $components, string $role): array
    {
        $sections = $this->parser->splitSections($this->redactor->redact($output));
        $meta = $this->parser->parseKeyValues($sections['meta'] ?? '');
        if (($meta['marker'] ?? null) !== 'PDM_STATUS_V1') {
            throw new ServerException('The server returned an invalid runtime status format.');
        }
        $memory = $this->parser->parseMemory($sections['memory'] ?? '');
        $disks = $this->parser->parseDisks($sections['disks'] ?? '');
        $docker = $this->parser->parseKeyValues($sections['docker'] ?? '');
        $http = $this->parser->parseKeyValues($sections['http'] ?? '');
        $ssl = $this->parser->parseKeyValues($sections['ssl'] ?? '');

        $memoryTotal = $memory['MemTotal_bytes'] ?? null;
        $memoryAvailable = $memory['MemAvailable_bytes'] ?? null;
        $memoryUsed = is_int($memoryTotal) && is_int($memoryAvailable) ? max(0, $memoryTotal - $memoryAvailable) : null;
        $memoryPercent = is_int($memoryTotal) && $memoryTotal > 0 && is_int($memoryUsed)
            ? round(($memoryUsed / $memoryTotal) * 100, 2)
            : null;
        $disk = $this->selectDisk($disks, in_array($role, ['node', 'panel_node'], true)
            ? '/var/lib/pelican/volumes'
            : PelicanVersionDetector::PANEL_PATH);
        $diskPercent = is_array($disk) && (int) $disk['total_bytes'] > 0
            ? round(((int) $disk['used_bytes'] / (int) $disk['total_bytes']) * 100, 2)
            : null;

        $dockerInstalled = ($docker['installed'] ?? 'no') === 'yes';
        $dockerVersion = $this->decodeBase64($docker['version_b64'] ?? '', 191);
        $dockerService = $this->allowed($docker['service_status'] ?? null, ['active', 'inactive', 'not_found', 'unknown'], 'unknown');
        $dockerEngine = $this->allowed($docker['engine_status'] ?? null, ['reachable', 'unreachable', 'not_installed', 'unknown'], 'unknown');
        $panelHttp = $this->httpStatus($http['panel_http'] ?? 'not_checked');
        $wingsHttp = $this->httpStatus($http['wings_http'] ?? 'not_checked');
        $sslState = $this->allowed($ssl['state'] ?? null, ['present', 'absent', 'invalid', 'not_checked'], 'not_checked');
        $sslExpiry = $this->parseExpiry($this->decodeBase64($ssl['expiry_b64'] ?? '', 191));

        $panelHealth = $this->componentHealth($components['panel'], $panelHttp, false);
        $wingsHealth = $this->componentHealth($components['wings'], $wingsHttp, true);
        $dockerHealth = in_array($role, ['node', 'panel_node'], true)
            && $components['wings']['state'] === 'installed'
            ? ($dockerInstalled && $dockerService === 'active' && $dockerEngine === 'reachable' ? 'healthy' : 'critical')
            : 'unknown';
        $sslRelevant = ($components['panel']['state'] === 'installed' && in_array($role, ['panel', 'panel_node'], true))
            || ($components['wings']['state'] === 'installed' && in_array($role, ['node', 'panel_node'], true));
        $sslHealth = $sslRelevant ? $this->sslHealth($sslState, $sslExpiry) : 'unknown';
        $memoryHealth = $this->usageHealth($memoryPercent);
        $diskHealth = $this->usageHealth($diskPercent);
        $relevantHealth = ['healthy', $memoryHealth, $diskHealth];
        if (in_array($role, ['panel', 'panel_node'], true)) {
            $relevantHealth[] = $panelHealth;
        }
        if (in_array($role, ['node', 'panel_node'], true)) {
            $relevantHealth[] = $wingsHealth;
            $relevantHealth[] = $dockerHealth;
        }
        if ($sslRelevant) {
            $relevantHealth[] = $sslHealth;
        }

        return [
            'overall_health' => $this->overallHealth($relevantHealth),
            'ssh_health' => 'healthy',
            'panel_health' => $panelHealth,
            'panel_http_status' => $panelHttp,
            'wings_health' => $wingsHealth,
            'wings_http_status' => $wingsHttp,
            'docker_installed' => $dockerInstalled ? 1 : 0,
            'docker_version' => $dockerVersion,
            'docker_service_status' => $dockerService,
            'docker_engine_status' => $dockerEngine,
            'docker_health' => $dockerHealth,
            'ssl_earliest_expiry' => $sslExpiry,
            'ssl_health' => $sslHealth,
            'memory_total_bytes' => $memoryTotal,
            'memory_used_bytes' => $memoryUsed,
            'memory_usage_percent' => $memoryPercent,
            'memory_health' => $memoryHealth,
            'disk_total_bytes' => is_array($disk) ? (int) $disk['total_bytes'] : null,
            'disk_used_bytes' => is_array($disk) ? (int) $disk['used_bytes'] : null,
            'disk_usage_percent' => $diskPercent,
            'disk_mount_point' => is_array($disk) ? (string) $disk['mount_point'] : null,
            'disk_health' => $diskHealth,
        ];
    }

    /** @param list<array<string, int|string>> $disks @return array<string, int|string>|null */
    private function selectDisk(array $disks, string $target): ?array
    {
        $matches = array_values(array_filter($disks, static function (array $disk) use ($target): bool {
            $mount = rtrim((string) ($disk['mount_point'] ?? ''), '/');
            return $mount === '' || $target === $mount || str_starts_with($target, $mount . '/');
        }));
        usort($matches, static fn (array $left, array $right): int => strlen((string) $right['mount_point']) <=> strlen((string) $left['mount_point']));

        return $matches[0] ?? null;
    }

    private function componentHealth(array $component, ?int $httpStatus, bool $requiresActiveService): string
    {
        if (($component['state'] ?? null) === 'incomplete') {
            return 'critical';
        }
        if (($component['state'] ?? null) !== 'installed') {
            return 'unknown';
        }
        if ($requiresActiveService && ($component['service_status'] ?? null) !== 'active') {
            return 'critical';
        }
        if ($httpStatus === null) {
            return 'unknown';
        }

        return ($httpStatus >= 200 && $httpStatus < 400) || ($requiresActiveService && in_array($httpStatus, [401, 403], true))
            ? 'healthy'
            : 'critical';
    }

    private function sslHealth(string $state, ?string $expiry): string
    {
        if ($state === 'not_checked') {
            return 'unknown';
        }
        if ($state !== 'present' || $expiry === null) {
            return 'critical';
        }
        $remaining = (new DateTimeImmutable($expiry, new DateTimeZone('UTC')))->getTimestamp() - time();

        return match (true) {
            $remaining <= 7 * 86_400 => 'critical',
            $remaining <= 30 * 86_400 => 'warning',
            default => 'healthy',
        };
    }

    private function usageHealth(?float $percent): string
    {
        return match (true) {
            $percent === null => 'unknown',
            $percent >= 95 => 'critical',
            $percent >= 85 => 'warning',
            default => 'healthy',
        };
    }

    /** @param list<string> $states */
    private function overallHealth(array $states): string
    {
        if (in_array('critical', $states, true)) {
            return 'critical';
        }
        if (in_array('warning', $states, true)) {
            return 'warning';
        }
        if (in_array('unknown', $states, true)) {
            return 'unknown';
        }

        return 'healthy';
    }

    private function httpStatus(string $value): ?int
    {
        if ($value === 'not_checked') {
            return null;
        }
        if (preg_match('/\A\d{3}\z/', $value) !== 1) {
            throw new ServerException('Invalid HTTP status in the runtime result.');
        }

        return (int) $value;
    }

    private function parseExpiry(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable $exception) {
            throw new ServerException('The SSL expiration date could not be parsed.', previous: $exception);
        }
    }

    private function decodeBase64(string $value, int $maximumLength): ?string
    {
        if ($value === '' || preg_match('/\A[A-Za-z0-9+\/=]*\z/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode($value, true);
        if (! is_string($decoded) || strlen($decoded) > $maximumLength) {
            throw new ServerException('The runtime result contains invalid encoded data.');
        }
        $decoded = trim($decoded);

        return $decoded === '' ? null : $decoded;
    }

    /** @param list<string> $allowed */
    private function allowed(?string $value, array $allowed, string $fallback): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    }

    private function wingsPort(int $serverId, int $userId): int
    {
        $row = $this->database->table('pelican_node_deployments')->select('daemon_listen_port')
            ->where('server_id', $serverId)->where('user_id', $userId)->orderBy('id', 'DESC')->get(1)->getRowArray();

        return is_array($row) && (int) $row['daemon_listen_port'] > 0 ? (int) $row['daemon_listen_port'] : 8080;
    }

    /** @param array<string, mixed> $fields */
    private function persistStatus(int $serverId, int $userId, array $fields): void
    {
        $existing = $this->statuses->where('server_id', $serverId)->first();
        $fields += ['server_id' => $serverId, 'user_id' => $userId];
        $ok = is_array($existing)
            ? $this->statuses->update((int) $existing['id'], $fields)
            : $this->statuses->insert($fields, true);
        if ($ok === false) {
            throw new ServerException('The server runtime status could not be saved.');
        }
    }

    private function persistFailure(int $serverId, int $userId, string $message, bool $sshConnected): void
    {
        try {
            $this->persistStatus($serverId, $userId, [
                'overall_health' => 'critical',
                'ssh_health' => $sshConnected ? 'healthy' : 'critical',
                'observed_at' => gmdate('Y-m-d H:i:s'),
                'last_error' => mb_substr($message, 0, 2_000, 'UTF-8'),
            ]);
        } catch (Throwable) {
            // The original refresh failure is more useful than a secondary persistence error.
        }
    }

    /** @param array<string, mixed> $runtime */
    private function refreshExistingCertificates(int $serverId, int $userId, array $runtime, string $now): void
    {
        if (! is_string($runtime['ssl_earliest_expiry'] ?? null)) {
            return;
        }
        $this->database->table('ssl_certificates')->where('server_id', $serverId)->where('user_id', $userId)->update([
            'certificate_expiry' => $runtime['ssl_earliest_expiry'],
            'status' => $runtime['ssl_health'] === 'healthy' ? 'valid' : $runtime['ssl_health'],
            'last_checked_at' => $now,
            'last_error' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function safeStatus(array $row): array
    {
        foreach (['id', 'server_id', 'user_id', 'panel_http_status', 'wings_http_status', 'memory_total_bytes',
            'memory_used_bytes', 'disk_total_bytes', 'disk_used_bytes'] as $field) {
            $row[$field] = $row[$field] === null ? null : (int) $row[$field];
        }
        foreach (['memory_usage_percent', 'disk_usage_percent'] as $field) {
            $row[$field] = $row[$field] === null ? null : (float) $row[$field];
        }
        $row['docker_installed'] = (bool) $row['docker_installed'];

        return $row;
    }

    private function notify(?callable $progress, string $key, string $status, string $message): void
    {
        if ($progress !== null) {
            $progress($key, $status, $message);
        }
    }
}
