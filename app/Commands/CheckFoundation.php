<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\ExternalConfiguration;
use Config\Services;
use Throwable;

final class CheckFoundation extends BaseCommand
{
    protected $group = 'Deployment Manager';
    protected $name = 'deployment:check';
    protected $description = 'Checks external configuration, MariaDB, migrations and encryption.';

    /**
     * @param list<string> $params
     */
    public function run(array $params): void
    {
        $path = ExternalConfiguration::path();
        CLI::write('External configuration: ' . $path);

        if (! is_file($path)) {
            CLI::error('Missing external configuration. Run scripts/create-config.php.');

            return;
        }

        if (DIRECTORY_SEPARATOR === '/') {
            $permissions = fileperms($path);

            if ($permissions !== false && ($permissions & 0o077) !== 0) {
                CLI::error('Configuration permissions are too broad; use chmod 600.');

                return;
            }
        }

        try {
            $database = db_connect();
            $database->query('SELECT 1');
            CLI::write('MariaDB connection: OK', 'green');

            $requiredTables = [
                'users',
                'roles',
                'user_roles',
                'sessions',
                'login_attempts',
                'audit_logs',
                'security_events',
                'ssh_credentials',
                'cloudflare_accounts',
                'cloudflare_zones',
                'dns_operations',
                'dns_records',
                'ssl_certificates',
                'pelican_panels',
                'pelican_panel_nodes',
                'pelican_node_deployments',
                'pelican_wings_operations',
                'servers',
                'server_domains',
                'server_fingerprints',
                'server_observations',
                'server_ip_addresses',
                'provisioning_jobs',
                'job_steps',
                'job_logs',
                'server_locks',
                'pelican_releases',
                'pelican_latest_versions',
                'release_checks',
                'server_components',
                'server_runtime_statuses',
                'component_update_histories',
            ];

            $missingTables = array_values(array_filter(
                $requiredTables,
                static fn (string $table): bool => ! $database->tableExists($table),
            ));

            if ($missingTables !== []) {
                CLI::error('Missing migrations: ' . implode(', ', $missingTables));

                return;
            }

            CLI::write('Foundation migrations: OK', 'green');

            foreach (['auto_update_last_local_date', 'auto_update_next_at'] as $field) {
                if (! $database->fieldExists($field, 'server_components')) {
                    CLI::error('Missing Phase 14 migration field: server_components.' . $field);

                    return;
                }
            }

            $encryption = Services::encryptionService();
            $probe      = $encryption->encrypt('configuration-check', 'diagnostics.probe');

            if ($encryption->decrypt($probe, 'diagnostics.probe') !== 'configuration-check') {
                CLI::error('Encryption roundtrip failed.');

                return;
            }

            CLI::write('Authenticated encryption: OK', 'green');
            $discovery = Services::pelicanVersionDetector()->parse(<<<'OUTPUT'
PDM_PELICAN_DISCOVERY_V1
panel_state=absent
panel_version_b64=
panel_service=not_found
wings_state=absent
wings_version_b64=
wings_service=not_found
wings_config=absent
OUTPUT);

            if ($discovery['panel']['state'] !== 'absent' || $discovery['wings']['state'] !== 'absent') {
                CLI::error('Pelican discovery self-check failed.');

                return;
            }

            CLI::write('Production discovery guard: OK', 'green');
            Services::updateHistoryService();
            Services::panelUpdateService();
            Services::wingsLifecycleService();
            Services::jobWorkerService();
            Services::automaticUpdateService();
            Services::releaseCheckCoordinator();
            $userRow = $database->table('users')->select('id')->where('status', 'active')->orderBy('id', 'ASC')->get()->getRowArray();
            if (is_array($userRow)) {
                $userId = (int) $userRow['id'];
                $dashboard = Services::dashboardService()->overviewForUser($userId);
                CLI::write('Tenant dashboard query: OK (' . count($dashboard['servers']) . ' servers)', 'green');
                foreach ($dashboard['servers'] as $serverCard) {
                    $renderedCard = view('components/server_card', ['server' => $serverCard]);
                    if (! str_contains($renderedCard, 'operations-server-card')) {
                        throw new \RuntimeException('Dashboard server card could not be rendered.');
                    }
                }
                CLI::write('Dashboard server-card rendering: OK', 'green');
            }
            CLI::write('Phase 15 service graph: OK', 'green');
            CLI::write('Dashboard, role-aware server workflow and guarded lifecycle services are ready.', 'green');
        } catch (Throwable) {
            CLI::error('Foundation check failed. Review the external configuration and writable logs.');
        }
    }
}
