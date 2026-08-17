<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\CredentialNotFoundException;
use App\Entities\PelicanPanelConnectionException;
use App\Models\PelicanPanelModel;
use App\Models\PelicanPanelNodeModel;
use App\Models\ServerComponentModel;
use App\Models\ServerDomainModel;
use App\Models\ServerModel;
use App\Pelican\Api\PelicanPanelApiClientInterface;
use App\Pelican\Api\PelicanPanelApiResponse;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use JsonException;
use Throwable;

final readonly class PelicanPanelConnectionService
{
    private const MAX_PAGES = 20;
    private const PER_PAGE = 100;

    public function __construct(
        private PelicanPanelModel $panels,
        private PelicanPanelNodeModel $nodes,
        private ServerModel $servers,
        private ServerDomainModel $domains,
        private ServerComponentModel $components,
        private BaseConnection $database,
        private PelicanPanelService $credentials,
        private PelicanPanelApiClientInterface $api,
        private SecretRedactionService $redactor,
        private AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function validateAndSynchronize(int $panelId, int $userId, ?string $ipAddress = null): array
    {
        $panel = $this->ownedPanel($panelId, $userId);
        $apiKey = $this->credentials->revealApiKeyForExecution($panelId, $userId);
        $permissions = [
            'nodes_read'       => 'not_tested',
            'nodes_write'      => 'not_tested',
            'allocations_read' => 'not_tested',
            'allocations_write'=> 'not_tested',
        ];
        $remoteNodes = [];
        $tlsStatus = 'unknown';

        try {
            $firstPage = $this->api->request(
                (string) $panel['base_url'],
                $apiKey,
                'GET',
                '/api/application/nodes',
                ['per_page' => self::PER_PAGE, 'page' => 1],
            );
            $tlsStatus = 'valid';
            $this->throwForAuthenticationFailure($firstPage);

            if ($firstPage->statusCode === 200) {
                $permissions['nodes_read'] = 'granted';
                [$remoteNodes, $totalPages] = $this->parseNodePage($firstPage);

                if ($totalPages > self::MAX_PAGES) {
                    throw new PelicanPanelConnectionException('The Panel returned more node pages than the safety limit permits.');
                }

                for ($page = 2; $page <= $totalPages; $page++) {
                    $response = $this->api->request(
                        (string) $panel['base_url'],
                        $apiKey,
                        'GET',
                        '/api/application/nodes',
                        ['per_page' => self::PER_PAGE, 'page' => $page],
                    );
                    $this->throwForAuthenticationFailure($response);
                    if ($response->statusCode !== 200) {
                        throw new PelicanPanelConnectionException('The Pelican API failed while paginating existing nodes.');
                    }
                    [$pageNodes] = $this->parseNodePage($response);
                    $remoteNodes = [...$remoteNodes, ...$pageNodes];
                }
            } elseif ($firstPage->statusCode === 403) {
                $permissions['nodes_read'] = 'missing';
            } else {
                throw new PelicanPanelConnectionException('The Pelican API returned HTTP ' . $firstPage->statusCode . ' while reading nodes.');
            }

            $nodeWrite = $this->api->request((string) $panel['base_url'], $apiKey, 'POST', '/api/application/nodes', [], []);
            $this->throwForAuthenticationFailure($nodeWrite);
            $permissions['nodes_write'] = $this->classifyWriteProbe($nodeWrite, 'Node Write');

            if ($remoteNodes !== []) {
                $probeNodeId = (int) $remoteNodes[0]['remote_node_id'];
                $allocationPath = '/api/application/nodes/' . $probeNodeId . '/allocations';
                $allocationRead = $this->api->request(
                    (string) $panel['base_url'],
                    $apiKey,
                    'GET',
                    $allocationPath,
                    ['per_page' => 1, 'page' => 1],
                );
                $this->throwForAuthenticationFailure($allocationRead);
                $permissions['allocations_read'] = $this->classifyReadProbe($allocationRead, 'Allocation Read');

                $allocationWrite = $this->api->request((string) $panel['base_url'], $apiKey, 'POST', $allocationPath, [], []);
                $this->throwForAuthenticationFailure($allocationWrite);
                $permissions['allocations_write'] = $this->classifyWriteProbe($allocationWrite, 'Allocation Write');
            }

            $panelMatchMap = $this->serverMatchMap($userId, ['panel', 'panel_node']);
            $nodeMatchMap = $this->serverMatchMap($userId, ['node', 'panel_node']);
            $panelHost = $this->normalizeHost((string) (parse_url((string) $panel['base_url'], PHP_URL_HOST) ?? ''));
            $manualPanelServerId = ($panel['matched_server_source'] ?? 'none') === 'manual'
                ? $this->validRoleServerId($panel['matched_server_id'] ?? null, $userId, ['panel', 'panel_node'])
                : null;
            $matchedPanelServerId = $manualPanelServerId ?? ($panelMatchMap[$panelHost] ?? null);
            $matchedPanelSource = $manualPanelServerId !== null
                ? 'manual'
                : ($matchedPanelServerId === null ? 'none' : 'automatic');
            $observedVersion = $this->panelVersion($matchedPanelServerId, $userId);
            $observedAt = gmdate('Y-m-d H:i:s');

            $existingNodeMatches = $this->existingManualNodeMatches($panelId, $userId);

            foreach ($remoteNodes as &$remoteNode) {
                $remoteNodeId = (int) $remoteNode['remote_node_id'];
                $manualNodeServerId = $this->validRoleServerId($existingNodeMatches[$remoteNodeId] ?? null, $userId, ['node', 'panel_node']);
                $remoteNode['matched_server_id'] = $manualNodeServerId
                    ?? ($nodeMatchMap[$this->normalizeHost((string) $remoteNode['fqdn'])] ?? null);
                $remoteNode['match_source'] = $manualNodeServerId !== null
                    ? 'manual'
                    : ($remoteNode['matched_server_id'] === null ? 'none' : 'automatic');
            }
            unset($remoteNode);

            $connected = ! in_array('missing', $permissions, true)
                && ! in_array('not_tested', $permissions, true);
            $connectionStatus = $connected ? 'connected' : 'limited';
            $validationMessage = $connected
                ? null
                : 'The API key is valid, but all required Node/Allocation permissions could not be confirmed.';

            $this->persistSuccess(
                $panelId,
                $userId,
                $remoteNodes,
                $permissions,
                $connectionStatus,
                $tlsStatus,
                $observedVersion,
                $matchedPanelServerId,
                $matchedPanelSource,
                $validationMessage,
                $observedAt,
                $ipAddress,
            );

            return $this->detailsForUser($panelId, $userId);
        } catch (Throwable $exception) {
            $safeMessage = $this->safeError($exception);
            $status = $exception instanceof PelicanPanelConnectionException
                ? $exception->connectionStatus
                : 'failed';
            $this->persistFailure($panelId, $userId, $status, $tlsStatus, $safeMessage, $ipAddress);

            if ($exception instanceof PelicanPanelConnectionException) {
                throw $exception;
            }

            throw new PelicanPanelConnectionException($safeMessage, $status);
        }
    }

    /** @return array<string, mixed> */
    public function detailsForUser(int $panelId, int $userId): array
    {
        $panel = $this->credentials->findForUser($panelId, $userId);
        $rows = $this->database->table('pelican_panel_nodes pn')
            ->select('pn.*, s.name AS matched_server_name, s.deployment_role AS matched_server_role')
            ->join('servers s', 's.id = pn.matched_server_id AND s.user_id = pn.user_id', 'left')
            ->where('pn.pelican_panel_id', $panelId)
            ->where('pn.user_id', $userId)
            ->orderBy('pn.name', 'ASC')
            ->get()
            ->getResultArray();

        $panel['nodes'] = array_values(array_map(fn (array $row): array => $this->safeNode($row), $rows));

        if ($panel['matched_server_id'] !== null) {
            $matched = $this->servers->where('id', $panel['matched_server_id'])->where('user_id', $userId)->first();
            $panel['matched_server_name'] = is_array($matched) ? (string) $matched['name'] : null;
            $panel['matched_server_role'] = is_array($matched) ? (string) $matched['deployment_role'] : null;
        } else {
            $panel['matched_server_name'] = null;
            $panel['matched_server_role'] = null;
        }

        $ownedServers = $this->servers->where('user_id', $userId)->orderBy('name', 'ASC')->findAll();
        $panel['available_panel_servers'] = $this->safeServerChoices($ownedServers, ['panel', 'panel_node']);
        $panel['available_node_servers'] = $this->safeServerChoices($ownedServers, ['node', 'panel_node']);

        return $panel;
    }

    public function assignPanelServer(int $panelId, int $userId, ?int $serverId, ?string $ipAddress = null): void
    {
        $this->ownedPanel($panelId, $userId);
        $serverId = $serverId === null ? null : $this->requiredRoleServerId($serverId, $userId, ['panel', 'panel_node']);
        $this->database->transBegin();

        try {
            if (! $this->panels->update($panelId, [
                'matched_server_id' => $serverId,
                'matched_server_source' => $serverId === null ? 'none' : 'manual',
                'observed_version' => $this->panelVersion($serverId, $userId),
            ])) {
                throw new PelicanPanelConnectionException('The Panel server link could not be saved.');
            }

            $this->audit->record($userId, 'pelican_panel.server_assigned', 'pelican_panel', $panelId, $ipAddress, [
                'server_id' => $serverId,
                'source' => $serverId === null ? 'none' : 'manual',
            ]);
            if (! $this->database->transCommit()) {
                throw new PelicanPanelConnectionException('The Panel server link transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    public function assignNodeServer(
        int $panelId,
        int $remoteNodeId,
        int $userId,
        ?int $serverId,
        ?string $ipAddress = null,
    ): void {
        $this->ownedPanel($panelId, $userId);
        $node = $this->nodes
            ->where('pelican_panel_id', $panelId)
            ->where('user_id', $userId)
            ->where('remote_node_id', $remoteNodeId)
            ->first();
        if (! is_array($node)) {
            throw new CredentialNotFoundException();
        }

        $serverId = $serverId === null ? null : $this->requiredRoleServerId($serverId, $userId, ['node', 'panel_node']);
        $this->database->transBegin();

        try {
            if (! $this->nodes->update((int) $node['id'], [
                'matched_server_id' => $serverId,
                'match_source' => $serverId === null ? 'none' : 'manual',
            ])) {
                throw new PelicanPanelConnectionException('The Node server link could not be saved.');
            }

            $this->audit->record($userId, 'pelican_panel.node_server_assigned', 'pelican_panel_node', (int) $node['id'], $ipAddress, [
                'pelican_panel_id' => $panelId,
                'remote_node_id' => $remoteNodeId,
                'server_id' => $serverId,
                'source' => $serverId === null ? 'none' : 'manual',
            ]);
            if (! $this->database->transCommit()) {
                throw new PelicanPanelConnectionException('The Node server link transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function ownedPanel(int $panelId, int $userId): array
    {
        $panel = $this->panels->where('id', $panelId)->where('user_id', $userId)->first();
        if (! is_array($panel)) {
            throw new CredentialNotFoundException();
        }

        return $panel;
    }

    private function throwForAuthenticationFailure(PelicanPanelApiResponse $response): void
    {
        if ($response->statusCode === 401) {
            throw new PelicanPanelConnectionException('Pelican rejected the Application API key.', 'invalid');
        }
    }

    private function classifyReadProbe(PelicanPanelApiResponse $response, string $permission): string
    {
        return match ($response->statusCode) {
            200     => 'granted',
            403     => 'missing',
            default => throw new PelicanPanelConnectionException($permission . ' test returned HTTP ' . $response->statusCode . '.'),
        };
    }

    private function classifyWriteProbe(PelicanPanelApiResponse $response, string $permission): string
    {
        return match ($response->statusCode) {
            422     => 'granted',
            403     => 'missing',
            default => throw new PelicanPanelConnectionException($permission . ' test returned HTTP ' . $response->statusCode . ' instead of a safe validation error.'),
        };
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} */
    private function parseNodePage(PelicanPanelApiResponse $response): array
    {
        try {
            $decoded = json_decode($response->body, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new PelicanPanelConnectionException('Pelican returned invalid JSON for the node list.');
        }

        if (! is_array($decoded) || ! isset($decoded['data']) || ! is_array($decoded['data']) || ! array_is_list($decoded['data'])) {
            throw new PelicanPanelConnectionException('Pelican returned an unknown format for the node list.');
        }

        $nodes = [];
        foreach ($decoded['data'] as $item) {
            if (! is_array($item) || ! isset($item['attributes']) || ! is_array($item['attributes'])) {
                throw new PelicanPanelConnectionException('Pelican returned an invalid node record.');
            }
            $nodes[] = $this->normalizeNode($item['attributes']);
        }

        $totalPages = $decoded['meta']['pagination']['total_pages'] ?? 1;
        if (! is_int($totalPages) && ! (is_string($totalPages) && ctype_digit($totalPages))) {
            throw new PelicanPanelConnectionException('Pelican returned invalid pagination metadata.');
        }

        return [$nodes, max(1, (int) $totalPages)];
    }

    /** @param array<string, mixed> $attributes @return array<string, mixed> */
    private function normalizeNode(array $attributes): array
    {
        $id = filter_var($attributes['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = trim((string) ($attributes['name'] ?? ''));
        $fqdn = $this->normalizeHost((string) ($attributes['fqdn'] ?? ''));
        if ($id === false || $name === '' || mb_strlen($name, 'UTF-8') > 191 || $fqdn === '' || strlen($fqdn) > 253) {
            throw new PelicanPanelConnectionException('Pelican returned an invalid identity for a node.');
        }

        $scheme = strtolower((string) ($attributes['scheme'] ?? ''));

        return [
            'remote_node_id'     => (int) $id,
            'uuid'               => $this->nullableString($attributes['uuid'] ?? null, 64),
            'name'               => $name,
            'fqdn'               => $fqdn,
            'scheme'             => in_array($scheme, ['http', 'https'], true) ? $scheme : null,
            'behind_proxy'       => (int) filter_var($attributes['behind_proxy'] ?? false, FILTER_VALIDATE_BOOL),
            'maintenance_mode'   => (int) filter_var($attributes['maintenance_mode'] ?? false, FILTER_VALIDATE_BOOL),
            'daemon_listen_port' => $this->nullableInteger($attributes['daemon_listen'] ?? null, 1, 65_535),
            'daemon_sftp_port'   => $this->nullableInteger($attributes['daemon_sftp'] ?? null, 1, 65_535),
            'memory_mb'          => $this->nullableInteger($attributes['memory'] ?? null, 0, PHP_INT_MAX),
            'disk_mb'            => $this->nullableInteger($attributes['disk'] ?? null, 0, PHP_INT_MAX),
            'cpu_percent'        => $this->nullableInteger($attributes['cpu'] ?? null, 0, 2_147_483_647),
        ];
    }

    /** @param list<string> $allowedRoles @return array<string, int> */
    private function serverMatchMap(int $userId, array $allowedRoles): array
    {
        $map = [];
        $servers = $this->servers->where('user_id', $userId)->orderBy('id', 'ASC')->findAll();
        foreach ($servers as $server) {
            if (is_array($server) && in_array((string) $server['deployment_role'], $allowedRoles, true)) {
                $host = $this->normalizeHost((string) $server['host']);
                if ($host !== '' && ! isset($map[$host])) {
                    $map[$host] = (int) $server['id'];
                }
            }
        }

        $domains = $this->domains->where('user_id', $userId)->orderBy('id', 'ASC')->findAll();
        foreach ($domains as $domain) {
            if (is_array($domain) && in_array((int) $domain['server_id'], array_values($map), true)) {
                $host = $this->normalizeHost((string) $domain['domain']);
                if ($host !== '' && ! isset($map[$host])) {
                    $map[$host] = (int) $domain['server_id'];
                }
            }
        }

        return $map;
    }

    private function panelVersion(?int $serverId, int $userId): ?string
    {
        if ($serverId === null) {
            return null;
        }

        $component = $this->components
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->where('component', 'panel')
            ->where('installed', 1)
            ->first();

        return is_array($component) && is_string($component['installed_version']) && $component['installed_version'] !== ''
            ? $component['installed_version']
            : null;
    }

    /** @return array<int, int> */
    private function existingManualNodeMatches(int $panelId, int $userId): array
    {
        $rows = $this->nodes
            ->where('pelican_panel_id', $panelId)
            ->where('user_id', $userId)
            ->where('match_source', 'manual')
            ->findAll();
        $matches = [];
        foreach ($rows as $row) {
            if (is_array($row) && $row['matched_server_id'] !== null) {
                $matches[(int) $row['remote_node_id']] = (int) $row['matched_server_id'];
            }
        }

        return $matches;
    }

    /** @param list<string> $allowedRoles */
    private function validRoleServerId(mixed $serverId, int $userId, array $allowedRoles): ?int
    {
        $validated = filter_var($serverId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($validated === false) {
            return null;
        }

        $server = $this->servers->where('id', (int) $validated)->where('user_id', $userId)->first();

        return is_array($server) && in_array((string) $server['deployment_role'], $allowedRoles, true)
            ? (int) $validated
            : null;
    }

    /** @param list<string> $allowedRoles */
    private function requiredRoleServerId(int $serverId, int $userId, array $allowedRoles): int
    {
        $validated = $this->validRoleServerId($serverId, $userId, $allowedRoles);
        if ($validated === null) {
            throw new PelicanPanelConnectionException('The selected server does not belong to the account or has the wrong server role.');
        }

        return $validated;
    }

    /** @param list<array<string, mixed>> $servers @param list<string> $allowedRoles @return list<array<string, mixed>> */
    private function safeServerChoices(array $servers, array $allowedRoles): array
    {
        $choices = [];
        foreach ($servers as $server) {
            if (is_array($server) && in_array((string) $server['deployment_role'], $allowedRoles, true)) {
                $choices[] = [
                    'id' => (int) $server['id'],
                    'name' => (string) $server['name'],
                    'host' => (string) $server['host'],
                    'deployment_role' => (string) $server['deployment_role'],
                ];
            }
        }

        return $choices;
    }

    /** @param list<array<string, mixed>> $remoteNodes @param array<string, string> $permissions */
    private function persistSuccess(
        int $panelId,
        int $userId,
        array $remoteNodes,
        array $permissions,
        string $connectionStatus,
        string $tlsStatus,
        ?string $observedVersion,
        ?int $matchedPanelServerId,
        string $matchedPanelSource,
        ?string $validationMessage,
        string $observedAt,
        ?string $ipAddress,
    ): void {
        $this->database->transBegin();

        try {
            if (! $this->panels->update($panelId, [
                'connection_status'     => $connectionStatus,
                'tls_status'            => $tlsStatus,
                'observed_version'      => $observedVersion,
                'permissions_json'      => json_encode($permissions, JSON_THROW_ON_ERROR),
                'matched_server_id'     => $matchedPanelServerId,
                'matched_server_source' => $matchedPanelSource,
                'last_validated_at'     => $observedAt,
                'last_validation_error' => $validationMessage,
            ])) {
                throw new PelicanPanelConnectionException('The Panel validation could not be saved.');
            }

            $this->database->table('pelican_panel_nodes')->where('pelican_panel_id', $panelId)->where('user_id', $userId)->delete();
            foreach ($remoteNodes as $node) {
                $node += ['pelican_panel_id' => $panelId, 'user_id' => $userId, 'observed_at' => $observedAt];
                if ($this->nodes->insert($node, true) === false) {
                    throw new PelicanPanelConnectionException('The observed node list could not be saved.');
                }
            }

            $this->audit->record($userId, 'pelican_panel.validated', 'pelican_panel', $panelId, $ipAddress, [
                'connection_status' => $connectionStatus,
                'tls_status'        => $tlsStatus,
                'permissions'       => $permissions,
                'node_count'        => count($remoteNodes),
            ]);

            if (! $this->database->transCommit()) {
                throw new PelicanPanelConnectionException('The Panel validation transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    private function persistFailure(
        int $panelId,
        int $userId,
        string $status,
        string $tlsStatus,
        string $message,
        ?string $ipAddress,
    ): void {
        $this->database->transBegin();
        try {
            $this->panels->update($panelId, [
                'connection_status'     => in_array($status, ['invalid', 'failed'], true) ? $status : 'failed',
                'tls_status'            => $tlsStatus,
                'permissions_json'      => json_encode([
                    'nodes_read' => 'not_tested', 'nodes_write' => 'not_tested',
                    'allocations_read' => 'not_tested', 'allocations_write' => 'not_tested',
                ]),
                'last_validated_at'     => gmdate('Y-m-d H:i:s'),
                'last_validation_error' => mb_substr($message, 0, 2_000, 'UTF-8'),
            ]);
            $this->audit->record($userId, 'pelican_panel.validation_failed', 'pelican_panel', $panelId, $ipAddress, [
                'connection_status' => $status,
                'tls_status'        => $tlsStatus,
                'error'             => $message,
            ]);
            $this->database->transCommit();
        } catch (Throwable) {
            $this->database->transRollback();
        }
    }

    /** @return array<string, mixed> */
    private function safeNode(array $row): array
    {
        return [
            'remote_node_id'     => (int) $row['remote_node_id'],
            'uuid'               => $row['uuid'] === null ? null : (string) $row['uuid'],
            'name'               => (string) $row['name'],
            'fqdn'               => (string) $row['fqdn'],
            'scheme'             => $row['scheme'] === null ? null : (string) $row['scheme'],
            'behind_proxy'       => (bool) $row['behind_proxy'],
            'maintenance_mode'   => (bool) $row['maintenance_mode'],
            'daemon_listen_port' => $row['daemon_listen_port'] === null ? null : (int) $row['daemon_listen_port'],
            'daemon_sftp_port'   => $row['daemon_sftp_port'] === null ? null : (int) $row['daemon_sftp_port'],
            'memory_mb'          => $row['memory_mb'] === null ? null : (int) $row['memory_mb'],
            'disk_mb'            => $row['disk_mb'] === null ? null : (int) $row['disk_mb'],
            'cpu_percent'        => $row['cpu_percent'] === null ? null : (int) $row['cpu_percent'],
            'matched_server_id'  => $row['matched_server_id'] === null ? null : (int) $row['matched_server_id'],
            'match_source'       => isset($row['match_source']) ? (string) $row['match_source'] : 'none',
            'matched_server_name'=> $row['matched_server_name'] === null ? null : (string) $row['matched_server_name'],
            'matched_server_role'=> $row['matched_server_role'] === null ? null : (string) $row['matched_server_role'],
            'observed_at'        => (string) $row['observed_at'],
        ];
    }

    private function nullableString(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $maxLength, 'UTF-8');
    }

    private function nullableInteger(mixed $value, int $minimum, int $maximum): ?int
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => $maximum]]);

        return $validated === false ? null : (int) $validated;
    }

    private function normalizeHost(string $host): string
    {
        return strtolower(rtrim(trim($host, " \t\n\r\0\x0B[]"), '.'));
    }

    private function safeError(Throwable $exception): string
    {
        $message = $this->redactor->redact($exception->getMessage());

        return $message === '' ? 'Pelican Panel could not be validated.' : mb_substr($message, 0, 2_000, 'UTF-8');
    }
}
