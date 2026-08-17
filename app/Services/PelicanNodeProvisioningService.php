<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\JobException;
use App\Entities\NonRetryableJobException;
use App\Entities\ServerException;
use App\Entities\ServerNotFoundException;
use App\Models\PelicanNodeDeploymentModel;
use App\Models\PelicanPanelModel;
use App\Models\PelicanPanelNodeModel;
use App\Models\ServerComponentModel;
use App\Models\ServerModel;
use App\Models\ServerObservationModel;
use App\Pelican\Api\PelicanPanelApiClientInterface;
use App\Pelican\Api\PelicanPanelApiResponse;
use App\Provisioning\Wings\NodeResourcePlan;
use App\Provisioning\Wings\NodeResourcePolicy;
use App\Security\EncryptionService;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Throwable;

final readonly class PelicanNodeProvisioningService
{
    private const MAX_OBSERVATION_AGE_SECONDS = 86_400;
    private const ACTIVE_JOB_STATUSES = ['pending', 'scheduled', 'queued', 'running', 'retrying'];

    public function __construct(
        private PelicanNodeDeploymentModel $deployments,
        private PelicanPanelModel $panels,
        private PelicanPanelNodeModel $panelNodes,
        private ServerModel $servers,
        private ServerComponentModel $components,
        private ServerObservationModel $observations,
        private BaseConnection $database,
        private ServerService $serverService,
        private PelicanPanelService $panelCredentials,
        private PelicanPanelConnectionService $panelConnection,
        private PelicanPanelApiClientInterface $api,
        private NodeResourcePolicy $resourcePolicy,
        private EncryptionService $encryption,
        private SecretRedactionService $redactor,
        private JobQueueService $queue,
        private AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function pageStateForUser(int $serverId, int $userId): array
    {
        $server = $this->serverService->executionRecordForUser($serverId, $userId);
        $blockers = [];
        $plan = null;

        if (! in_array((string) ($server['deployment_role'] ?? ''), ['node', 'panel_node'], true)) {
            $blockers[] = 'The server role must be Node or Panel + Node.';
        }
        if ((string) $server['preflight_status'] !== 'passed') {
            $blockers[] = 'A successful read-only preflight is required.';
        }

        $wings = $this->components->where('server_id', $serverId)->where('user_id', $userId)->where('component', 'wings')->first();
        if (! is_array($wings)) {
            $blockers[] = 'Wings status must be detected by preflight.';
        } elseif ((bool) $wings['installed']) {
            $blockers[] = 'Wings is already installed; the existing configuration must be preserved.';
        } elseif ((string) $wings['status'] !== 'not_installed') {
            $blockers[] = 'Wings artifacts are incomplete or require manual review.';
        }

        if ($this->panelNodes->where('user_id', $userId)->where('matched_server_id', $serverId)->countAllResults() > 0) {
            $blockers[] = 'The server is already linked to an existing Panel node.';
        }

        try {
            $plan = $this->freshResourcePlan($serverId, $userId)->toArray();
        } catch (ServerException $exception) {
            $blockers[] = $exception->getMessage();
        }

        $panelOptions = array_values(array_filter(
            $this->panelCredentials->listForUser($userId),
            function (array $panel): bool {
                if (! $this->panelAllowsNodeCreation($panel)) {
                    return false;
                }

                try {
                    $this->assertFreshTimestamp(
                        (string) ($panel['last_validated_at'] ?? ''),
                        'The Panel validation is older than 24 hours.',
                    );

                    return true;
                } catch (ServerException) {
                    return false;
                }
            },
        ));
        if ($panelOptions === []) {
            $blockers[] = 'No validated Panel connection has the required Node permissions.';
        }

        return [
            'ready' => $blockers === [],
            'blockers' => array_values(array_unique($blockers)),
            'resource_plan' => $plan,
            'panels' => $panelOptions,
            'latest_deployment' => $this->latestForUser($serverId, $userId),
        ];
    }

    /** @param array<string, mixed> $input */
    public function queueForUser(int $serverId, int $userId, array $input, ?string $ipAddress = null): int
    {
        $server = $this->assertServerReady($serverId, $userId);
        $plan = $this->freshResourcePlan($serverId, $userId);
        $panelId = filter_var($input['pelican_panel_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($panelId === false) {
            throw new ServerException('Select a validated Pelican Panel.');
        }
        $panel = $this->panelCredentials->findForUser((int) $panelId, $userId);
        $this->assertPanelReady($panel);

        if ($this->panelNodes->where('user_id', $userId)->where('matched_server_id', $serverId)->countAllResults() > 0) {
            throw new ServerException('The server is already linked to an existing Panel node. Use the existing node.');
        }

        $displayName = trim((string) ($input['display_name'] ?? ''));
        if (mb_strlen($displayName, 'UTF-8') < 1 || mb_strlen($displayName, 'UTF-8') > 100) {
            throw new ServerException('The node name must contain between 1 and 100 characters.');
        }
        $fqdn = $this->validateFqdn((string) ($input['fqdn'] ?? ''));
        $listenPort = $this->validatePort($input['daemon_listen_port'] ?? 8080, 'Wings-port');
        $sftpPort = $this->validatePort($input['daemon_sftp_port'] ?? 2022, 'SFTP-port');
        if ($listenPort === $sftpPort || $listenPort === (int) $server['ssh_port'] || $sftpPort === (int) $server['ssh_port']) {
            throw new ServerException('The Wings, SFTP, and SSH ports must be different.');
        }
        $this->assertPortsAvailable($this->latestPreflightForUser($serverId, $userId), [$listenPort, $sftpPort]);

        $existingDeployment = $this->deployments->where('server_id', $serverId)->where('user_id', $userId)
            ->whereIn('status', ['queued', 'executing', 'error', 'configuration_ready'])->orderBy('id', 'DESC')->first();
        if (is_array($existingDeployment)) {
            $jobId = $existingDeployment['job_id'] ?? null;
            if ($jobId !== null && $this->database->table('provisioning_jobs')->where('id', (int) $jobId)
                ->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() === 1) {
                return (int) $jobId;
            }

            if (in_array((string) $existingDeployment['status'], ['queued', 'executing', 'error'], true)
                && $this->sameRequestedNode($existingDeployment, (int) $panelId, $displayName, $fqdn, $listenPort, $sftpPort)) {
                $jobId = $this->queue->enqueueNodeCreation(
                    $userId,
                    $serverId,
                    (int) $existingDeployment['id'],
                    $ipAddress,
                );
                if (! $this->deployments->update((int) $existingDeployment['id'], [
                    'job_id' => $jobId,
                    'status' => 'queued',
                    'last_error' => null,
                    ...$this->planPersistenceFields($plan),
                ])) {
                    throw new JobException('The existing node plan could not be queued again.');
                }
                $this->audit->record(
                    $userId,
                    'pelican_node.requeued',
                    'pelican_node_deployment',
                    (int) $existingDeployment['id'],
                    $ipAddress,
                    ['server_id' => $serverId, 'job_id' => $jobId],
                );

                return $jobId;
            }

            throw new ServerException('A node plan already exists for this server. Use the same node fields for a safe retry, or review its completed status.');
        }

        $this->database->transBegin();
        try {
            $locked = $this->database->query('SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE', [$serverId, $userId])->getRowArray();
            if (! is_array($locked)) {
                throw new ServerNotFoundException();
            }

            $deploymentId = $this->deployments->insert([
                'user_id' => $userId,
                'server_id' => $serverId,
                'pelican_panel_id' => (int) $panelId,
                'status' => 'queued',
                'display_name' => $displayName,
                'fqdn' => $fqdn,
                'scheme' => 'https',
                'behind_proxy' => 0,
                'daemon_listen_port' => $listenPort,
                'daemon_sftp_port' => $sftpPort,
                'daemon_base' => NodeResourcePlan::VOLUMES_PATH,
                'upload_size_mb' => 256,
                ...$this->planPersistenceFields($plan),
            ], true);
            if ($deploymentId === false) {
                throw new JobException('The node plan could not be saved.');
            }
            $deploymentId = (int) $deploymentId;
            $jobId = $this->queue->enqueueNodeCreation($userId, $serverId, $deploymentId, $ipAddress);
            if (! $this->deployments->update($deploymentId, ['job_id' => $jobId])) {
                throw new JobException('The node plan could not be linked to the job.');
            }
            $this->audit->record($userId, 'pelican_node.queued', 'pelican_node_deployment', $deploymentId, $ipAddress, [
                'server_id' => $serverId,
                'pelican_panel_id' => (int) $panelId,
                'fqdn' => $fqdn,
                'memory_limit_mb' => $plan->memoryLimitMiB,
                'disk_limit_mb' => $plan->diskLimitMiB,
                'memory_overallocate' => 0,
                'disk_overallocate' => 0,
                'cpu_limit' => 0,
            ]);
            if (! $this->database->transCommit()) {
                throw new JobException('The node plan transaction failed.');
            }

            return $jobId;
        } catch (Throwable $exception) {
            $this->database->transRollback();
            if ($exception instanceof ServerException || $exception instanceof JobException) {
                throw $exception;
            }

            throw new JobException('Node creation could not be queued.', previous: $exception);
        }
    }

    public function executeForJob(
        int $deploymentId,
        int $serverId,
        int $userId,
        ?callable $progress = null,
    ): void {
        $deployment = $this->ownedDeployment($deploymentId, $serverId, $userId);
        $this->deployments->update($deploymentId, ['status' => 'executing', 'last_error' => null]);

        try {
            $this->notify($progress, 'revalidate', 'running', 'Revalidating the server, Panel, and existing nodes before remote changes.');
            $this->assertServerReady($serverId, $userId);
            $this->assertPortsAvailable(
                $this->latestPreflightForUser($serverId, $userId),
                [(int) $deployment['daemon_listen_port'], (int) $deployment['daemon_sftp_port']],
            );
            $panelDetails = $this->panelConnection->validateAndSynchronize((int) $deployment['pelican_panel_id'], $userId);
            $this->assertPanelReady($panelDetails, true);
            $this->notify($progress, 'revalidate', 'completed', 'The Panel connection and Node permissions have been revalidated.');

            $this->notify($progress, 'resources', 'running', 'Calculating node limits from the latest read-only preflight.');
            $plan = $this->freshResourcePlan($serverId, $userId);
            $this->deployments->update($deploymentId, $this->planPersistenceFields($plan));
            $deployment = $this->ownedDeployment($deploymentId, $serverId, $userId);
            $this->notify($progress, 'resources', 'completed', sprintf(
                'Locked policy: RAM %d MiB, disk %d MiB, 0%% overallocate, and unlimited CPU.',
                $plan->memoryLimitMiB,
                $plan->diskLimitMiB,
            ));

            $panel = $this->ownedPanel((int) $deployment['pelican_panel_id'], $userId);
            $apiKey = $this->panelCredentials->revealApiKeyForExecution((int) $panel['id'], $userId);
            $remoteNodeId = $deployment['remote_node_id'] === null ? null : (int) $deployment['remote_node_id'];

            $this->notify($progress, 'creating_node', 'running', 'Checking idempotency and creating the node if needed.');
            if ($remoteNodeId === null) {
                $remoteNodeId = $this->findDeploymentNode($panel, $apiKey, $deployment);
            }
            if ($remoteNodeId === null) {
                [$remoteNodeId, $remoteUuid] = $this->createRemoteNode($panel, $apiKey, $deployment);
                if (! $this->deployments->update($deploymentId, [
                    'remote_node_id' => $remoteNodeId,
                    'remote_node_uuid' => $remoteUuid,
                ])) {
                    throw new JobException('The remote node was created, but its identity could not be saved locally.');
                }
                $this->notify($progress, 'creating_node', 'completed', 'Pelican node #' . $remoteNodeId . ' was created.');
            } else {
                $this->deployments->update($deploymentId, ['remote_node_id' => $remoteNodeId]);
                $this->notify($progress, 'creating_node', 'completed', 'Existing idempotent node #' . $remoteNodeId . ' is being used.');
            }

            $this->notify($progress, 'retrieving_configuration', 'running', 'Retrieving the sensitive Wings configuration directly from Panel.');
            [$configurationJson, $configurationUuid] = $this->retrieveConfiguration($panel, $apiKey, $remoteNodeId);
            $now = gmdate('Y-m-d H:i:s');
            if (! $this->deployments->update($deploymentId, [
                'remote_node_uuid' => $configurationUuid,
                'wings_config_ciphertext' => $this->encryption->encrypt($configurationJson, $this->configurationContext($deploymentId)),
                'configuration_retrieved_at' => $now,
            ])) {
                throw new JobException('The Wings configuration could not be stored encrypted.');
            }
            $this->notify($progress, 'retrieving_configuration', 'completed', 'The Wings configuration has been validated and stored encrypted.');

            $this->notify($progress, 'persisting', 'running', 'Synchronizing secure node metadata and the local server link.');
            $this->panelConnection->validateAndSynchronize((int) $panel['id'], $userId);
            $this->panelConnection->assignNodeServer((int) $panel['id'], $remoteNodeId, $userId, $serverId);
            $this->deployments->update($deploymentId, ['status' => 'configuration_ready', 'last_error' => null]);
            $this->audit->record($userId, 'pelican_node.configuration_ready', 'pelican_node_deployment', $deploymentId, null, [
                'server_id' => $serverId,
                'pelican_panel_id' => (int) $panel['id'],
                'remote_node_id' => $remoteNodeId,
                'configuration_encrypted' => true,
            ]);
            $this->notify($progress, 'persisting', 'completed', 'The node link has been saved. No Wings files have been written yet.');
        } catch (Throwable $exception) {
            $message = mb_substr($this->redactor->redact($exception->getMessage()), 0, 2_000, 'UTF-8');
            $this->deployments->update($deploymentId, ['status' => 'error', 'last_error' => $message]);
            throw $exception;
        }
    }

    public function revealConfigurationForExecution(int $deploymentId, int $serverId, int $userId): string
    {
        $deployment = $this->ownedDeployment($deploymentId, $serverId, $userId);
        $ciphertext = $deployment['wings_config_ciphertext'] ?? null;
        if ((string) $deployment['status'] !== 'configuration_ready' || ! is_string($ciphertext) || $ciphertext === '') {
            throw new ServerException('The Wings configuration is not ready.');
        }

        return $this->encryption->decrypt($ciphertext, $this->configurationContext($deploymentId));
    }

    /** @return array<string, mixed>|null */
    public function latestForUser(int $serverId, int $userId): ?array
    {
        $this->serverService->executionRecordForUser($serverId, $userId);
        $row = $this->deployments->where('server_id', $serverId)->where('user_id', $userId)->orderBy('id', 'DESC')->first();

        return is_array($row) ? $this->safeDeployment($row) : null;
    }

    private function assertServerReady(int $serverId, int $userId): array
    {
        $server = $this->serverService->executionRecordForUser($serverId, $userId);
        if (! in_array((string) ($server['deployment_role'] ?? ''), ['node', 'panel_node'], true)) {
            throw new ServerException('The server role must be Node or Panel + Node.');
        }
        if ((string) $server['preflight_status'] !== 'passed') {
            throw new ServerException('A successful read-only preflight is required before node creation.');
        }
        $wings = $this->components->where('server_id', $serverId)->where('user_id', $userId)->where('component', 'wings')->first();
        if (! is_array($wings) || (bool) $wings['installed'] || (string) $wings['status'] !== 'not_installed') {
            throw new ServerException('Wings must be safely observed as not installed before a new node can be created.');
        }

        return $server;
    }

    /** @param array<string, mixed> $panel */
    private function assertPanelReady(array $panel, bool $execution = false): void
    {
        if (! $this->panelAllowsNodeCreation($panel)) {
            throw new ($execution ? NonRetryableJobException::class : ServerException::class)(
                'The Panel lacks valid Node Read/Write permissions, or Allocation access was explicitly denied.',
            );
        }
        if (! $execution) {
            $this->assertFreshTimestamp((string) ($panel['last_validated_at'] ?? ''), 'The Panel validation is older than 24 hours. Test the connection again.');
        }
    }

    /** @param array<string, mixed> $panel */
    private function panelAllowsNodeCreation(array $panel): bool
    {
        $permissions = is_array($panel['permissions'] ?? null) ? $panel['permissions'] : [];

        return in_array((string) ($panel['connection_status'] ?? ''), ['connected', 'limited'], true)
            && ($permissions['nodes_read'] ?? null) === 'granted'
            && ($permissions['nodes_write'] ?? null) === 'granted'
            && ($permissions['allocations_read'] ?? null) !== 'missing'
            && ($permissions['allocations_write'] ?? null) !== 'missing';
    }

    private function freshResourcePlan(int $serverId, int $userId): NodeResourcePlan
    {
        $preflight = $this->latestPreflightForUser($serverId, $userId);
        if (! is_array($preflight)) {
            throw new ServerException('No preflight observation is available.');
        }
        $this->assertFreshTimestamp((string) ($preflight['observed_at'] ?? ''), 'Preflight is older than 24 hours. Run it again.');

        return $this->resourcePolicy->calculate($preflight);
    }

    /** @return array<string, mixed>|null */
    private function latestPreflightForUser(int $serverId, int $userId): ?array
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
            ->where('user_id', $userId)
            ->where('run_id', (string) $latest['run_id'])
            ->orderBy('id', 'ASC')
            ->findAll();
        $result = ['run_id' => (string) $latest['run_id'], 'observed_at' => (string) $latest['observed_at']];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            try {
                $result[(string) $row['observation_key']] = json_decode(
                    (string) $row['value_json'],
                    true,
                    32,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException) {
                $result[(string) $row['observation_key']] = null;
            }
        }

        return $result;
    }

    private function assertFreshTimestamp(string $timestamp, string $message): void
    {
        try {
            $observed = new DateTimeImmutable($timestamp, new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw new ServerException($message);
        }
        $age = time() - $observed->getTimestamp();
        if ($timestamp === '' || $age > self::MAX_OBSERVATION_AGE_SECONDS || $age < -300) {
            throw new ServerException($message);
        }
    }

    /** @return array<string, int|string> */
    private function planPersistenceFields(NodeResourcePlan $plan): array
    {
        return [
            'memory_total_bytes' => $plan->memoryTotalBytes,
            'memory_limit_mb' => $plan->memoryLimitMiB,
            'memory_overallocate' => 0,
            'disk_total_bytes' => $plan->diskTotalBytes,
            'disk_limit_mb' => $plan->diskLimitMiB,
            'disk_overallocate' => 0,
            'cpu_limit' => 0,
            'disk_filesystem' => $plan->diskFilesystem,
            'disk_mount_point' => $plan->diskMountPoint,
            'preflight_run_id' => $plan->preflightRunId,
            'preflight_observed_at' => $plan->observedAt,
        ];
    }

    /** @param array<string, mixed> $deployment */
    private function sameRequestedNode(
        array $deployment,
        int $panelId,
        string $displayName,
        string $fqdn,
        int $listenPort,
        int $sftpPort,
    ): bool {
        return (int) $deployment['pelican_panel_id'] === $panelId
            && hash_equals((string) $deployment['display_name'], $displayName)
            && hash_equals((string) $deployment['fqdn'], $fqdn)
            && (int) $deployment['daemon_listen_port'] === $listenPort
            && (int) $deployment['daemon_sftp_port'] === $sftpPort;
    }

    /** @param array<string, mixed>|null $preflight @param list<int> $ports */
    private function assertPortsAvailable(?array $preflight, array $ports): void
    {
        $lines = is_array($preflight['network']['listening_ports'] ?? null) ? $preflight['network']['listening_ports'] : [];
        foreach ($ports as $port) {
            foreach ($lines as $line) {
                if (is_string($line) && preg_match('/(?:^|[\[\]:.*])' . preg_quote((string) $port, '/') . '(?:\s|$)/', $line) === 1) {
                    throw new ServerException('Port ' . $port . ' is already in use according to the latest preflight.');
                }
            }
        }
    }

    /** @param array<string, mixed> $panel @param array<string, mixed> $deployment */
    private function findDeploymentNode(array $panel, string $apiKey, array $deployment): ?int
    {
        $response = $this->api->request((string) $panel['base_url'], $apiKey, 'GET', '/api/application/nodes', [
            'filter[fqdn]' => (string) $deployment['fqdn'], 'per_page' => 100, 'page' => 1,
        ]);
        if ($response->statusCode === 401 || $response->statusCode === 403) {
            throw new NonRetryableJobException('Pelican rejected the API key or Node Read permission during the idempotency check.');
        }
        if ($response->statusCode !== 200) {
            throw new JobException('Pelican returned HTTP ' . $response->statusCode . ' during the idempotency check.');
        }
        $data = $this->decodeApiData($response, 'Pelican returned invalid JSON during the node check.');
        $marker = $this->deploymentMarker((int) $deployment['id']);
        foreach ($data as $item) {
            $attributes = is_array($item) && is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            if (strtolower(rtrim((string) ($attributes['fqdn'] ?? ''), '.')) !== (string) $deployment['fqdn']) {
                continue;
            }
            $id = filter_var($attributes['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ((string) ($attributes['description'] ?? '') === $marker && $id !== false) {
                return (int) $id;
            }

            throw new NonRetryableJobException('An existing Panel node already uses the same FQDN. Link the server to it instead of creating a duplicate node.');
        }

        return null;
    }

    /** @param array<string, mixed> $panel @param array<string, mixed> $deployment @return array{0:int,1:?string} */
    private function createRemoteNode(array $panel, string $apiKey, array $deployment): array
    {
        $payload = [
            'name' => (string) $deployment['display_name'],
            'description' => $this->deploymentMarker((int) $deployment['id']),
            'public' => true,
            'fqdn' => (string) $deployment['fqdn'],
            'scheme' => 'https',
            'behind_proxy' => false,
            'memory' => (int) $deployment['memory_limit_mb'],
            'memory_overallocate' => 0,
            'disk' => (int) $deployment['disk_limit_mb'],
            'disk_overallocate' => 0,
            'cpu' => 0,
            'cpu_overallocate' => 0,
            'upload_size' => 256,
            'daemon_base' => NodeResourcePlan::VOLUMES_PATH,
            'daemon_sftp' => (int) $deployment['daemon_sftp_port'],
            'daemon_listen' => (int) $deployment['daemon_listen_port'],
            'daemon_connect' => (int) $deployment['daemon_listen_port'],
            'maintenance_mode' => false,
        ];
        $response = $this->api->request((string) $panel['base_url'], $apiKey, 'POST', '/api/application/nodes', [], $payload);
        if ($response->statusCode === 401 || $response->statusCode === 403) {
            throw new NonRetryableJobException('Pelican rejected Node Write during node creation.');
        }
        if ($response->statusCode === 422) {
            throw new NonRetryableJobException('Pelican rejected the locked node configuration. Check the FQDN and ports.');
        }
        if ($response->statusCode !== 201) {
            throw new JobException('Pelican returned HTTP ' . $response->statusCode . ' during node creation.');
        }
        $data = $this->decodeApiData($response, 'Pelican returned an invalid response after node creation.');
        $item = is_array($data[0] ?? null) ? $data[0] : [];
        $attributes = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
        $id = filter_var($attributes['id'] ?? $item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new JobException('Pelican created the node without a valid node ID in the response.');
        }
        $uuid = is_string($attributes['uuid'] ?? null) ? mb_substr($attributes['uuid'], 0, 64, 'UTF-8') : null;

        return [(int) $id, $uuid];
    }

    /** @param array<string, mixed> $panel @return array{0:string,1:?string} */
    private function retrieveConfiguration(array $panel, string $apiKey, int $remoteNodeId): array
    {
        $response = $this->api->request(
            (string) $panel['base_url'], $apiKey, 'GET', '/api/application/nodes/' . $remoteNodeId . '/configuration',
        );
        if ($response->statusCode === 401 || $response->statusCode === 403) {
            throw new NonRetryableJobException('Pelican rejected the Wings configuration read request.');
        }
        if ($response->statusCode !== 200) {
            throw new JobException('Pelican returned HTTP ' . $response->statusCode . ' while retrieving the Wings configuration.');
        }
        try {
            $configuration = json_decode($response->body, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JobException('Pelican returned an invalid Wings configuration.', previous: $exception);
        }
        if (! is_array($configuration)
            || ! is_string($configuration['token_id'] ?? null) || $configuration['token_id'] === ''
            || ! is_string($configuration['token'] ?? null) || $configuration['token'] === ''
            || ! is_string($configuration['remote'] ?? null) || $configuration['remote'] === '') {
            throw new JobException('Pelican returned an incomplete Wings configuration.');
        }
        $uuid = is_string($configuration['uuid'] ?? null) ? mb_substr($configuration['uuid'], 0, 64, 'UTF-8') : null;

        return [json_encode($configuration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $uuid];
    }

    /** @return list<array<string, mixed>> */
    private function decodeApiData(PelicanPanelApiResponse $response, string $message): array
    {
        try {
            $decoded = json_decode($response->body, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JobException($message, previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new JobException($message);
        }
        $data = $decoded['data'] ?? null;
        if (! is_array($data) && is_array($decoded['attributes'] ?? null)) {
            return [$decoded];
        }
        if (! is_array($data)) {
            throw new JobException($message);
        }
        if (array_is_list($data)) {
            return array_values(array_filter($data, 'is_array'));
        }

        return [$data];
    }

    /** @return array<string, mixed> */
    private function ownedPanel(int $panelId, int $userId): array
    {
        $panel = $this->panels->where('id', $panelId)->where('user_id', $userId)->first();
        if (! is_array($panel)) {
            throw new NonRetryableJobException('The selected Pelican Panel no longer exists.');
        }

        return $panel;
    }

    /** @return array<string, mixed> */
    private function ownedDeployment(int $deploymentId, int $serverId, int $userId): array
    {
        $deployment = $this->deployments->where('id', $deploymentId)->where('server_id', $serverId)->where('user_id', $userId)->first();
        if (! is_array($deployment)) {
            throw new NonRetryableJobException('The node plan does not exist or does not belong to the job.');
        }

        return $deployment;
    }

    /** @return array<string, mixed> */
    private function safeDeployment(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'server_id' => (int) $row['server_id'],
            'pelican_panel_id' => (int) $row['pelican_panel_id'],
            'job_id' => $row['job_id'] === null ? null : (int) $row['job_id'],
            'remote_node_id' => $row['remote_node_id'] === null ? null : (int) $row['remote_node_id'],
            'status' => (string) $row['status'],
            'display_name' => (string) $row['display_name'],
            'fqdn' => (string) $row['fqdn'],
            'memory_total_bytes' => (int) $row['memory_total_bytes'],
            'memory_limit_mb' => (int) $row['memory_limit_mb'],
            'memory_overallocate' => 0,
            'disk_total_bytes' => (int) $row['disk_total_bytes'],
            'disk_limit_mb' => (int) $row['disk_limit_mb'],
            'disk_overallocate' => 0,
            'cpu_limit' => 0,
            'disk_filesystem' => (string) $row['disk_filesystem'],
            'disk_mount_point' => (string) $row['disk_mount_point'],
            'preflight_run_id' => (string) $row['preflight_run_id'],
            'preflight_observed_at' => (string) $row['preflight_observed_at'],
            'has_wings_configuration' => is_string($row['wings_config_ciphertext'] ?? null) && $row['wings_config_ciphertext'] !== '',
            'configuration_retrieved_at' => $row['configuration_retrieved_at'] === null ? null : (string) $row['configuration_retrieved_at'],
            'last_error' => $row['last_error'] === null ? null : (string) $row['last_error'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function validateFqdn(string $fqdn): string
    {
        $fqdn = strtolower(rtrim(trim($fqdn), '.'));
        if (strlen($fqdn) > 253 || ! str_contains($fqdn, '.')
            || preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+\z/', $fqdn) !== 1) {
            throw new ServerException('The node FQDN is invalid. Use a fully qualified ASCII domain name without a protocol.');
        }

        return $fqdn;
    }

    private function validatePort(mixed $value, string $label): int
    {
        $port = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65_535]]);
        if ($port === false) {
            throw new ServerException($label . ' must be between 1 and 65535.');
        }

        return (int) $port;
    }

    private function deploymentMarker(int $deploymentId): string
    {
        return 'Pelican Deployment Manager deployment #' . $deploymentId;
    }

    private function configurationContext(int $deploymentId): string
    {
        return 'pelican_node_deployments.' . $deploymentId . '.wings_configuration';
    }

    private function notify(?callable $progress, string $key, string $status, string $message): void
    {
        if ($progress !== null) {
            $progress($key, $status, $message);
        }
    }
}
