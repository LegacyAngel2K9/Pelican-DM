<?php

declare(strict_types=1);

namespace App\Services;

use App\Cloudflare\Api\CloudflareApiClientInterface;
use App\Cloudflare\Api\CloudflareApiException;
use App\Entities\JobException;
use App\Entities\NonRetryableJobException;
use App\Entities\ServerException;
use App\Jobs\JobExecutionContext;
use App\Models\PelicanNodeDeploymentModel;
use App\Models\PelicanPanelNodeModel;
use App\Models\PelicanWingsOperationModel;
use App\Models\ServerComponentModel;
use App\Models\ServerObservationModel;
use App\Provisioning\Panel\PanelRemoteCommandRunner;
use App\Provisioning\Pelican\PelicanVersionDetector;
use App\Provisioning\Ssl\CertbotCertificateScript;
use App\Provisioning\Wings\WingsOperatingSystemDriverInterface;
use App\Provisioning\Wings\WingsOperatingSystemDriverRegistry;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final readonly class WingsLifecycleService
{
    private const MAX_OBSERVATION_AGE_SECONDS = 86_400;
    private const ACTIVE_JOB_STATUSES = ['pending', 'scheduled', 'queued', 'running', 'retrying'];

    public function __construct(
        private PelicanWingsOperationModel $operations,
        private PelicanNodeDeploymentModel $nodeDeployments,
        private ServerComponentModel $components,
        private PelicanPanelNodeModel $panelNodes,
        private ServerObservationModel $observations,
        private BaseConnection $database,
        private ServerService $servers,
        private PelicanComponentStateService $componentStates,
        private PelicanNodeProvisioningService $nodeProvisioning,
        private PelicanVersionDetector $versionDetector,
        private WingsReleaseArtifactService $releases,
        private ReleaseMonitorService $releaseMonitor,
        private WingsOperatingSystemDriverRegistry $drivers,
        private SshHostKeyService $ssh,
        private CloudflareAccountService $cloudflareAccounts,
        private CloudflareApiClientInterface $cloudflareApi,
        private SecretRedactionService $redactor,
        private JobQueueService $queue,
        private UpdateHistoryService $history,
        private AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function pageStateForUser(int $serverId, int $userId): array
    {
        try {
            $server = $this->baseServer($serverId, $userId);
        } catch (NonRetryableJobException $exception) {
            return [
                'ready' => false, 'action' => null, 'blockers' => [$exception->getMessage()],
                'target_version' => null, 'target_tag' => null, 'architecture' => null,
                'node_deployment' => null, 'latest_operation' => $this->latestOperationForUser($serverId, $userId),
            ];
        }
        $component = $this->componentStates->rawStatus($serverId, $userId, 'wings');
        $blockers = [];
        $action = null;
        $target = null;
        $nodeDeployment = null;

        try {
            $system = $this->freshSystemObservation($serverId, $userId);
            $target = $this->releases->latest((string) ($system['architecture'] ?? ''));
            $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
        } catch (ServerException|NonRetryableJobException $exception) {
            $blockers[] = $exception->getMessage();
        }

        if (! is_array($component)) {
            $blockers[] = 'Wings status must be detected by read-only preflight.';
        } elseif (in_array((string) $component['status'], ['not_installed', 'installation_failed'], true)) {
            $action = 'install';
            $nodeDeployment = $this->latestReadyNodeDeployment($serverId, $userId);
            if (! is_array($nodeDeployment)) {
                $blockers[] = 'A completed Panel node with an encrypted Wings configuration is required before installation.';
            }
        } elseif (in_array((string) $component['status'], ['update_available', 'update_failed'], true) && (bool) $component['installed']) {
            $action = 'update';
        } elseif ((bool) $component['installed']) {
            $blockers[] = 'Wings is installed and has no verified update available.';
        } else {
            $blockers[] = 'Wings artifacts are incomplete or require manual review.';
        }

        $latestOperation = $this->latestOperationForUser($serverId, $userId);
        if (is_array($latestOperation) && $latestOperation['job_id'] !== null
            && $this->database->table('provisioning_jobs')->where('id', $latestOperation['job_id'])
                ->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() === 1) {
            $blockers[] = 'A Wings job is already active for this server.';
        }

        return [
            'ready' => $action !== null && $target !== null && $blockers === [],
            'action' => $action,
            'blockers' => array_values(array_unique($blockers)),
            'target_version' => $target?->version,
            'target_tag' => $target?->tag,
            'architecture' => $target?->architecture,
            'node_deployment' => $nodeDeployment,
            'latest_operation' => $latestOperation,
        ];
    }

    public function queueInstallForUser(
        int $serverId,
        int $userId,
        string $acmeEmail,
        ?string $ipAddress = null,
    ): int {
        $server = $this->assertBaseReady($serverId, $userId);
        $component = $this->requiredComponent($serverId, $userId);
        if ((bool) $component['installed'] || ! in_array((string) $component['status'], ['not_installed', 'installation_failed'], true)) {
            throw new NonRetryableJobException('Wings was not safely observed as absent. Installation is blocked.');
        }
        $nodeDeployment = $this->latestReadyNodeDeployment($serverId, $userId);
        if (! is_array($nodeDeployment)) {
            throw new NonRetryableJobException('The Panel node and encrypted Wings configuration must be ready first.');
        }
        $acmeEmail = strtolower(trim($acmeEmail));
        if (filter_var($acmeEmail, FILTER_VALIDATE_EMAIL) === false || strlen($acmeEmail) > 254) {
            throw new NonRetryableJobException('Enter a valid email address for Let’s Encrypt.');
        }
        $system = $this->freshSystemObservation($serverId, $userId);
        $artifact = $this->releases->latest((string) ($system['architecture'] ?? ''));
        $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);

        return $this->createOrRequeueOperation(
            $serverId,
            $userId,
            'install',
            $artifact,
            (int) $nodeDeployment['id'],
            $acmeEmail,
            $ipAddress,
        );
    }

    public function queueUpdateForUser(int $serverId, int $userId, ?string $ipAddress = null): int
    {
        $server = $this->assertBaseReady($serverId, $userId);
        $component = $this->requiredComponent($serverId, $userId);
        if (! (bool) $component['installed'] || ! in_array((string) $component['status'], ['update_available', 'update_failed'], true)) {
            throw new NonRetryableJobException('No verified Wings update is available.');
        }
        $system = $this->freshSystemObservation($serverId, $userId);
        $artifact = $this->releases->latest((string) ($system['architecture'] ?? ''));
        $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);

        $jobId = $this->createOrRequeueOperation($serverId, $userId, 'update', $artifact, null, null, $ipAddress);
        $this->history->ensureForJob(
            $jobId, $userId, $serverId, 'wings',
            is_string($component['installed_version'] ?? null) ? $component['installed_version'] : null,
            $artifact->version, 'manual',
        );

        return $jobId;
    }

    public function scheduleAutomaticForUser(int $serverId, int $userId, string $availableAtUtc): int
    {
        $server = $this->assertBaseReady($serverId, $userId);
        $component = $this->requiredComponent($serverId, $userId);
        if (! (bool) $component['installed'] || ! (bool) $component['auto_update']) {
            throw new NonRetryableJobException('Automatic Wings updates are disabled or the component is not installed.');
        }
        $system = $this->freshSystemObservation($serverId, $userId);
        $artifact = $this->releases->latest((string) ($system['architecture'] ?? ''));
        $installed = is_string($component['installed_version'] ?? null) ? trim($component['installed_version']) : '';
        if ($installed === '' || ! version_compare($artifact->version, $installed, '>')) {
            throw new NonRetryableJobException('No newer verified Wings release is available.');
        }
        $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
        $jobId = $this->createOrRequeueOperation(
            $serverId, $userId, 'update', $artifact, null, null, null, $availableAtUtc,
        );
        $this->history->ensureForJob(
            $jobId, $userId, $serverId, 'wings', $installed, $artifact->version, 'automatic',
        );

        return $jobId;
    }

    public function execute(array $job, JobExecutionContext $context): void
    {
        $payload = $this->decodePayload((string) ($job['payload_json'] ?? ''));
        $operationId = (int) $payload['operation_id'];
        $serverId = (int) $job['server_id'];
        $userId = (int) $job['user_id'];
        $operation = $this->ownedOperation($operationId, $serverId, $userId);
        $kind = (string) $operation['operation'];
        $updateHistory = $kind === 'update'
            ? $this->history->requiredForJob((int) $job['id'], $userId, $serverId, 'wings')
            : null;
        $automatic = is_array($updateHistory) && (string) $updateHistory['trigger_type'] === 'automatic';
        try {
            $server = $this->assertBaseReady($serverId, $userId, true);
            if ($automatic && ! (bool) $this->requiredComponent($serverId, $userId)['auto_update']) {
                throw new NonRetryableJobException('Automatic Wings updates were disabled before execution.');
            }
            $system = $this->freshSystemObservation($serverId, $userId);
            $releaseCheck = $this->releaseMonitor->checkComponent('wings');
            if ($automatic && in_array($releaseCheck['status'], ['failed', 'rate_limited', 'deferred'], true)) {
                throw new JobException('The latest Wings release could not be revalidated. The automatic update is deferred.');
            }
            $artifact = $this->releases->latest((string) ($system['architecture'] ?? ''));
            $driver = $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
            $domain = $this->servers->primaryDomainForUser($serverId, $userId);
            if ($domain === null) {
                throw new NonRetryableJobException('The node FQDN is missing.');
            }
            $cloudflareToken = $kind === 'install' ? $this->cloudflareToken($server, $userId, $domain) : null;
            $session = $this->ssh->connectVerifiedForUser($serverId, $userId);
        } catch (Throwable $exception) {
            $willRetry = $this->willRetryAutomatically($job, $automatic, $exception);
            if (is_array($updateHistory)) {
                if ($willRetry) {
                    $this->history->defer((int) $updateHistory['id'], $exception->getMessage());
                } else {
                    $this->history->fail((int) $updateHistory['id'], $exception->getMessage());
                }
            }
            if ($automatic && ! $willRetry) {
                $this->suspendAutomaticUpdates($serverId, $userId, $exception->getMessage());
            }
            $this->operations->update($operationId, [
                'status' => $willRetry ? 'queued' : 'error',
                'last_error' => mb_substr($this->redactor->redact($exception->getMessage()), 0, 4_000, 'UTF-8'),
            ]);
            throw $exception;
        }
        $mutationStarted = false;
        $backupPath = null;
        $finalVersion = null;
        try {
            $runner = new PanelRemoteCommandRunner(
                $session,
                $this->redactor,
                $this->servers->revealSudoPasswordForExecution($serverId, $userId),
                array_values(array_filter([$cloudflareToken], 'is_string')),
            );
            $observed = $this->versionDetector->inspect($session);
            $nodeDeployment = $kind === 'install'
                ? $this->ownedNodeDeployment((int) $operation['node_deployment_id'], $serverId, $userId)
                : null;
            $marker = $kind === 'install' ? $this->remoteMarker((int) $nodeDeployment['id']) : null;
            $remoteMarker = $runner->privileged("if test -f /etc/pelican/.pdm-deployment; then sed -n '1p' /etc/pelican/.pdm-deployment; fi", 30);
            $this->assertRemoteState($kind, $observed['wings'], $remoteMarker, $marker);
            $observedVersion = is_string($observed['wings']['version'] ?? null)
                ? trim((string) $observed['wings']['version'])
                : null;
            if ($kind === 'update' && $observedVersion !== null
                && version_compare($observedVersion, $artifact->version, '>')) {
                throw new NonRetryableJobException('The installed Wings version is newer than the revalidated target. Downgrading is blocked.');
            }

            if (in_array($releaseCheck['status'], ['failed', 'rate_limited', 'deferred'], true)) {
                $context->log('warning', 'The GitHub check could not update the cache; the last known published Wings release will be used.');
            }

            $this->runStep($context, 'revalidate', 'Revalidating Wings state, system, and ports', function () use (
                $runner, $kind, $nodeDeployment, $remoteMarker, $domain,
            ): string {
                return $runner->privileged($this->capabilityScript(
                    $kind,
                    $domain,
                    $kind === 'install' ? (int) $nodeDeployment['daemon_listen_port'] : 0,
                    $kind === 'install' ? (int) $nodeDeployment['daemon_sftp_port'] : 0,
                    $remoteMarker !== '',
                ), 120);
            });

            if (($operation['target_tag'] ?? null) !== $artifact->tag) {
                $context->log('warning', 'A newer Wings release was found at execution time. The job will use ' . $artifact->tag . '.');
            }
            $this->operations->update($operationId, [
                'status' => 'executing',
                'target_release_id' => $artifact->releaseId,
                'target_tag' => $artifact->tag,
                'target_version' => $artifact->version,
                'architecture' => $artifact->architecture,
                'last_error' => null,
            ]);
            if ($kind === 'update') {
                if (! hash_equals((string) $updateHistory['target_version'], $artifact->version)) {
                    if (! $automatic) {
                        $this->history->fail(
                            (int) $updateHistory['id'], 'The verified Wings release changed after confirmation.',
                            is_string($observed['wings']['version'] ?? null) ? $observed['wings']['version'] : null,
                        );
                        throw new NonRetryableJobException(
                            'The verified Wings release changed after confirmation. Confirm the new target version.',
                        );
                    }
                    $this->history->replaceTarget((int) $updateHistory['id'], $artifact->version);
                    $context->log('info', 'The automatic Wings target was revalidated to ' . $artifact->version . '.');
                }
                $this->history->markRunning(
                    (int) $updateHistory['id'],
                    is_string($observed['wings']['version'] ?? null) ? $observed['wings']['version'] : null,
                    $artifact->version,
                );
            }
            $alreadyCurrent = $kind === 'update' && $observedVersion !== null
                && version_compare($observedVersion, $artifact->version, '==');
            if ($alreadyCurrent) {
                foreach (['docker', 'certificate', 'binary', 'configuration', 'systemd'] as $step) {
                    $context->step($step, 'skipped', 'The actual Wings version already matches the revalidated target.');
                }
                $context->log('info', 'Wings is already at the revalidated target; the binary and configuration will not change.');
            } else {
                $this->markComponentRunning($serverId, $userId, $kind, $artifact->version);
                $mutationStarted = true;
                $this->operations->update($operationId, ['mutation_started_at' => gmdate('Y-m-d H:i:s')]);

                $this->runStep($context, 'docker', 'Installing or verifying Docker Engine', fn (): string => $runner->privileged(
                    $driver->dockerInstallationScript(),
                    1_800,
                ));

                if ($kind === 'install') {
                    $this->runStep($context, 'certificate', 'Installing and verifying the Wings TLS certificate', fn (): string => $runner->privileged(
                        $driver->certificatePackageScript($cloudflareToken !== null) . "\n"
                        . $this->certificateScript($domain, (string) $operation['acme_email'], $cloudflareToken),
                        1_200,
                    ));
                } else {
                    $context->step('certificate', 'skipped', 'The existing Wings certificate and configuration are preserved during the update.');
                }

                $backupPath = $kind === 'update' ? '/var/lib/pelican/.pdm-backups/wings-' . $operationId : null;
                $this->runStep($context, 'binary', $kind === 'install' ? 'Installing the verified Wings binary' : 'Replacing the verified Wings binary with a rollback backup', fn (): string => $runner->privileged(
                    $this->binaryScript($kind, $artifact->downloadUrl, $artifact->sha256, $artifact->version, $marker, $backupPath),
                    900,
                ));
                if ($backupPath !== null) {
                    $this->operations->update($operationId, ['binary_backup_path' => $backupPath]);
                    if (is_array($updateHistory)) {
                        $this->history->setBackupPath((int) $updateHistory['id'], $backupPath);
                    }
                }

                if ($kind === 'install') {
                    $configurationJson = $this->nodeProvisioning->revealConfigurationForExecution(
                        (int) $nodeDeployment['id'], $serverId, $userId,
                    );
                    $configuration = json_decode($configurationJson, true, 128, JSON_THROW_ON_ERROR);
                    if (! is_array($configuration)) {
                        throw new JobException('The encrypted Wings configuration is invalid.');
                    }
                    $yaml = Yaml::dump($configuration, 10, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
                    $this->runStep($context, 'configuration', 'Writing the securely retrieved encrypted Wings configuration with mode 0600', fn (): string => $runner->privileged(
                        $this->configurationScript($yaml, (string) $marker),
                        120,
                    ));
                } else {
                    $context->step('configuration', 'skipped', '/etc/pelican/config.yml is preserved unchanged during the update.');
                }

                $this->runStep($context, 'systemd', 'Installing/verifying systemd and starting Wings', fn (): string => $runner->privileged(
                    $this->systemdScript(
                        $kind,
                        $kind === 'install' ? (int) $nodeDeployment['daemon_listen_port'] : 0,
                        $kind === 'install' ? (int) $nodeDeployment['daemon_sftp_port'] : 0,
                    ),
                    180,
                ));
            }
            $healthPort = $kind === 'install'
                ? (int) $nodeDeployment['daemon_listen_port']
                : $this->nodePortForServer($serverId, $userId);
            $this->runStep($context, 'healthcheck', 'Checking the service, actual version, and local HTTPS', fn (): string => $runner->privileged(
                $this->healthScript($domain, $healthPort, $artifact->version),
                180,
            ));

            $finalObservation = $this->versionDetector->inspect($session);
            $finalVersion = is_string($finalObservation['wings']['version']) ? $finalObservation['wings']['version'] : null;
            if ($finalObservation['wings']['state'] !== 'installed'
                || $finalObservation['wings']['service_status'] !== 'active'
                || $finalVersion === null
                || ! hash_equals($artifact->version, $finalVersion)) {
                throw new JobException('Wings did not pass the final discovery and version checks.');
            }
            $this->componentStates->observe($serverId, $userId, $finalObservation);
            $now = gmdate('Y-m-d H:i:s');
            $this->components->where('server_id', $serverId)->where('component', 'wings')->set([
                'status' => 'installed', 'installed' => 1, 'target_version' => $artifact->version,
                'installed_version' => $artifact->version, 'latest_version' => $artifact->version,
                'service_status' => 'active', 'health_status' => 'healthy', 'last_error' => null,
                'installed_at' => $kind === 'install' ? $now : ($this->requiredComponent($serverId, $userId)['installed_at'] ?? $now),
                'last_update_at' => $kind === 'update' ? $now : null, 'auto_update_next_at' => null, 'updated_at' => $now,
            ])->update();
            if ($kind === 'install' && is_array($nodeDeployment)) {
                $this->nodeDeployments->update((int) $nodeDeployment['id'], ['status' => 'wings_installed']);
            }
            $this->operations->update($operationId, ['status' => 'completed', 'completed_at' => $now, 'last_error' => null]);
            if (is_array($updateHistory)) {
                $this->history->complete((int) $updateHistory['id'], $finalVersion);
            }
            $this->audit->record($userId, 'wings.' . ($kind === 'install' ? 'installed' : 'updated'), 'server', $serverId, null, [
                'version' => $artifact->version, 'operation_id' => $operationId,
                'configuration_preserved' => $kind === 'update', 'binary_sha256_verified' => true,
            ]);
        } catch (Throwable $exception) {
            if ($mutationStarted && $kind === 'update' && is_string($backupPath)) {
                try {
                    $runner->privileged($this->rollbackScript($backupPath), 180);
                    $context->log('warning', 'The Wings binary was rolled back and the service was started again.');
                } catch (Throwable $rollbackException) {
                    $context->log('error', 'Automatic Wings rollback failed: ' . $this->redactor->redact($rollbackException->getMessage()));
                }
            }
            $safeError = mb_substr($this->redactor->redact($exception->getMessage()), 0, 4_000, 'UTF-8');
            if (is_array($updateHistory)) {
                $willRetry = ! $mutationStarted && $this->willRetryAutomatically($job, $automatic, $exception);
                if ($willRetry) {
                    $this->history->defer((int) $updateHistory['id'], $safeError);
                } else {
                    $this->history->fail((int) $updateHistory['id'], $safeError, $finalVersion);
                }
                if ($automatic && ! $willRetry) {
                    $this->suspendAutomaticUpdates($serverId, $userId, $safeError);
                }
            }
            $this->operations->update($operationId, ['status' => 'error', 'last_error' => $safeError]);
            if ($mutationStarted) {
                $this->components->where('server_id', $serverId)->where('component', 'wings')->set([
                    'status' => $kind === 'install' ? 'installation_failed' : 'update_failed',
                    'health_status' => 'critical', 'last_error' => $safeError, 'updated_at' => gmdate('Y-m-d H:i:s'),
                ])->update();
            }
            throw $exception;
        } finally {
            $session->close();
        }
    }

    /** @return array<string, mixed> */
    private function baseServer(int $serverId, int $userId): array
    {
        $server = $this->servers->executionRecordForUser($serverId, $userId);
        if (! in_array((string) ($server['deployment_role'] ?? ''), ['node', 'panel_node'], true)) {
            throw new NonRetryableJobException('The server role must be Node or Panel + Node.');
        }

        return $server;
    }

    /** @return array<string, mixed> */
    private function assertBaseReady(int $serverId, int $userId, bool $execution = false): array
    {
        $server = $this->baseServer($serverId, $userId);
        if (! (bool) $server['is_enabled'] || ! in_array((string) $server['ssh_status'], ['trusted', 'connected'], true)) {
            throw new NonRetryableJobException('The server and SSH fingerprint must be enabled and verified.');
        }
        if ((string) $server['preflight_status'] !== 'passed') {
            throw new NonRetryableJobException('A successful read-only preflight is required.');
        }
        if ($this->servers->primaryDomainForUser($serverId, $userId) === null) {
            throw new NonRetryableJobException('A primary domain is required for Wings.');
        }
        $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
        if (! $execution) {
            $this->freshSystemObservation($serverId, $userId);
        }

        return $server;
    }

    /** @return array<string, mixed> */
    private function requiredComponent(int $serverId, int $userId): array
    {
        $component = $this->componentStates->rawStatus($serverId, $userId, 'wings');
        if (! is_array($component)) {
            throw new NonRetryableJobException('Wings status must be detected by read-only preflight.');
        }

        return $component;
    }

    /** @return array<string, mixed> */
    private function freshSystemObservation(int $serverId, int $userId): array
    {
        $latest = $this->observations->where('server_id', $serverId)->where('user_id', $userId)
            ->orderBy('observed_at', 'DESC')->orderBy('id', 'DESC')->first();
        if (! is_array($latest)) {
            throw new NonRetryableJobException('No preflight observation is available.');
        }
        try {
            $observed = new DateTimeImmutable((string) $latest['observed_at'], new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw new NonRetryableJobException('The preflight timestamp is invalid.');
        }
        $age = time() - $observed->getTimestamp();
        if ($age > self::MAX_OBSERVATION_AGE_SECONDS || $age < -300) {
            throw new NonRetryableJobException('Preflight is older than 24 hours. Run it again.');
        }
        $row = $this->observations->where('server_id', $serverId)->where('user_id', $userId)
            ->where('run_id', (string) $latest['run_id'])->where('observation_key', 'system')->first();
        if (! is_array($row)) {
            throw new NonRetryableJobException('Preflight is missing system and architecture data.');
        }
        try {
            $system = json_decode((string) $row['value_json'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NonRetryableJobException('Preflight contains invalid system data.');
        }
        if (! is_array($system) || ($system['systemd'] ?? null) !== 'yes') {
            throw new NonRetryableJobException('Wings requires Linux with systemd.');
        }

        return $system;
    }

    /** @return array<string, mixed>|null */
    private function latestReadyNodeDeployment(int $serverId, int $userId): ?array
    {
        $row = $this->nodeDeployments->where('server_id', $serverId)->where('user_id', $userId)
            ->whereIn('status', ['configuration_ready', 'wings_installing', 'wings_failed'])
            ->orderBy('id', 'DESC')->first();

        return is_array($row) && is_string($row['wings_config_ciphertext'] ?? null)
            && $row['wings_config_ciphertext'] !== '' ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function latestOperationForUser(int $serverId, int $userId): ?array
    {
        $row = $this->operations->where('server_id', $serverId)->where('user_id', $userId)->orderBy('id', 'DESC')->first();
        if (! is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'], 'job_id' => $row['job_id'] === null ? null : (int) $row['job_id'],
            'operation' => (string) $row['operation'], 'status' => (string) $row['status'],
            'target_version' => (string) $row['target_version'],
            'last_error' => $row['last_error'] === null ? null : (string) $row['last_error'],
            'created_at' => (string) $row['created_at'], 'completed_at' => $row['completed_at'] === null ? null : (string) $row['completed_at'],
        ];
    }

    private function createOrRequeueOperation(
        int $serverId,
        int $userId,
        string $kind,
        \App\Entities\WingsReleaseArtifact $artifact,
        ?int $nodeDeploymentId,
        ?string $acmeEmail,
        ?string $ipAddress,
        ?string $availableAtUtc = null,
    ): int {
        $existing = $this->operations->where('server_id', $serverId)->where('user_id', $userId)
            ->where('operation', $kind)->whereIn('status', ['queued', 'executing', 'error'])->orderBy('id', 'DESC')->first();
        if (is_array($existing)) {
            $jobId = $existing['job_id'] === null ? null : (int) $existing['job_id'];
            if ($jobId !== null && $this->database->table('provisioning_jobs')->where('id', $jobId)
                ->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() === 1) {
                return $jobId;
            }
            if ((int) ($existing['node_deployment_id'] ?? 0) !== (int) $nodeDeploymentId) {
                throw new NonRetryableJobException('The existing Wings operation references a different node plan.');
            }
            $jobId = $this->queue->enqueueWingsOperation(
                $userId, $serverId, (int) $existing['id'], $kind, $ipAddress, $availableAtUtc,
            );
            $this->operations->update((int) $existing['id'], [
                'job_id' => $jobId, 'status' => 'queued', 'target_release_id' => $artifact->releaseId,
                'target_tag' => $artifact->tag, 'target_version' => $artifact->version,
                'architecture' => $artifact->architecture, 'acme_email' => $acmeEmail, 'last_error' => null,
            ]);

            return $jobId;
        }

        $this->database->transBegin();
        try {
            $this->database->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE', [$serverId, $userId]);
            $operationId = $this->operations->insert([
                'user_id' => $userId, 'server_id' => $serverId, 'node_deployment_id' => $nodeDeploymentId,
                'target_release_id' => $artifact->releaseId, 'operation' => $kind, 'status' => 'queued',
                'target_tag' => $artifact->tag, 'target_version' => $artifact->version,
                'architecture' => $artifact->architecture, 'acme_email' => $acmeEmail,
            ], true);
            if ($operationId === false) {
                throw new JobException('The Wings operation could not be saved.');
            }
            $operationId = (int) $operationId;
            $jobId = $this->queue->enqueueWingsOperation(
                $userId, $serverId, $operationId, $kind, $ipAddress, $availableAtUtc,
            );
            if (! $this->operations->update($operationId, ['job_id' => $jobId])) {
                throw new JobException('The Wings operation could not be linked to the job.');
            }
            $this->audit->record($userId, 'wings.' . $kind . '_queued', 'pelican_wings_operation', $operationId, $ipAddress, [
                'server_id' => $serverId, 'target_version' => $artifact->version,
                'node_deployment_id' => $nodeDeploymentId,
            ]);
            if (! $this->database->transCommit()) {
                throw new JobException('The Wings operation transaction failed.');
            }

            return $jobId;
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function decodePayload(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new NonRetryableJobException('The Wings job payload is invalid.', previous: $exception);
        }
        $id = filter_var($decoded['operation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_array($decoded) || ($decoded['schema'] ?? null) !== 1 || $id === false) {
            throw new NonRetryableJobException('The Wings job is missing a valid operation.');
        }
        $decoded['operation_id'] = (int) $id;

        return $decoded;
    }

    /** @return array<string, mixed> */
    private function ownedOperation(int $operationId, int $serverId, int $userId): array
    {
        $row = $this->operations->where('id', $operationId)->where('server_id', $serverId)->where('user_id', $userId)->first();
        if (! is_array($row) || ! in_array((string) $row['operation'], ['install', 'update'], true)) {
            throw new NonRetryableJobException('The Wings operation does not exist or does not belong to the job.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function ownedNodeDeployment(int $deploymentId, int $serverId, int $userId): array
    {
        $row = $this->nodeDeployments->where('id', $deploymentId)->where('server_id', $serverId)->where('user_id', $userId)->first();
        if (! is_array($row) || ! is_string($row['wings_config_ciphertext'] ?? null) || $row['wings_config_ciphertext'] === '') {
            throw new NonRetryableJobException('The node plan is missing a secure Wings configuration.');
        }

        return $row;
    }

    /** @param array<string, mixed> $wings */
    private function assertRemoteState(string $kind, array $wings, string $remoteMarker, ?string $expectedMarker): void
    {
        $state = (string) ($wings['state'] ?? 'incomplete');
        if ($kind === 'update') {
            if ($state !== 'installed' || (string) ($wings['config_status'] ?? '') !== 'present') {
                throw new NonRetryableJobException('A Wings update requires a complete existing installation and preserves the configuration unchanged.');
            }

            return;
        }
        if ($state === 'absent') {
            return;
        }
        if ($expectedMarker !== null && hash_equals($expectedMarker, $remoteMarker)
            && in_array($state, ['incomplete', 'installed'], true)) {
            return;
        }

        throw new NonRetryableJobException('The existing Wings artifacts were not created by this node plan. Automatic overwriting is blocked.');
    }

    private function capabilityScript(string $kind, string $domain, int $listenPort, int $sftpPort, bool $managedRetry): string
    {
        $domain = PanelRemoteCommandRunner::shellQuote($domain);
        $portChecks = '';
        if ($kind === 'install' && ! $managedRetry) {
            $portChecks = <<<BASH
for required_port in {$listenPort} {$sftpPort}; do
    if ss -H -lntu 2>/dev/null | awk '{print \$5}' | grep -Eq "(^|[.:])\${required_port}\$"; then
        echo "Port \${required_port} is already in use." >&2
        exit 55
    fi
done
BASH;
        }

        return <<<BASH
test "\$(uname -s)" = 'Linux'
case "\$(uname -m)" in x86_64|aarch64|arm64) ;; *) echo 'Unsupported architecture.' >&2; exit 53;; esac
command -v systemctl >/dev/null 2>&1
test -d /run/systemd/system
kernel="\$(uname -r)"
case "\$kernel" in *-grs-ipv6-64|*-mod-std-ipv6-64) echo 'The kernel is not supported by Wings/Docker.' >&2; exit 54;; esac
virt="\$(systemd-detect-virt 2>/dev/null || true)"
if ! docker info >/dev/null 2>&1; then
    case "\${virt,,}" in openvz|lxc) echo "Virtualization \$virt requires a manual Docker capability check." >&2; exit 56;; esac
fi
getent ahosts {$domain} | grep -q .
{$portChecks}
printf 'Linux, systemd, architecture, virtualization, DNS, and ports have been checked.\n'
BASH;
    }

    private function certificateScript(string $domain, string $email, ?string $cloudflareToken = null): string
    {
        $certificate = CertbotCertificateScript::issue($domain, $email, 'standalone', $cloudflareToken);
        $renewal = CertbotCertificateScript::renewal();

        return <<<BASH
{$certificate}
{$renewal}
BASH;
    }

    /** @param array<string,mixed> $server */
    private function cloudflareToken(array $server, int $userId, string $domain): ?string
    {
        $accountId = filter_var($server['cloudflare_account_id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($accountId === false) {
            return null;
        }

        $account = $this->cloudflareAccounts->findForUser((int) $accountId, $userId);
        $token = $this->cloudflareAccounts->revealTokenForExecution((int) $accountId, $userId);
        $verified = $this->cloudflareApi->verifyToken($token, $account['account_identifier']);
        if ($verified['status'] !== 'active') {
            throw new NonRetryableJobException('The Cloudflare token is not active. SSL setup was stopped before changing the server.');
        }
        foreach ($this->cloudflareApi->listZones($token, $account['account_identifier']) as $zone) {
            if ($zone['status'] === 'active' && ($domain === $zone['name'] || str_ends_with($domain, '.' . $zone['name']))) {
                try {
                    $this->cloudflareApi->listRecords($token, $zone['id'], $domain);
                } catch (CloudflareApiException $exception) {
                    throw new NonRetryableJobException(
                        'The Cloudflare token lacks Zone → DNS → Edit for the zone covering ' . $domain . '.',
                        previous: $exception,
                    );
                }
                return $token;
            }
        }

        throw new NonRetryableJobException('The Cloudflare token has no active zone matching ' . $domain . '.');
    }

    private function binaryScript(
        string $kind,
        string $url,
        string $sha256,
        string $version,
        ?string $marker,
        ?string $backupPath,
    ): string {
        $url = PanelRemoteCommandRunner::shellQuote($url);
        $sha256 = PanelRemoteCommandRunner::shellQuote($sha256);
        $version = PanelRemoteCommandRunner::shellQuote($version);
        $markerSetup = '';
        $backup = '';
        if ($kind === 'install') {
            $encodedMarker = PanelRemoteCommandRunner::shellQuote(base64_encode((string) $marker . "\n"));
            $markerSetup = <<<BASH
install -d -m 0755 /etc/pelican /var/run/wings
printf '%s' {$encodedMarker} | base64 -d > /etc/pelican/.pdm-deployment
chmod 0600 /etc/pelican/.pdm-deployment
BASH;
        } else {
            $backupPath = PanelRemoteCommandRunner::shellQuote((string) $backupPath);
            $backup = <<<BASH
test -x /usr/local/bin/wings
install -d -m 0700 /var/lib/pelican/.pdm-backups
if ! test -f {$backupPath}; then cp --preserve=mode,ownership,timestamps /usr/local/bin/wings {$backupPath}; fi
systemctl stop wings.service
BASH;
        }

        return <<<BASH
{$markerSetup}
tmp="\$(mktemp /tmp/pelican-wings.XXXXXX)"
trap 'rm -f "\$tmp"' EXIT
curl --fail --location --proto '=https' --proto-redir '=https' --tlsv1.2 {$url} --output "\$tmp"
printf '%s  %s\n' {$sha256} "\$tmp" | sha256sum --check --status
chmod 0755 "\$tmp"
actual="\$("\$tmp" version 2>/dev/null | sed -n 's/^wings v\([^[:space:]]*\).*$/\\1/p' | head -n 1)"
test "\$actual" = {$version}
{$backup}
install -o root -g root -m 0755 "\$tmp" /usr/local/bin/wings
/usr/local/bin/wings version
BASH;
    }

    private function configurationScript(string $yaml, string $marker): string
    {
        $encodedYaml = PanelRemoteCommandRunner::shellQuote(base64_encode($yaml));
        $expectedMarker = PanelRemoteCommandRunner::shellQuote($marker);

        return <<<BASH
test "\$(sed -n '1p' /etc/pelican/.pdm-deployment)" = {$expectedMarker}
if test -s /etc/pelican/config.yml && ! grep -q '^# Managed by Pelican Deployment Manager$' /etc/pelican/config.yml; then
    echo 'The existing Wings configuration is not manager-owned. Overwriting is blocked.' >&2
    exit 58
fi
tmp="\$(mktemp /etc/pelican/.config.yml.XXXXXX)"
trap 'rm -f "\$tmp"' EXIT
printf '# Managed by Pelican Deployment Manager\n' > "\$tmp"
printf '%s' {$encodedYaml} | base64 -d >> "\$tmp"
test -s "\$tmp"
chown root:root "\$tmp"
chmod 0600 "\$tmp"
mv -f "\$tmp" /etc/pelican/config.yml
trap - EXIT
BASH;
    }

    private function systemdScript(string $kind, int $listenPort = 0, int $sftpPort = 0): string
    {
        if ($kind === 'update') {
            return <<<'BASH'
test -f /etc/systemd/system/wings.service || test -f /usr/lib/systemd/system/wings.service || test -f /lib/systemd/system/wings.service
systemctl daemon-reload
systemctl restart wings.service
systemctl is-active --quiet wings.service
BASH;
        }

        $guard = $kind === 'install'
            ? "if test -e /etc/systemd/system/wings.service && ! grep -q '^# Managed by Pelican Deployment Manager$' /etc/systemd/system/wings.service; then echo 'The existing wings.service is not manager-owned.' >&2; exit 59; fi"
            : "test -f /etc/systemd/system/wings.service || test -f /usr/lib/systemd/system/wings.service";

        $firewall = <<<BASH
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q '^Status: active'; then
    ufw allow {$listenPort}/tcp
    ufw allow {$sftpPort}/tcp
fi
if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
    firewall-cmd --permanent --add-port={$listenPort}/tcp
    firewall-cmd --permanent --add-port={$sftpPort}/tcp
    firewall-cmd --reload
fi
BASH;

        return $guard . "\n" . $firewall . "\n" . <<<'BASH'
if ! test -f /etc/systemd/system/wings.service || grep -q '^# Managed by Pelican Deployment Manager$' /etc/systemd/system/wings.service; then
cat > /etc/systemd/system/wings.service <<'UNIT'
# Managed by Pelican Deployment Manager
[Unit]
Description=Wings Daemon
After=docker.service
Requires=docker.service
PartOf=docker.service

[Service]
User=root
WorkingDirectory=/etc/pelican
LimitNOFILE=4096
PIDFile=/var/run/wings/daemon.pid
ExecStart=/usr/local/bin/wings
Restart=on-failure
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
UNIT
fi
systemctl daemon-reload
systemctl enable --now wings.service
systemctl is-active --quiet wings.service
BASH;
    }

    private function healthScript(string $domain, int $port, string $version): string
    {
        $domain = PanelRemoteCommandRunner::shellQuote($domain);
        $version = PanelRemoteCommandRunner::shellQuote($version);

        return <<<BASH
node_domain={$domain}
for attempt in \$(seq 1 12); do
    if systemctl is-active --quiet wings.service; then
        code="\$(curl --noproxy '*' --silent --show-error --output /dev/null --write-out '%{http_code}' --resolve "\${node_domain}:{$port}:127.0.0.1" "https://\${node_domain}:{$port}/api/system" || true)"
        case "\$code" in 2??|401|403) break;; esac
    fi
    sleep 5
done
systemctl is-active --quiet wings.service
actual="\$(/usr/local/bin/wings version 2>/dev/null | sed -n 's/^wings v\([^[:space:]]*\).*$/\\1/p' | head -n 1)"
test "\$actual" = {$version}
case "\${code:-000}" in 2??|401|403) ;; *) echo "Local Wings HTTPS health check returned HTTP \${code:-000}." >&2; exit 60;; esac
BASH;
    }

    private function rollbackScript(string $backupPath): string
    {
        $backupPath = PanelRemoteCommandRunner::shellQuote($backupPath);

        return <<<BASH
test -f {$backupPath}
systemctl stop wings.service || true
install -o root -g root -m 0755 {$backupPath} /usr/local/bin/wings
systemctl start wings.service
systemctl is-active --quiet wings.service
BASH;
    }

    /** @param callable():string $operation */
    private function runStep(JobExecutionContext $context, string $key, string $message, callable $operation): void
    {
        if ($context->cancellationRequested()) {
            throw new NonRetryableJobException('The Wings operation was cancelled.');
        }
        $context->step($key, 'running', $message . '…');
        $context->heartbeat(2_100);
        $output = trim($operation());
        if ($output !== '') {
            $context->log('info', mb_substr($output, -4_000, null, 'UTF-8'), $key);
        }
        $context->step($key, 'completed', $message . ' completed.');
    }

    private function markComponentRunning(int $serverId, int $userId, string $kind, string $version): void
    {
        $component = $this->requiredComponent($serverId, $userId);
        if (! $this->components->update((int) $component['id'], [
            'status' => $kind === 'install' ? 'installing' : 'updating',
            'target_version' => $version, 'health_status' => 'unknown', 'last_error' => null,
        ])) {
            throw new JobException('Wings status could not be updated.');
        }
    }

    /** @param array<string, mixed> $job */
    private function willRetryAutomatically(array $job, bool $automatic, Throwable $exception): bool
    {
        return $automatic
            && ! $exception instanceof NonRetryableJobException
            && ((int) ($job['attempts'] ?? 0) + 1) < (int) ($job['max_attempts'] ?? 1);
    }

    private function suspendAutomaticUpdates(int $serverId, int $userId, string $reason): void
    {
        $safeReason = mb_substr($this->redactor->redact($reason), 0, 4_000, 'UTF-8');
        $this->components->where('server_id', $serverId)->where('user_id', $userId)->where('component', 'wings')->set([
            'auto_update' => 0, 'auto_update_next_at' => null, 'last_error' => $safeReason,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ])->update();
        $this->audit->record($userId, 'component.auto_update_suspended', 'server', $serverId, null, [
            'component' => 'wings', 'reason' => $safeReason,
        ]);
    }

    private function remoteMarker(int $nodeDeploymentId): string
    {
        return 'PDM_WINGS_V1 node_deployment=' . $nodeDeploymentId;
    }

    private function nodePortForServer(int $serverId, int $userId): int
    {
        $node = $this->panelNodes->where('matched_server_id', $serverId)->where('user_id', $userId)
            ->orderBy('observed_at', 'DESC')->first();
        $port = is_array($node) ? filter_var(
            $node['daemon_listen_port'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65_535]],
        ) : false;

        return $port === false ? 8080 : (int) $port;
    }
}
