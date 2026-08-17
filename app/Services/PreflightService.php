<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\PreflightResult;
use App\Entities\ServerException;
use App\Models\ServerModel;
use App\Models\ServerObservationModel;
use App\Provisioning\OS\OperatingSystemSupportPolicy;
use App\Provisioning\Pelican\PelicanVersionDetector;
use App\Provisioning\Preflight\PreflightCommandSet;
use App\Provisioning\Preflight\PreflightParser;
use App\Security\SecretRedactionService;
use JsonException;
use Throwable;

final readonly class PreflightService
{
    public function __construct(
        private ServerService $serverService,
        private ServerModel $servers,
        private ServerObservationModel $observations,
        private ServerIpAddressService $ipAddresses,
        private SshHostKeyService $ssh,
        private OperatingSystemSupportPolicy $supportPolicy,
        private PreflightParser $parser,
        private PelicanVersionDetector $pelicanVersionDetector,
        private PelicanComponentStateService $pelicanComponents,
        private SecretRedactionService $redactor,
        private AuditService $audit,
    ) {
    }

    public function runForUser(int $serverId, int $userId, ?string $ipAddress = null, ?callable $progress = null): PreflightResult
    {
        $server  = $this->serverService->executionRecordForUser($serverId, $userId);
        $runId   = $this->runId();
        $now     = gmdate('Y-m-d H:i:s');
        $this->servers->update($serverId, ['preflight_status' => 'running']);
        $session = null;

        try {
            $this->notify($progress, 'connecting', 'running', 'Connecting to the server with a verified SSH host key.');
            $session = $this->ssh->connectVerifiedForUser($serverId, $userId, $ipAddress);
            $this->notify($progress, 'connecting', 'completed', 'SSH connection verified.');
            $this->notify($progress, 'detecting_os', 'running', 'Reading operating system and version.');
            $osOutput = $this->redactor->redact($session->execute(PreflightCommandSet::OS_DETECTION)->output);
            $osData   = $this->parser->parseOsRelease($osOutput);
            $osId     = strtolower((string) ($osData['id'] ?? 'unknown'));
            $version  = (string) ($osData['version_id'] ?? 'unknown');
            $name     = (string) ($osData['pretty_name'] ?? $osData['name'] ?? $osId);
            $supported = $this->supportPolicy->supports($osId, $version);
            $baseObservation = [
                'distribution' => $osId,
                'name'         => $name,
                'version'      => $version,
                'supported'    => $supported,
            ];
            $this->notify($progress, 'detecting_os', 'completed', sprintf('Detected %s %s.', $name, $version));
            $this->notify($progress, 'pelican_detection', 'running', 'Detecting Panel and Wings without changing the server.');
            $pelican = $this->pelicanVersionDetector->inspect($session);
            $this->notify(
                $progress,
                'pelican_detection',
                'completed',
                sprintf(
                    'Pelican discovery: Panel %s, Wings %s.',
                    $pelican['panel']['state'],
                    $pelican['wings']['state'],
                ),
            );

            if (! $supported) {
                $this->notify($progress, 'inventory', 'skipped', 'Full inventory is skipped for an unsupported OS.');
                $this->notify($progress, 'persisting', 'running', 'Saving the OS observation.');
                $all = ['os' => $baseObservation, 'pelican' => $pelican];
                $this->pelicanComponents->observe($serverId, $userId, $pelican, $now);
                $this->persist($serverId, $userId, $runId, $all, $now);
                $this->servers->update($serverId, [
                    'preflight_status'    => 'failed_unsupported_os',
                    'last_preflight_at'   => $now,
                    'detected_os'         => $osId,
                    'detected_os_version' => $version,
                ]);
                $this->audit->record($userId, 'server.preflight_unsupported', 'server', $serverId, $ipAddress, [
                    'distribution' => $osId,
                    'version'      => $version,
                ]);
                $this->notify($progress, 'persisting', 'completed', 'The OS observation has been saved.');

                return new PreflightResult($runId, 'failed_unsupported_os', false, $name, $version, $all, 'Unsupported OS');
            }

            $domain = $this->serverService->primaryDomainForUser($serverId, $userId);
            $this->notify($progress, 'inventory', 'running', 'Collecting read-only system, resource, and network data.');
            $inventoryOutput = $this->redactor->redact($session->execute(PreflightCommandSet::inventory($domain))->output);
            $sections = $this->parser->splitSections($inventoryOutput);
            $system = $this->parser->parseKeyValues($sections['system'] ?? '');
            $cpu    = $this->parser->parseKeyValues($sections['cpu'] ?? '');
            $components = $this->parser->parseKeyValues($sections['components'] ?? '');
            $detectedAddresses = array_merge(
                $this->parser->parseNetworkAddresses($sections['ipv4'] ?? '', 'ipv4'),
                $this->parser->parseNetworkAddresses($sections['ipv6'] ?? '', 'ipv6'),
            );
            $all = [
                'os' => $baseObservation,
                'system' => $system,
                'resources' => [
                    'memory' => $this->parser->parseMemory($sections['memory'] ?? ''),
                    'cpu'    => $cpu,
                ],
                'storage' => [
                    'disks' => $this->parser->parseDisks($sections['disks'] ?? ''),
                    'mounts' => $this->parser->nonEmptyLines($sections['mounts'] ?? '', 300),
                ],
                'components' => $components,
                'pelican' => $pelican,
                'network' => [
                    'listening_ports' => $this->parser->nonEmptyLines($sections['ports'] ?? '', 500),
                    'ip_addresses'     => $detectedAddresses,
                    'dns'             => $this->parser->nonEmptyLines($sections['dns'] ?? '', 100),
                ],
            ];

            $this->notify($progress, 'inventory', 'completed', 'Read-only inventory completed.');
            $this->notify($progress, 'persisting', 'running', 'Saving normalized observations.');
            $this->pelicanComponents->observe($serverId, $userId, $pelican, $now);
            $this->ipAddresses->synchronize($serverId, $userId, $detectedAddresses, $now);
            $this->persist($serverId, $userId, $runId, $all, $now);
            $this->servers->update($serverId, [
                'preflight_status'    => 'passed',
                'last_preflight_at'   => $now,
                'detected_os'         => $osId,
                'detected_os_version' => $version,
            ]);
            $this->audit->record($userId, 'server.preflight_completed', 'server', $serverId, $ipAddress, [
                'distribution' => $osId,
                'version'      => $version,
                'run_id'       => $runId,
                'ipv4_count'   => count(array_filter($detectedAddresses, static fn (array $address): bool => $address['family'] === 'ipv4')),
                'ipv6_count'   => count(array_filter($detectedAddresses, static fn (array $address): bool => $address['family'] === 'ipv6')),
            ]);
            $this->notify($progress, 'persisting', 'completed', 'Observations and IP addresses have been saved.');

            return new PreflightResult($runId, 'passed', true, $name, $version, $all);
        } catch (Throwable $exception) {
            $this->servers->update($serverId, [
                'preflight_status'  => 'failed',
                'last_preflight_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->audit->record($userId, 'server.preflight_failed', 'server', $serverId, $ipAddress);

            if ($exception instanceof ServerException) {
                throw $exception;
            }

            throw new ServerException('Preflight could not complete.', previous: $exception);
        } finally {
            $session?->close();
        }
    }

    /** @return array<string, mixed>|null */
    public function latestForUser(int $serverId, int $userId): ?array
    {
        $this->serverService->executionRecordForUser($serverId, $userId);
        $latest = $this->observations
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->orderBy('observed_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->first();

        if (! is_array($latest)) {
            return null;
        }

        $rows = $this->observations
            ->where('server_id', $serverId)
            ->where('run_id', (string) $latest['run_id'])
            ->orderBy('id', 'ASC')
            ->findAll();
        $result = ['run_id' => (string) $latest['run_id'], 'observed_at' => (string) $latest['observed_at']];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            try {
                $result[(string) $row['observation_key']] = json_decode((string) $row['value_json'], true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $result[(string) $row['observation_key']] = null;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $values */
    private function persist(int $serverId, int $userId, string $runId, array $values, string $observedAt): void
    {
        foreach ($this->redactor->redactMetadata($values) as $key => $value) {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if ($this->observations->insert([
                'server_id'       => $serverId,
                'user_id'         => $userId,
                'run_id'          => $runId,
                'category'        => (string) $key,
                'observation_key' => (string) $key,
                'value_json'      => $encoded,
                'observed_at'     => $observedAt,
            ], true) === false) {
                throw new ServerException('The preflight observation could not be saved.');
            }
        }
    }

    private function runId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    private function notify(?callable $progress, string $key, string $status, string $message): void
    {
        if ($progress !== null) {
            $progress($key, $status, $message);
        }
    }
}
