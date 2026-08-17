<?php

declare(strict_types=1);

namespace Config;

use App\Models\RoleModel;
use App\Models\CloudflareAccountModel;
use App\Models\CloudflareZoneModel;
use App\Models\DnsOperationModel;
use App\Models\DnsRecordModel;
use App\Models\SslCertificateModel;
use App\Models\PelicanPanelModel;
use App\Models\PelicanPanelNodeModel;
use App\Models\PelicanNodeDeploymentModel;
use App\Models\PelicanWingsOperationModel;
use App\Models\SshCredentialModel;
use App\Models\UserModel;
use App\Models\ServerDomainModel;
use App\Models\ServerFingerprintModel;
use App\Models\ServerIpAddressModel;
use App\Models\ServerModel;
use App\Models\ServerObservationModel;
use App\Models\ServerRuntimeStatusModel;
use App\Models\ProvisioningJobModel;
use App\Models\JobStepModel;
use App\Models\JobLogModel;
use App\Models\PelicanReleaseModel;
use App\Models\PelicanLatestVersionModel;
use App\Models\ReleaseCheckModel;
use App\Models\ServerComponentModel;
use App\Models\ComponentUpdateHistoryModel;
use App\Jobs\ProvisioningJobExecutor;
use App\Provisioning\OS\OperatingSystemSupportPolicy;
use App\Provisioning\Pelican\PelicanVersionDetector;
use App\Provisioning\Preflight\PreflightParser;
use App\Provisioning\SSH\PhpseclibSshClientFactory;
use App\Provisioning\SSH\SshClientFactoryInterface;
use App\Security\EncryptionService;
use App\Security\SecretRedactionService;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use App\Services\AuthService;
use App\Services\CloudflareAccountService;
use App\Services\CloudflareConnectionService;
use App\Services\DnsSslManagementService;
use App\Services\DashboardService;
use App\Services\LoginThrottleService;
use App\Services\PelicanPanelService;
use App\Services\PelicanPanelConnectionService;
use App\Services\PelicanNodeProvisioningService;
use App\Services\WingsLifecycleService;
use App\Services\WingsReleaseArtifactService;
use App\Services\SshCredentialService;
use App\Services\PreflightService;
use App\Services\ServerService;
use App\Services\ServerStatusRefreshService;
use App\Services\ServerIpAddressService;
use App\Services\SshHostKeyService;
use App\Services\JobQueueService;
use App\Services\JobStepService;
use App\Services\JobLogService;
use App\Services\ServerLockService;
use App\Services\JobWorkerService;
use App\Services\JobConsoleService;
use App\Services\ReleaseMonitorService;
use App\Services\ReleaseCheckCoordinator;
use App\Services\DailyReleaseSchedule;
use App\Services\PanelReleaseArtifactService;
use App\Services\PanelInstallationService;
use App\Services\PanelUpdateService;
use App\Services\UpdateHistoryService;
use App\Services\AutomaticUpdateService;
use App\Services\AutomaticUpdateSchedule;
use App\Services\PelicanVersionComparator;
use App\Services\PelicanComponentStateService;
use App\Provisioning\Panel\PanelOperatingSystemDriverRegistry;
use App\Releases\GitHubReleaseClient;
use App\Releases\GitHubReleaseClientInterface;
use App\Releases\ReleaseSelectionService;
use App\Pelican\Api\PelicanPanelApiClient;
use App\Pelican\Api\PelicanPanelApiClientInterface;
use App\Pelican\Api\PublicEndpointResolver;
use App\Cloudflare\Api\CloudflareApiClient;
use App\Cloudflare\Api\CloudflareApiClientInterface;
use App\Provisioning\Wings\NodeResourcePolicy;
use App\Provisioning\Wings\WingsOperatingSystemDriverRegistry;
use CodeIgniter\Config\BaseService;
use RuntimeException;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    public static function dashboardService(bool $getShared = true): DashboardService
    {
        if ($getShared) {
            return static::getSharedInstance('dashboardService');
        }

        return new DashboardService(db_connect());
    }

    public static function secretRedactionService(bool $getShared = true): SecretRedactionService
    {
        if ($getShared) {
            return static::getSharedInstance('secretRedactionService');
        }

        return new SecretRedactionService();
    }

    public static function encryptionService(bool $getShared = true): EncryptionService
    {
        if ($getShared) {
            return static::getSharedInstance('encryptionService');
        }

        $config       = ExternalConfiguration::section('encryption');
        $primaryKeyId = $config['primaryKeyId'] ?? null;
        $keys         = $config['keys'] ?? null;

        if (! is_string($primaryKeyId) || ! is_array($keys)) {
            throw new RuntimeException(sprintf(
                'Encryption is not configured. Create the external configuration at %s.',
                ExternalConfiguration::path(),
            ));
        }

        /** @var array<string, string> $keys */
        return new EncryptionService($keys, $primaryKeyId);
    }

    public static function authorizationService(bool $getShared = true): AuthorizationService
    {
        if ($getShared) {
            return static::getSharedInstance('authorizationService');
        }

        return new AuthorizationService(db_connect());
    }

    public static function loginThrottleService(bool $getShared = true): LoginThrottleService
    {
        if ($getShared) {
            return static::getSharedInstance('loginThrottleService');
        }

        return new LoginThrottleService(db_connect());
    }

    public static function auditService(bool $getShared = true): AuditService
    {
        if ($getShared) {
            return static::getSharedInstance('auditService');
        }

        return new AuditService(db_connect(), static::secretRedactionService());
    }

    public static function authService(bool $getShared = true): AuthService
    {
        if ($getShared) {
            return static::getSharedInstance('authService');
        }

        return new AuthService(
            new UserModel(),
            new RoleModel(),
            db_connect(),
            service('session'),
            static::authorizationService(),
            static::loginThrottleService(),
            static::auditService(),
        );
    }

    public static function sshCredentialService(bool $getShared = true): SshCredentialService
    {
        if ($getShared) {
            return static::getSharedInstance('sshCredentialService');
        }

        return new SshCredentialService(
            new SshCredentialModel(),
            db_connect(),
            static::encryptionService(),
            static::auditService(),
        );
    }

    public static function cloudflareAccountService(bool $getShared = true): CloudflareAccountService
    {
        if ($getShared) {
            return static::getSharedInstance('cloudflareAccountService');
        }

        return new CloudflareAccountService(
            new CloudflareAccountModel(),
            db_connect(),
            static::encryptionService(),
            static::auditService(),
        );
    }

    public static function cloudflareApiClient(bool $getShared = true): CloudflareApiClientInterface
    {
        if ($getShared) {
            return static::getSharedInstance('cloudflareApiClient');
        }
        return new CloudflareApiClient();
    }

    public static function cloudflareConnectionService(bool $getShared = true): CloudflareConnectionService
    {
        if ($getShared) {
            return static::getSharedInstance('cloudflareConnectionService');
        }
        return new CloudflareConnectionService(
            new CloudflareAccountModel(), new CloudflareZoneModel(), db_connect(), static::cloudflareAccountService(),
            static::cloudflareApiClient(), static::secretRedactionService(), static::auditService(),
        );
    }

    public static function dnsSslManagementService(bool $getShared = true): DnsSslManagementService
    {
        if ($getShared) {
            return static::getSharedInstance('dnsSslManagementService');
        }
        return new DnsSslManagementService(
            new DnsOperationModel(), new DnsRecordModel(), new SslCertificateModel(), new CloudflareZoneModel(),
            db_connect(), static::serverService(), static::cloudflareAccountService(), static::cloudflareApiClient(),
            static::sshHostKeyService(), new PanelOperatingSystemDriverRegistry(), WingsOperatingSystemDriverRegistry::defaults(),
            static::secretRedactionService(), static::jobQueueService(), static::auditService(),
        );
    }

    public static function pelicanPanelService(bool $getShared = true): PelicanPanelService
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanPanelService');
        }

        return new PelicanPanelService(
            new PelicanPanelModel(),
            db_connect(),
            static::encryptionService(),
            static::auditService(),
        );
    }

    public static function pelicanPanelApiClient(bool $getShared = true): PelicanPanelApiClientInterface
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanPanelApiClient');
        }

        return new PelicanPanelApiClient(new PublicEndpointResolver());
    }

    public static function pelicanPanelConnectionService(bool $getShared = true): PelicanPanelConnectionService
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanPanelConnectionService');
        }

        return new PelicanPanelConnectionService(
            new PelicanPanelModel(),
            new PelicanPanelNodeModel(),
            new ServerModel(),
            new ServerDomainModel(),
            new ServerComponentModel(),
            db_connect(),
            static::pelicanPanelService(),
            static::pelicanPanelApiClient(),
            static::secretRedactionService(),
            static::auditService(),
        );
    }

    public static function pelicanNodeProvisioningService(bool $getShared = true): PelicanNodeProvisioningService
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanNodeProvisioningService');
        }

        return new PelicanNodeProvisioningService(
            new PelicanNodeDeploymentModel(),
            new PelicanPanelModel(),
            new PelicanPanelNodeModel(),
            new ServerModel(),
            new ServerComponentModel(),
            new ServerObservationModel(),
            db_connect(),
            static::serverService(),
            static::pelicanPanelService(),
            static::pelicanPanelConnectionService(),
            static::pelicanPanelApiClient(),
            new NodeResourcePolicy(),
            static::encryptionService(),
            static::secretRedactionService(),
            static::jobQueueService(),
            static::auditService(),
        );
    }

    public static function wingsReleaseArtifactService(bool $getShared = true): WingsReleaseArtifactService
    {
        if ($getShared) {
            return static::getSharedInstance('wingsReleaseArtifactService');
        }

        return new WingsReleaseArtifactService(db_connect());
    }

    public static function wingsLifecycleService(bool $getShared = true): WingsLifecycleService
    {
        if ($getShared) {
            return static::getSharedInstance('wingsLifecycleService');
        }

        return new WingsLifecycleService(
            new PelicanWingsOperationModel(),
            new PelicanNodeDeploymentModel(),
            new ServerComponentModel(),
            new PelicanPanelNodeModel(),
            new ServerObservationModel(),
            db_connect(),
            static::serverService(),
            static::pelicanComponentStateService(),
            static::pelicanNodeProvisioningService(),
            static::pelicanVersionDetector(),
            static::wingsReleaseArtifactService(),
            static::releaseMonitorService(),
            WingsOperatingSystemDriverRegistry::defaults(),
            static::sshHostKeyService(),
            static::cloudflareAccountService(),
            static::cloudflareApiClient(),
            static::secretRedactionService(),
            static::jobQueueService(),
            static::updateHistoryService(),
            static::auditService(),
        );
    }

    public static function sshClientFactory(bool $getShared = true): SshClientFactoryInterface
    {
        if ($getShared) {
            return static::getSharedInstance('sshClientFactory');
        }

        return new PhpseclibSshClientFactory();
    }

    public static function serverService(bool $getShared = true): ServerService
    {
        if ($getShared) {
            return static::getSharedInstance('serverService');
        }

        return new ServerService(
            new ServerModel(),
            new ServerDomainModel(),
            new ServerFingerprintModel(),
            static::serverIpAddressService(),
            new SshCredentialModel(),
            new CloudflareAccountModel(),
            db_connect(),
            static::encryptionService(),
            static::auditService(),
        );
    }

    public static function serverIpAddressService(bool $getShared = true): ServerIpAddressService
    {
        if ($getShared) {
            return static::getSharedInstance('serverIpAddressService');
        }

        return new ServerIpAddressService(new ServerIpAddressModel(), db_connect());
    }

    public static function sshHostKeyService(bool $getShared = true): SshHostKeyService
    {
        if ($getShared) {
            return static::getSharedInstance('sshHostKeyService');
        }

        return new SshHostKeyService(
            new ServerModel(),
            new ServerFingerprintModel(),
            db_connect(),
            static::sshCredentialService(),
            static::sshClientFactory(),
            static::auditService(),
        );
    }

    public static function preflightService(bool $getShared = true): PreflightService
    {
        if ($getShared) {
            return static::getSharedInstance('preflightService');
        }

        return new PreflightService(
            static::serverService(),
            new ServerModel(),
            new ServerObservationModel(),
            static::serverIpAddressService(),
            static::sshHostKeyService(),
            new OperatingSystemSupportPolicy(),
            new PreflightParser(),
            static::pelicanVersionDetector(),
            static::pelicanComponentStateService(),
            static::secretRedactionService(),
            static::auditService(),
        );
    }

    public static function pelicanVersionDetector(bool $getShared = true): PelicanVersionDetector
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanVersionDetector');
        }

        return new PelicanVersionDetector();
    }

    public static function pelicanComponentStateService(bool $getShared = true): PelicanComponentStateService
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanComponentStateService');
        }

        return new PelicanComponentStateService(
            static::serverService(),
            new ServerComponentModel(),
            new PelicanLatestVersionModel(),
            new ServerModel(),
            db_connect(),
            static::pelicanVersionComparator(),
        );
    }

    public static function pelicanVersionComparator(bool $getShared = true): PelicanVersionComparator
    {
        if ($getShared) {
            return static::getSharedInstance('pelicanVersionComparator');
        }

        return new PelicanVersionComparator();
    }

    public static function serverStatusRefreshService(bool $getShared = true): ServerStatusRefreshService
    {
        if ($getShared) {
            return static::getSharedInstance('serverStatusRefreshService');
        }

        return new ServerStatusRefreshService(
            static::serverService(),
            new ServerModel(),
            new ServerRuntimeStatusModel(),
            db_connect(),
            static::sshHostKeyService(),
            static::pelicanVersionDetector(),
            static::pelicanComponentStateService(),
            new PreflightParser(),
            static::secretRedactionService(),
            static::auditService(),
        );
    }

    public static function jobQueueService(bool $getShared=true):JobQueueService { if($getShared)return static::getSharedInstance('jobQueueService');return new JobQueueService(new ProvisioningJobModel(),db_connect(),static::secretRedactionService(),static::auditService()); }
    public static function jobStepService(bool $getShared=true):JobStepService { if($getShared)return static::getSharedInstance('jobStepService');return new JobStepService(new JobStepModel(),db_connect(),static::secretRedactionService()); }
    public static function jobLogService(bool $getShared=true):JobLogService { if($getShared)return static::getSharedInstance('jobLogService');return new JobLogService(new JobLogModel(),db_connect(),static::secretRedactionService()); }
    public static function jobConsoleService(bool $getShared=true):JobConsoleService { if($getShared)return static::getSharedInstance('jobConsoleService');return new JobConsoleService(static::jobQueueService(),static::jobStepService(),static::jobLogService()); }
    public static function serverLockService(bool $getShared=true):ServerLockService { if($getShared)return static::getSharedInstance('serverLockService');return new ServerLockService(db_connect()); }
    public static function jobWorkerService(bool $getShared=true):JobWorkerService { if($getShared)return static::getSharedInstance('jobWorkerService');return new JobWorkerService(static::jobQueueService(),static::serverLockService(),static::jobStepService(),static::jobLogService(),new ProvisioningJobExecutor(static::preflightService(),static::panelInstallationService(),static::panelUpdateService(),static::pelicanNodeProvisioningService(),static::wingsLifecycleService(),static::dnsSslManagementService(),static::serverStatusRefreshService()),static::auditService()); }

    public static function panelReleaseArtifactService(bool $getShared=true):PanelReleaseArtifactService { if($getShared)return static::getSharedInstance('panelReleaseArtifactService');return new PanelReleaseArtifactService(db_connect()); }
    public static function panelInstallationService(bool $getShared=true):PanelInstallationService
    {
        if($getShared)return static::getSharedInstance('panelInstallationService');
        return new PanelInstallationService(static::serverService(),new ServerModel(),new ServerComponentModel(),static::pelicanComponentStateService(),static::pelicanVersionDetector(),static::jobQueueService(),static::panelReleaseArtifactService(),static::releaseMonitorService(),new PanelOperatingSystemDriverRegistry(),static::sshHostKeyService(),static::cloudflareAccountService(),static::cloudflareApiClient(),static::encryptionService(),static::secretRedactionService(),static::auditService());
    }

    public static function updateHistoryService(bool $getShared = true): UpdateHistoryService
    {
        if ($getShared) {
            return static::getSharedInstance('updateHistoryService');
        }

        return new UpdateHistoryService(new ComponentUpdateHistoryModel(), db_connect(), static::secretRedactionService());
    }

    public static function panelUpdateService(bool $getShared = true): PanelUpdateService
    {
        if ($getShared) {
            return static::getSharedInstance('panelUpdateService');
        }

        return new PanelUpdateService(
            db_connect(), static::serverService(), new ServerComponentModel(), static::pelicanComponentStateService(),
            static::pelicanVersionDetector(), static::panelReleaseArtifactService(), static::releaseMonitorService(),
            new PanelOperatingSystemDriverRegistry(), static::sshHostKeyService(), static::secretRedactionService(),
            static::jobQueueService(), static::updateHistoryService(), static::auditService(),
        );
    }

    public static function automaticUpdateSchedule(bool $getShared = true): AutomaticUpdateSchedule
    {
        if ($getShared) {
            return static::getSharedInstance('automaticUpdateSchedule');
        }

        return new AutomaticUpdateSchedule();
    }

    public static function automaticUpdateService(bool $getShared = true): AutomaticUpdateService
    {
        if ($getShared) {
            return static::getSharedInstance('automaticUpdateService');
        }

        return new AutomaticUpdateService(
            db_connect(), new ServerComponentModel(), static::serverService(), static::releaseMonitorService(),
            static::pelicanVersionComparator(), static::automaticUpdateSchedule(), static::panelUpdateService(),
            static::wingsLifecycleService(), static::wingsReleaseArtifactService(), static::updateHistoryService(),
            static::auditService(),
        );
    }

    public static function githubReleaseClient(bool $getShared = true): GitHubReleaseClientInterface
    {
        if ($getShared) {
            return static::getSharedInstance('githubReleaseClient');
        }

        $github = new Github();

        // The official Pelican repositories are public, so no token is required.
        return new GitHubReleaseClient(static::curlrequest([], null, null, false), $github->tokenForRepository(false));
    }

    public static function releaseMonitorService(bool $getShared = true): ReleaseMonitorService
    {
        if ($getShared) {
            return static::getSharedInstance('releaseMonitorService');
        }

        return new ReleaseMonitorService(
            new PelicanReleaseModel(),
            new PelicanLatestVersionModel(),
            new ReleaseCheckModel(),
            db_connect(),
            static::githubReleaseClient(),
            new ReleaseSelectionService(),
            static::secretRedactionService(),
        );
    }

    public static function dailyReleaseSchedule(bool $getShared = true): DailyReleaseSchedule
    {
        if ($getShared) {
            return static::getSharedInstance('dailyReleaseSchedule');
        }

        return new DailyReleaseSchedule();
    }

    public static function releaseCheckCoordinator(bool $getShared = true): ReleaseCheckCoordinator
    {
        if ($getShared) {
            return static::getSharedInstance('releaseCheckCoordinator');
        }

        return new ReleaseCheckCoordinator(
            db_connect(),
            static::releaseMonitorService(),
            static::automaticUpdateService(),
            static::dailyReleaseSchedule(),
            static::auditService(),
        );
    }
}
