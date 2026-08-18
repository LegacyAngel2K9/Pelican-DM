<?php

declare(strict_types=1);

namespace App\Services;

use App\Cloudflare\Api\CloudflareApiClientInterface;
use App\Cloudflare\Api\CloudflareApiException;
use App\Entities\JobException;
use App\Entities\NonRetryableJobException;
use App\Jobs\JobExecutionContext;
use App\Models\ServerComponentModel;
use App\Models\ServerModel;
use App\Provisioning\Panel\PanelOperatingSystemDriverInterface;
use App\Provisioning\Panel\PanelOperatingSystemDriverRegistry;
use App\Provisioning\Panel\PanelRemoteCommandRunner;
use App\Provisioning\Ssl\CertbotCertificateScript;
use App\Provisioning\Pelican\PelicanVersionDetector;
use App\Security\EncryptionService;
use App\Security\SecretRedactionService;
use JsonException;
use Throwable;

final readonly class PanelInstallationService
{
    private const INSTALLATION_PATH = '/var/www/pelican';
    public function __construct(
        private ServerService $servers,
        private ServerModel $serverModel,
        private ServerComponentModel $components,
        private PelicanComponentStateService $componentStates,
        private PelicanVersionDetector $versionDetector,
        private JobQueueService $queue,
        private PanelReleaseArtifactService $releases,
        private ReleaseMonitorService $releaseMonitor,
        private PanelOperatingSystemDriverRegistry $drivers,
        private SshHostKeyService $ssh,
        private CloudflareAccountService $cloudflareAccounts,
        private CloudflareApiClientInterface $cloudflareApi,
        private EncryptionService $encryption,
        private SecretRedactionService $redactor,
        private AuditService $audit,
    ) {
    }

    /** @param array<string,mixed> $input */
    public function queueForUser(int $serverId, int $userId, array $input, ?string $ipAddress = null): int
    {
        $server = $this->assertReady($serverId, $userId);
        $artifact = $this->releases->latest();
        [$adminEmail, $adminUsername, $adminPassword] = $this->validateAdministrator($input);
        $password = bin2hex(random_bytes(32));
        $databaseSuffix = bin2hex(random_bytes(8));

        return $this->queue->enqueuePanelInstallation($userId, $serverId, [
            'schema'                       => 1,
            'target_release_id'            => $artifact->releaseId,
            'target_tag'                   => $artifact->tag,
            'target_version'               => $artifact->version,
            'domain'                       => $server['domain'],
            'database_name'                 => 'pdm_panel_' . $databaseSuffix,
            'database_user'                 => 'pdm_' . $databaseSuffix,
            'database_password_ciphertext' => $this->encryption->encrypt($password, $this->databasePasswordContext($serverId)),
            'admin_email'                   => $adminEmail,
            'admin_username'                => $adminUsername,
            'admin_password_ciphertext'     => $this->encryption->encrypt($adminPassword, $this->adminPasswordContext($serverId)),
        ], $ipAddress);
    }

    /** @return array<string,mixed>|null */
    public function statusForUser(int $serverId, int $userId): ?array
    {
        return $this->componentStates->statusForUser($serverId, $userId, 'panel');
    }

    /** @param array<string,mixed> $job */
    public function execute(array $job, JobExecutionContext $context): void
    {
        $serverId = (int) $job['server_id'];
        $userId = (int) $job['user_id'];
        $server = $this->assertReady($serverId, $userId, true);
        $payload = $this->decodePayload((string) ($job['payload_json'] ?? ''));
        $domain = (string) $server['domain'];
        $databasePassword = $this->encryption->decrypt(
            (string) $payload['database_password_ciphertext'],
            $this->databasePasswordContext($serverId),
        );
        $databaseName = (string) $payload['database_name'];
        $databaseUser = (string) $payload['database_user'];
        $adminPassword = $this->encryption->decrypt(
            (string) $payload['admin_password_ciphertext'],
            $this->adminPasswordContext($serverId),
        );
        $releaseCheck = $this->releaseMonitor->checkComponent('panel');
        $artifact = $this->releases->latest();
        $driver = $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
        $acmeEmail = (string) $payload['admin_email'];
        $cloudflareToken = $this->cloudflareToken($server, $userId, $domain);

        $session = $this->ssh->connectVerifiedForUser($serverId, $userId);
        $mutationStarted = false;

        try {
            $observed = $this->versionDetector->inspect($session);
            $this->componentStates->observe($serverId, $userId, $observed);
            $panelState = $observed['panel']['state'];

            if ($panelState === 'installed') {
                $version = $observed['panel']['version'] ?? 'unknown version';
                throw new NonRetryableJobException(
                    'Existing Pelican Panel ' . $version . ' was detected. Installation is blocked; use the update workflow.',
                );
            }

            if ($panelState !== 'absent') {
                throw new NonRetryableJobException(
                    'Existing or incomplete Panel files were detected. Automatic installation and overwriting are blocked.',
                );
            }

            $this->markComponent($serverId, $userId, 'installing', $artifact->version, 'https://' . $domain, [
                'release_id' => $artifact->releaseId,
                'tag'        => $artifact->tag,
                'sha256'     => $artifact->sha256,
                'driver'     => $driver->id(),
            ]);
            $mutationStarted = true;
            $runner = new PanelRemoteCommandRunner(
                $session,
                $this->redactor,
                $this->servers->revealSudoPasswordForExecution($serverId, $userId),
                array_values(array_filter([$databasePassword, $adminPassword, $cloudflareToken], 'is_string')),
            );

            if (in_array($releaseCheck['status'], ['failed', 'rate_limited', 'deferred'], true)) {
                $context->log('warning', 'The GitHub check could not update the cache; the last known published release will be used.');
            }

            if (($payload['target_tag'] ?? null) !== $artifact->tag) {
                $context->log('warning', 'A newer published Panel release was found at execution time. The job will use ' . $artifact->tag . '.');
            }

            $this->runStep($context, 'dependencies', 'Installing and validating OS packages', fn (): string => $runner->privileged($driver->packageInstallationScript(), 2_100));
            $this->runStep($context, 'database', 'Creating a local isolated Panel database', fn (): string => $runner->privileged($this->databaseScript($databaseName, $databaseUser, $databasePassword), 180));
            $this->runStep($context, 'release', 'Downloading and verifying ' . $artifact->tag, fn (): string => $runner->privileged($this->releaseScript($artifact->tag, $artifact->downloadUrl, $artifact->sha256), 600));
            $this->runStep($context, 'composer', 'Installing production dependencies', fn (): string => $runner->privileged($this->composerScript(), 1_200));
            $this->runStep($context, 'environment', 'Configuring the application and database', function () use ($runner, $databaseName, $databaseUser, $databasePassword, $serverId): string {
                $output = $runner->privileged($this->environmentScript($databaseName, $databaseUser, $databasePassword), 300);
                $appKey = $runner->privilegedSecret("sed -n 's/^APP_KEY=//p' /var/www/pelican/.env | head -n 1", 60);

                if (preg_match('/\A(?:base64:)?[A-Za-z0-9+\/_=-]{32,512}\z/', $appKey) !== 1) {
                    throw new JobException('The Pelican APP_KEY could not be validated for secure backup.');
                }

                $saved = $this->components->where('server_id', $serverId)->where('component', 'panel')->set([
                    'app_key_ciphertext' => $this->encryption->encrypt($appKey, $this->appKeyContext($serverId)),
                    'updated_at'         => gmdate('Y-m-d H:i:s'),
                ])->update();

                if (! $saved) {
                    throw new JobException('The Pelican APP_KEY could not be backed up in encrypted form.');
                }

                return $output;
            });
            $this->runStep($context, 'migrations', 'Running database migrations', fn (): string => $runner->privileged($this->migrationScript(), 600));
            $this->runStep($context, 'runtime', 'Creating the Panel administrator and background services', fn (): string => $runner->privileged($this->runtimeScript(
                $driver,
                $databaseName,
                $databaseUser,
                $databasePassword,
                (string) $payload['admin_email'],
                (string) $payload['admin_username'],
                $adminPassword,
                $domain,
            ), 600));
            $this->runStep($context, 'webserver', 'Enabling Nginx over HTTP', fn (): string => $runner->privileged($this->webserverScript($driver, $domain), 180));
            $challenge = $cloudflareToken === null ? 'HTTP-01' : 'Cloudflare DNS-01';
            $this->runStep($context, 'ssl', 'Issuing and activating a Let\'s Encrypt certificate with ' . $challenge, fn (): string => $runner->privileged(
                $this->sslScript($driver, $domain, $acmeEmail, $cloudflareToken),
                1_200,
            ));
            $this->runStep($context, 'healthcheck', 'Checking Panel over HTTPS', fn (): string => $runner->privileged($this->healthcheckScript($domain), 120));

            $now = gmdate('Y-m-d H:i:s');
            $this->components->where('server_id', $serverId)->where('component', 'panel')->set([
                'status'             => 'installed',
                'installed'          => 1,
                'service_status'     => 'online',
                'health_status'      => 'healthy',
                'last_error'         => null,
                'installed_at'       => $now,
                'updated_at'         => $now,
            ])->update();
            $this->serverModel->update($serverId, ['status' => 'panel']);
            $this->audit->record($userId, 'panel.installed', 'server', $serverId, null, [
                'version' => $artifact->version,
                'url'     => 'https://' . $domain,
            ]);
        } catch (Throwable $exception) {
            if ($mutationStarted) {
                $this->components->where('server_id', $serverId)->where('component', 'panel')->set([
                    'status'     => 'failed',
                    'service_status' => 'unknown',
                    'health_status' => 'critical',
                    'last_error' => mb_substr($this->redactor->redact($exception->getMessage()), 0, 4_000, 'UTF-8'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ])->update();
            }
            throw $exception;
        } finally {
            $session->close();
        }
    }

    /** @return array<string,mixed> */
    private function assertReady(int $serverId, int $userId, bool $allowInstalling = false): array
    {
        $server = $this->servers->executionRecordForUser($serverId, $userId);
        $domain = $this->servers->primaryDomainForUser($serverId, $userId);

        if (! (bool) $server['is_enabled']) {
            throw new NonRetryableJobException('The server is disabled.');
        }

        if (! in_array((string) ($server['deployment_role'] ?? ''), ['panel', 'panel_node'], true)) {
            throw new NonRetryableJobException(
                'The server role does not include Panel. Select Panel or Panel + Node before installation.',
            );
        }

        if (! in_array((string) $server['ssh_status'], ['trusted', 'connected'], true)) {
            throw new NonRetryableJobException('The SSH fingerprint and connection must be verified first.');
        }

        if ((string) $server['preflight_status'] !== 'passed') {
            throw new NonRetryableJobException('A successful preflight is required before Panel can be installed.');
        }

        if ($domain === null) {
            throw new NonRetryableJobException('A primary domain must be set before Panel can be installed.');
        }

        $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
        $existing = $this->componentStates->rawStatus($serverId, $userId, 'panel');

        if (! is_array($existing) || empty($existing['last_observed_at'])) {
            throw new NonRetryableJobException(
                'Run a new read-only preflight first. Panel status must be observed over SSH before installation can be queued.',
            );
        }

        $allowedStatuses = $allowInstalling ? ['not_installed', 'installing', 'failed'] : ['not_installed'];

        if (! in_array((string) $existing['status'], $allowedStatuses, true)) {
            if ((bool) ($existing['installed'] ?? false)) {
                throw new NonRetryableJobException(
                    'Panel is already installed. Its actual version was observed; use the update workflow instead.',
                );
            }

            throw new NonRetryableJobException(
                'Panel status requires manual review. Automatic installation and overwriting are blocked.',
            );
        }

        $server['domain'] = $domain;

        return $server;
    }

    /** @return array<string,mixed> */
    private function decodePayload(string $encoded): array
    {
        try {
            $payload = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new NonRetryableJobException('The Panel job has an invalid payload.', previous: $exception);
        }

        if (! is_array($payload) || ($payload['schema'] ?? null) !== 1
            || ! is_string($payload['database_password_ciphertext'] ?? null)
            || ! is_string($payload['database_name'] ?? null)
            || ! is_string($payload['database_user'] ?? null)
            || ! is_string($payload['admin_email'] ?? null)
            || ! is_string($payload['admin_username'] ?? null)
            || ! is_string($payload['admin_password_ciphertext'] ?? null)
            || preg_match('/\Apdm_panel_[a-f0-9]{16}\z/', $payload['database_name']) !== 1
            || preg_match('/\Apdm_[a-f0-9]{16}\z/', $payload['database_user']) !== 1
            || filter_var($payload['admin_email'], FILTER_VALIDATE_EMAIL) === false
            || preg_match('/\A[A-Za-z0-9._-]{3,32}\z/', $payload['admin_username']) !== 1) {
            throw new NonRetryableJobException('The Panel job has an incomplete payload.');
        }

        return $payload;
    }

    /** @param array<string,mixed> $input @return array{string,string,string} */
    private function validateAdministrator(array $input): array
    {
        $email = strtolower(trim((string) ($input['admin_email'] ?? '')));
        $username = trim((string) ($input['admin_username'] ?? ''));
        $password = (string) ($input['admin_password'] ?? '');

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
            throw new NonRetryableJobException('The Panel administrator email address is invalid.');
        }

        if (preg_match('/\A[A-Za-z0-9._-]{3,32}\z/', $username) !== 1) {
            throw new NonRetryableJobException('The Panel username must contain 3–32 characters and may use letters, numbers, periods, hyphens, and underscores.');
        }

        if (strlen($password) < 12 || strlen($password) > 4_096) {
            throw new NonRetryableJobException('The Panel password must contain at least 12 characters.');
        }

        if (! hash_equals($password, (string) ($input['admin_password_confirmation'] ?? ''))) {
            throw new NonRetryableJobException('The Panel passwords do not match.');
        }

        return [$email, $username, $password];
    }

    /** @param callable():string $operation */
    private function runStep(JobExecutionContext $context, string $key, string $message, callable $operation): void
    {
        if ($context->cancellationRequested()) {
            throw new NonRetryableJobException('The Panel installation was cancelled.');
        }

        $context->step($key, 'running', $message . '…');
        $context->heartbeat(2_400);
        $output = trim($operation());

        if ($output !== '') {
            $context->log('info', mb_substr($output, -4_000, null, 'UTF-8'), $key);
        }

        $context->step($key, 'completed', $message . ' completed.');
    }

    /** @param array<string,mixed> $metadata */
    private function markComponent(int $serverId, int $userId, string $status, string $version, string $url, array $metadata): void
    {
        $fields = [
            'user_id'           => $userId,
            'status'            => $status,
            'target_version'    => $version,
            'latest_version'    => $version,
            'version_checked_at'=> gmdate('Y-m-d H:i:s'),
            'installed'        => 0,
            'service_status'   => 'configuring',
            'health_status'    => 'unknown',
            'installation_path' => self::INSTALLATION_PATH,
            'public_url'        => $url,
            'metadata_json'     => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
        $existing = $this->components->where('server_id', $serverId)->where('component', 'panel')->first();

        if (is_array($existing)) {
            if (! $this->components->update((int) $existing['id'], $fields)) {
                throw new JobException('Panel status could not be updated.');
            }
        } elseif ($this->components->insert($fields + ['server_id' => $serverId, 'component' => 'panel'], true) === false) {
            throw new JobException('Panel status could not be created.');
        }
    }

    private function databaseScript(string $databaseName, string $databaseUser, string $password): string
    {
        $password = PanelRemoteCommandRunner::shellQuote($password);

        return <<<BASH
# Keep the delimiter quoted so SQL identifier backticks remain literal.
mariadb --protocol=socket <<'SQL'
CREATE DATABASE IF NOT EXISTS `{$databaseName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '{$databaseUser}'@'127.0.0.1' IDENTIFIED BY {$password};
ALTER USER '{$databaseUser}'@'127.0.0.1' IDENTIFIED BY {$password};
GRANT ALL PRIVILEGES ON `{$databaseName}`.* TO '{$databaseUser}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
BASH;
    }

    private function releaseScript(string $tag, string $url, string $sha256): string
    {
        $tag = PanelRemoteCommandRunner::shellQuote($tag);
        $url = PanelRemoteCommandRunner::shellQuote($url);
        $sha256 = PanelRemoteCommandRunner::shellQuote($sha256);

        return <<<BASH
install_root='/var/www/pelican'
marker="\${install_root}/.pdm-release"
if test -f "\$marker" && test "$(cat "\$marker")" = {$tag}; then
    exit 0
fi
if test -d "\$install_root" && test -n "$(find "\$install_root" -mindepth 1 -maxdepth 1 -print -quit)"; then
    echo 'Existing /var/www/pelican was not created by this manager. Aborting without overwriting.' >&2
    exit 43
fi
archive="$(mktemp /tmp/pelican-panel.XXXXXX.tar.gz)"
stage="$(mktemp -d /var/www/.pelican-stage.XXXXXX)"
trap 'rm -f "\$archive"; rm -rf "\$stage"' EXIT
curl --fail --location --proto '=https' --proto-redir '=https' --tlsv1.2 {$url} --output "\$archive"
printf '%s  %s\n' {$sha256} "\$archive" | sha256sum --check --status
tar --extract --gzip --file "\$archive" --directory "\$stage" --no-same-owner --no-same-permissions
test -f "\$stage/artisan" && test -f "\$stage/composer.json"
rmdir "\$install_root" 2>/dev/null || true
mv "\$stage" "\$install_root"
trap 'rm -f "\$archive"' EXIT
printf '%s\n' {$tag} > "\$marker"
BASH;
    }

    private function composerScript(): string
    {
        return <<<'BASH'
if ! command -v composer >/dev/null 2>&1; then
    expected="$(curl --fail --silent --show-error https://composer.github.io/installer.sig)"
    curl --fail --silent --show-error https://getcomposer.org/installer --output /tmp/composer-setup.php
    actual="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    test "$expected" = "$actual"
    php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
fi
cd /var/www/pelican
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --no-ansi
BASH;
    }

    private function environmentScript(string $databaseName, string $databaseUser, string $password): string
    {
        $password = PanelRemoteCommandRunner::shellQuote($password);

        return <<<BASH
cd /var/www/pelican
if ! test -s .env || ! grep -Eq '^APP_KEY=.+$' .env; then
    php artisan p:environment:setup --no-interaction
fi
printf 'yes\\n' | php artisan p:environment:database --driver=mariadb --host=127.0.0.1 --port=3306 --database={$databaseName} --username={$databaseUser} --password={$password}
php artisan p:environment:cache --driver=file --no-interaction
php artisan p:environment:queue --driver=database --no-interaction
php artisan p:environment:session --driver=database --no-interaction
BASH;
    }

    private function migrationScript(): string
    {
        return <<<'BASH'
cd /var/www/pelican
php artisan migrate --seed --force
php artisan optimize:clear
BASH;
    }

    private function runtimeScript(
        PanelOperatingSystemDriverInterface $driver,
        string $databaseName,
        string $databaseUser,
        string $databasePassword,
        string $adminEmail,
        string $adminUsername,
        string $adminPassword,
        string $domain,
    ): string {
        $databasePassword = PanelRemoteCommandRunner::shellQuote($databasePassword);
        $adminEmailArgument = PanelRemoteCommandRunner::shellQuote($adminEmail);
        $adminEmailSql = PanelRemoteCommandRunner::shellQuote(
            "SELECT COUNT(*) FROM users WHERE email = '" . str_replace("'", "''", $adminEmail) . "'",
        );
        $adminUsername = PanelRemoteCommandRunner::shellQuote($adminUsername);
        $adminPassword = PanelRemoteCommandRunner::shellQuote($adminPassword);
        $domain = PanelRemoteCommandRunner::shellQuote($domain);
        $webUser = PanelRemoteCommandRunner::shellQuote($driver->webUser());

        return <<<BASH
cd /var/www/pelican
panel_domain={$domain}
if grep -q '^APP_URL=' .env; then sed -i "s#^APP_URL=.*#APP_URL=https://\${panel_domain}#" .env; else printf 'APP_URL=https://%s\n' "\$panel_domain" >> .env; fi
client_config="$(mktemp /tmp/pelican-db-client.XXXXXX)"
trap 'rm -f "\$client_config"' EXIT
chmod 600 "\$client_config"
printf '[client]\nhost=127.0.0.1\nuser=%s\npassword=%s\ndatabase=%s\n' {$databaseUser} {$databasePassword} {$databaseName} > "\$client_config"
existing="$(mariadb --defaults-extra-file="\$client_config" --batch --skip-column-names --execute={$adminEmailSql})"
if test "\$existing" = '0'; then
    php artisan p:user:make --email={$adminEmailArgument} --username={$adminUsername} --password={$adminPassword} --admin=1 --no-interaction
elif test "\$existing" != '1'; then
    echo 'Could not verify the Panel administrator.' >&2
    exit 46
fi
rm -f "\$client_config"
trap - EXIT
if grep -q '^APP_INSTALLED=' .env; then sed -i 's/^APP_INSTALLED=.*/APP_INSTALLED=true/' .env; else printf 'APP_INSTALLED=true\n' >> .env; fi
php artisan optimize:clear
php artisan p:environment:queue-service --service-name=pelican-queue --user={$webUser} --group={$webUser} --overwrite --no-interaction
systemctl is-active --quiet pelican-queue.service
cron_line='* * * * * cd /var/www/pelican && php artisan schedule:run >> /dev/null 2>&1 # PDM Pelican scheduler'
{ crontab -l -u {$webUser} 2>/dev/null | grep -v ' # PDM Pelican scheduler$' || true; printf '%s\n' "\$cron_line"; } | crontab -u {$webUser} -
crontab -l -u {$webUser} | grep -F ' # PDM Pelican scheduler'
BASH;
    }

    private function webserverScript(PanelOperatingSystemDriverInterface $driver, string $domain): string
    {
        $configuration = $this->nginxConfiguration($domain, $driver->phpFpmSocket());
        $encoded = PanelRemoteCommandRunner::shellQuote(base64_encode($configuration));
        $path = PanelRemoteCommandRunner::shellQuote($driver->nginxConfigurationPath());
        $user = PanelRemoteCommandRunner::shellQuote($driver->webUser());

        return <<<BASH
if test -e {$path} && ! grep -q '^# Managed by Pelican Deployment Manager$' {$path}; then
    echo 'The existing Nginx configuration was not created by this manager. Aborting without overwriting.' >&2
    exit 45
fi
printf '%s' {$encoded} | base64 -d > {$path}
chown -R {$user}:{$user} /var/www/pelican
chmod -R 755 /var/www/pelican/storage /var/www/pelican/bootstrap/cache
if command -v setsebool >/dev/null 2>&1; then
    setsebool -P httpd_can_network_connect_db 1
    if command -v semanage >/dev/null 2>&1; then
        semanage fcontext -a -t httpd_sys_content_t '/var/www/pelican(/.*)?' 2>/dev/null || semanage fcontext -m -t httpd_sys_content_t '/var/www/pelican(/.*)?'
        semanage fcontext -a -t httpd_sys_rw_content_t '/var/www/pelican/storage(/.*)?' 2>/dev/null || semanage fcontext -m -t httpd_sys_rw_content_t '/var/www/pelican/storage(/.*)?'
        semanage fcontext -a -t httpd_sys_rw_content_t '/var/www/pelican/bootstrap/cache(/.*)?' 2>/dev/null || semanage fcontext -m -t httpd_sys_rw_content_t '/var/www/pelican/bootstrap/cache(/.*)?'
        restorecon -Rv /var/www/pelican/storage /var/www/pelican/bootstrap/cache
    fi
fi
{$driver->nginxActivationScript()}
BASH;
    }

    private function healthcheckScript(string $domain): string
    {
        $domain = PanelRemoteCommandRunner::shellQuote($domain);

        return <<<BASH
panel_host={$domain}
code="$(curl --noproxy '*' --silent --show-error --output /dev/null --write-out '%{http_code}' --resolve "\${panel_host}:443:127.0.0.1" "https://\${panel_host}/")"
case "\$code" in 2??|3??) ;; *) echo "Panel returned HTTP \$code." >&2; exit 44;; esac
BASH;
    }

    private function sslScript(
        PanelOperatingSystemDriverInterface $driver,
        string $domain,
        string $email,
        ?string $cloudflareToken = null,
    ): string
    {
        $certificate = CertbotCertificateScript::issue($domain, $email, 'nginx', $cloudflareToken);
        $renewal = CertbotCertificateScript::renewal();
        $plugin = $driver->certificatePackageInstallationScript($cloudflareToken !== null);
        $domainArgument = PanelRemoteCommandRunner::shellQuote($domain);
        $configuration = $this->nginxTlsConfiguration($domain, $driver->phpFpmSocket());
        $encoded = PanelRemoteCommandRunner::shellQuote(base64_encode($configuration));
        $path = PanelRemoteCommandRunner::shellQuote($driver->nginxConfigurationPath());

        return <<<BASH
{$plugin}
{$certificate}
panel_domain={$domainArgument}
if grep -q '^APP_URL=' /var/www/pelican/.env; then
    sed -i "s#^APP_URL=.*#APP_URL=https://\${panel_domain}#" /var/www/pelican/.env
else
    printf 'APP_URL=https://%s\n' "\$panel_domain" >> /var/www/pelican/.env
fi
cd /var/www/pelican
php artisan optimize:clear
printf '%s' {$encoded} | base64 -d > {$path}
nginx -t
systemctl reload nginx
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

    private function nginxConfiguration(string $domain, string $socket): string
    {
        return <<<NGINX
# Managed by Pelican Deployment Manager
server {
    listen 80;
    listen [::]:80;
    server_name {$domain};
    root /var/www/pelican/public;
    index index.php;
    client_max_body_size 100m;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \\.php\$ {
        include fastcgi_params;
        fastcgi_pass unix:{$socket};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        fastcgi_read_timeout 300;
    }

    location ~ /\\.ht {
        deny all;
    }
}
NGINX;
    }

    private function nginxTlsConfiguration(string $domain, string $socket): string
    {
        return <<<NGINX
# Managed by Pelican Deployment Manager
server {
    listen 80;
    listen [::]:80;
    server_name {$domain};
    return 301 https://\$host\$request_uri;
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$domain};
    root /var/www/pelican/public;
    index index.php;
    client_max_body_size 100m;

    ssl_certificate /etc/letsencrypt/live/{$domain}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{$domain}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \\.php\$ {
        include fastcgi_params;
        fastcgi_pass unix:{$socket};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        fastcgi_read_timeout 300;
    }

    location ~ /\\.ht {
        deny all;
    }
}
NGINX;
    }

    private function databasePasswordContext(int $serverId): string
    {
        return 'jobs.install_panel.server.' . $serverId . '.database_password';
    }

    private function adminPasswordContext(int $serverId): string
    {
        return 'jobs.install_panel.server.' . $serverId . '.admin_password';
    }

    private function appKeyContext(int $serverId): string
    {
        return 'server_components.panel.server.' . $serverId . '.app_key';
    }
}
