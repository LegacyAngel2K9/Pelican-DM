<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\ServerException;
use App\Models\PelicanLatestVersionModel;
use App\Models\ServerComponentModel;
use App\Models\ServerModel;
use CodeIgniter\Database\BaseConnection;
use JsonException;
use Throwable;

final readonly class PelicanComponentStateService
{
    public function __construct(
        private ServerService $servers,
        private ServerComponentModel $components,
        private PelicanLatestVersionModel $latestVersions,
        private ServerModel $serverModel,
        private BaseConnection $database,
        private PelicanVersionComparator $versions,
    ) {
    }

    /**
     * @param array<string, array{component:string,state:string,version:?string,installation_path:string,service_status:string,config_status:string}> $observations
     */
    public function observe(int $serverId, int $userId, array $observations, ?string $observedAt = null): void
    {
        $server = $this->servers->executionRecordForUser($serverId, $userId);
        $observedAt ??= gmdate('Y-m-d H:i:s');
        $this->database->transBegin();

        try {
            foreach (['panel', 'wings'] as $component) {
                $observation = $observations[$component] ?? null;

                if (! is_array($observation) || ($observation['component'] ?? null) !== $component) {
                    throw new ServerException('The Pelican discovery result is incomplete.');
                }

                $this->persistObservation($serverId, $userId, $component, $observation, $observedAt);
            }

            $role = (string) ($server['deployment_role'] ?? 'unassigned');
            $wantsPanel = in_array($role, ['panel', 'panel_node'], true);
            $wantsWings = in_array($role, ['node', 'panel_node'], true);
            $panelInstalled = $wantsPanel && ($observations['panel']['state'] ?? null) === 'installed';
            $wingsInstalled = $wantsWings && ($observations['wings']['state'] ?? null) === 'installed';
            $incomplete = ($wantsPanel && ($observations['panel']['state'] ?? null) === 'incomplete')
                || ($wantsWings && ($observations['wings']['state'] ?? null) === 'incomplete');
            $serverStatus = $incomplete ? 'attention_required' : match (true) {
                $panelInstalled && $wingsInstalled => 'panel_wings',
                $panelInstalled                  => 'panel',
                $wingsInstalled                  => 'wings',
                default                          => 'unprovisioned',
            };

            if (! $this->serverModel->update($serverId, ['status' => $serverStatus])) {
                throw new ServerException('The server component status could not be updated.');
            }

            if (! $this->database->transCommit()) {
                throw new ServerException('The Pelican discovery result could not be saved.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof ServerException) {
                throw $exception;
            }

            throw new ServerException('The Pelican discovery result could not be saved.', previous: $exception);
        }
    }

    /** @return array<string, mixed>|null */
    public function statusForUser(int $serverId, int $userId, string $component): ?array
    {
        $this->servers->executionRecordForUser($serverId, $userId);

        if (! in_array($component, ['panel', 'wings'], true)) {
            throw new ServerException('Unknown Pelican component.');
        }

        $row = $this->components
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->where('component', $component)
            ->first();

        if (! is_array($row)) {
            return null;
        }

        unset($row['metadata_json'], $row['app_key_ciphertext']);

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function rawStatus(int $serverId, int $userId, string $component): ?array
    {
        $this->servers->executionRecordForUser($serverId, $userId);

        if (! in_array($component, ['panel', 'wings'], true)) {
            throw new ServerException('Unknown Pelican component.');
        }

        $row = $this->components
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->where('component', $component)
            ->first();

        return is_array($row) ? $row : null;
    }

    /** @param array{component:string,state:string,version:?string,installation_path:string,service_status:string,config_status:string} $observation */
    private function persistObservation(
        int $serverId,
        int $userId,
        string $component,
        array $observation,
        string $observedAt,
    ): void {
        $state = $observation['state'];

        if (! in_array($state, ['absent', 'installed', 'incomplete'], true)) {
            throw new ServerException('Invalid observed Pelican status.');
        }

        $latest = $this->latestVersions->find($component);
        $latestVersion = is_array($latest) && is_string($latest['version'] ?? null)
            ? (string) $latest['version']
            : null;
        $installedVersion = $state === 'installed' ? $observation['version'] : null;
        $status = $this->componentStatus($state, $installedVersion, $latestVersion);
        $health = match (true) {
            $state === 'incomplete' => 'critical',
            $state !== 'installed' => 'unknown',
            $observation['service_status'] === 'active' => 'healthy',
            $component === 'panel' && $observation['service_status'] === 'not_found' => 'unknown',
            default => 'degraded',
        };

        try {
            $metadata = json_encode([
                'discovery_source' => 'ssh',
                'remote_state'     => $state,
                'config_status'    => $observation['config_status'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new ServerException('The Pelican discovery metadata could not be encoded.', previous: $exception);
        }

        $fields = [
            'user_id'            => $userId,
            'status'             => $status,
            'installed'          => $state === 'installed' ? 1 : 0,
            'installed_version'  => $installedVersion,
            'latest_version'     => $latestVersion,
            'version_checked_at' => $observedAt,
            'service_status'     => $observation['service_status'],
            'health_status'      => $health,
            'installation_path'  => $observation['installation_path'],
            'last_observed_at'   => $observedAt,
            'last_error'         => $state === 'incomplete'
                ? 'Existing Pelican files or services are incomplete. Automatic installation and overwriting are blocked.'
                : null,
            'metadata_json'      => $metadata,
        ];
        $existing = $this->components
            ->where('server_id', $serverId)
            ->where('component', $component)
            ->first();

        if (is_array($existing)) {
            if (! $this->components->update((int) $existing['id'], $fields)) {
                throw new ServerException('The Pelican component status could not be updated.');
            }

            return;
        }

        if ($this->components->insert($fields + [
            'server_id' => $serverId,
            'component' => $component,
        ], true) === false) {
            throw new ServerException('The Pelican component status could not be created.');
        }
    }

    private function componentStatus(string $state, ?string $installed, ?string $latest): string
    {
        if ($state === 'absent') {
            return 'not_installed';
        }

        if ($state === 'incomplete') {
            return 'manual_review_required';
        }

        $comparison = $this->versions->compare($installed, $latest);

        if ($installed === null || $comparison === null) {
            return 'installed_unknown_version';
        }

        return $comparison < 0 ? 'update_available' : 'installed';
    }

}
