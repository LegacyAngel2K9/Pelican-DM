<?php
declare(strict_types=1);
namespace App\Jobs;
use App\Entities\NonRetryableJobException;
use App\Services\PreflightService;
use App\Services\PanelInstallationService;
use App\Services\PanelUpdateService;
use App\Services\PelicanNodeProvisioningService;
use App\Services\WingsLifecycleService;
use App\Services\DnsSslManagementService;
use App\Services\ServerStatusRefreshService;
use JsonException;
final readonly class ProvisioningJobExecutor implements JobExecutorInterface
{
    public function __construct(
        private PreflightService $preflight,
        private PanelInstallationService $panelInstallation,
        private PanelUpdateService $panelUpdate,
        private PelicanNodeProvisioningService $nodeProvisioning,
        private WingsLifecycleService $wingsLifecycle,
        private DnsSslManagementService $dnsSsl,
        private ServerStatusRefreshService $statusRefresh,
    ){}
    public function execute(array $job,JobExecutionContext $context):void
    {
        if($job['type']==='install_panel'){
            $context->initialize([
                ['key'=>'dependencies','name'=>'OS dependencies','weight'=>15],['key'=>'database','name'=>'Database','weight'=>10],
                ['key'=>'release','name'=>'Verified release','weight'=>15],['key'=>'composer','name'=>'Composer dependencies','weight'=>10],
                ['key'=>'environment','name'=>'Panel environment','weight'=>10],['key'=>'migrations','name'=>'Database migrations','weight'=>10],
                ['key'=>'runtime','name'=>'Administrator and runtime','weight'=>10],['key'=>'webserver','name'=>'Nginx','weight'=>10],
                ['key'=>'ssl','name'=>'TLS certificate','weight'=>5],['key'=>'healthcheck','name'=>'Panel health check','weight'=>5],
            ]);
            if($context->cancellationRequested())throw new NonRetryableJobException('The job was cancelled before starting.');
            $this->panelInstallation->execute($job,$context);
            return;
        }
        if ($job['type'] === 'update_panel') {
            $context->initialize([
                ['key' => 'revalidate', 'name' => 'Revalidate Panel and target', 'weight' => 10],
                ['key' => 'backup', 'name' => 'Application and database backup', 'weight' => 20],
                ['key' => 'maintenance', 'name' => 'Maintenance mode', 'weight' => 5],
                ['key' => 'release', 'name' => 'Verified Panel release', 'weight' => 15],
                ['key' => 'dependencies', 'name' => 'Locked Composer dependencies', 'weight' => 15],
                ['key' => 'database', 'name' => 'Database migrations', 'weight' => 10],
                ['key' => 'runtime', 'name' => 'Cache and queue restart', 'weight' => 10],
                ['key' => 'permissions', 'name' => 'Ownership and permissions', 'weight' => 5],
                ['key' => 'healthcheck', 'name' => 'Panel health and final version', 'weight' => 10],
            ]);
            if ($context->cancellationRequested()) {
                throw new NonRetryableJobException('The Panel update was cancelled before starting.');
            }
            $this->panelUpdate->execute($job, $context);

            return;
        }
        if ($job['type'] === 'create_node') {
            $context->initialize([
                ['key' => 'revalidate', 'name' => 'Revalidate Panel and server', 'weight' => 20],
                ['key' => 'resources', 'name' => 'Locked resource policy', 'weight' => 15],
                ['key' => 'creating_node', 'name' => 'Create Pelican node', 'weight' => 30],
                ['key' => 'retrieving_configuration', 'name' => 'Retrieve encrypted Wings configuration', 'weight' => 25],
                ['key' => 'persisting', 'name' => 'Persist safe node metadata', 'weight' => 10],
            ]);
            if ($context->cancellationRequested()) {
                throw new NonRetryableJobException('The job was cancelled before starting.');
            }
            try {
                $payload = json_decode((string) ($job['payload_json'] ?? ''), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new NonRetryableJobException('The node job payload is invalid.', previous: $exception);
            }
            $deploymentId = filter_var($payload['deployment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($deploymentId === false) {
                throw new NonRetryableJobException('The node job is missing a valid node plan.');
            }
            $this->nodeProvisioning->executeForJob(
                (int) $deploymentId,
                (int) $job['server_id'],
                (int) $job['user_id'],
                static function (string $key, string $status, string $message) use ($context): void {
                    $context->step($key, $status, $message);
                },
            );

            return;
        }
        if (in_array($job['type'], ['install_wings', 'update_wings'], true)) {
            $context->initialize([
                ['key' => 'revalidate', 'name' => 'Revalidate Wings and server', 'weight' => 15],
                ['key' => 'docker', 'name' => 'Docker Engine', 'weight' => 20],
                ['key' => 'certificate', 'name' => 'Wings TLS certificate', 'weight' => 15],
                ['key' => 'binary', 'name' => 'Verified Wings binary', 'weight' => 15],
                ['key' => 'configuration', 'name' => 'Protected Wings configuration', 'weight' => 10],
                ['key' => 'systemd', 'name' => 'Wings systemd service', 'weight' => 10],
                ['key' => 'healthcheck', 'name' => 'Wings health and version', 'weight' => 15],
            ]);
            if ($context->cancellationRequested()) {
                throw new NonRetryableJobException('The job was cancelled before starting.');
            }
            $this->wingsLifecycle->execute($job, $context);

            return;
        }
        if ($job['type'] === 'configure_dns') {
            $context->initialize([
                ['key' => 'revalidate', 'name' => 'Cloudflare and conflict revalidation', 'weight' => 20],
                ['key' => 'records', 'name' => 'Manager-owned A/AAAA synchronization', 'weight' => 30],
                ['key' => 'propagation', 'name' => 'DNS propagation', 'weight' => 20],
                ['key' => 'origin_tls', 'name' => 'Origin TLS inventory and health', 'weight' => 20],
                ['key' => 'renewal', 'name' => 'Certificate renewal verification', 'weight' => 10],
            ]);
            $this->dnsSsl->executeDns($job, $context);
            return;
        }
        if ($job['type'] === 'configure_ssl') {
            $context->initialize([
                ['key' => 'certificate', 'name' => 'Let’s Encrypt certificate setup', 'weight' => 55],
                ['key' => 'origin_tls', 'name' => 'Origin TLS inventory and health', 'weight' => 30],
                ['key' => 'renewal', 'name' => 'Certificate renewal verification', 'weight' => 15],
            ]);
            $this->dnsSsl->executeSslConfiguration($job, $context);
            return;
        }
        if ($job['type'] === 'refresh_status') {
            $context->initialize([
                ['key' => 'connecting', 'name' => 'Verified SSH connection', 'weight' => 20],
                ['key' => 'versions', 'name' => 'OS and Pelican versions', 'weight' => 25],
                ['key' => 'runtime', 'name' => 'Runtime and health checks', 'weight' => 40],
                ['key' => 'persisting', 'name' => 'Persist latest status', 'weight' => 15],
            ]);
            if ($context->cancellationRequested()) {
                throw new NonRetryableJobException('The status refresh was cancelled before starting.');
            }
            $status = $this->statusRefresh->refreshForUser(
                (int) $job['server_id'],
                (int) $job['user_id'],
                static function (string $key, string $state, string $message) use ($context): void {
                    $context->step($key, $state, $message);
                },
            );
            $context->log('info', 'Server status refreshed. Health: ' . $status['overall_health'] . '.');

            return;
        }
        if($job['type']!=='preflight')throw new NonRetryableJobException('The job type is not implemented.');
        $context->initialize([
            ['key'=>'connecting','name'=>'Connecting','weight'=>15],['key'=>'detecting_os','name'=>'Detecting OS','weight'=>20],
            ['key'=>'pelican_detection','name'=>'Pelican discovery','weight'=>20],
            ['key'=>'inventory','name'=>'Read-only inventory','weight'=>30],['key'=>'persisting','name'=>'Persisting observations','weight'=>15],
        ]);
        if($context->cancellationRequested())throw new NonRetryableJobException('The job was cancelled before starting.');
        $result=$this->preflight->runForUser((int)$job['server_id'],(int)$job['user_id'],null,
            static function(string $key,string $status,string $message)use($context):void{$context->step($key,$status,$message);});
        if(!$result->supported)throw new NonRetryableJobException('Preflight failed: Unsupported OS.');
        $context->log('info','Preflight completed. Run ID: '.$result->runId);
    }
}
