<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\JobException;
use App\Entities\NonRetryableJobException;
use App\Entities\ServerException;
use App\Jobs\JobExecutionContext;
use App\Models\ServerComponentModel;
use App\Provisioning\Panel\PanelOperatingSystemDriverRegistry;
use App\Provisioning\Panel\PanelRemoteCommandRunner;
use App\Provisioning\Pelican\PelicanVersionDetector;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use JsonException;
use Throwable;

final readonly class PanelUpdateService
{
    private const ACTIVE_JOB_STATUSES = ['pending', 'scheduled', 'queued', 'running', 'retrying'];

    public function __construct(
        private BaseConnection $database,
        private ServerService $servers,
        private ServerComponentModel $components,
        private PelicanComponentStateService $componentStates,
        private PelicanVersionDetector $versionDetector,
        private PanelReleaseArtifactService $releases,
        private ReleaseMonitorService $releaseMonitor,
        private PanelOperatingSystemDriverRegistry $drivers,
        private SshHostKeyService $ssh,
        private SecretRedactionService $redactor,
        private JobQueueService $queue,
        private UpdateHistoryService $history,
        private AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function pageStateForUser(int $serverId, int $userId): array
    {
        $blockers = [];
        $component = null;
        $artifact = null;

        try {
            $this->assertBaseReady($serverId, $userId);
            $component = $this->requiredInstalledComponent($serverId, $userId);
            $artifact = $this->releases->latest();
        } catch (JobException|ServerException $exception) {
            $blockers[] = $exception->getMessage();
        }

        $currentVersion = is_array($component) && is_string($component['installed_version'] ?? null)
            ? trim((string) $component['installed_version'])
            : null;
        if (is_array($component) && ($currentVersion === null || $currentVersion === '')) {
            $blockers[] = 'The installed Panel version must be detected over SSH before updating.';
        }
        if ($artifact !== null && $currentVersion !== null && $currentVersion !== '') {
            if (version_compare($artifact->version, $currentVersion, '<=')) {
                $blockers[] = version_compare($artifact->version, $currentVersion, '==')
                    ? 'Panel is already at the latest verified version.'
                    : 'The verified release is older than the installed Panel; downgrading is blocked.';
            }
        }
        if ($this->database->table('provisioning_jobs')->where('server_id', $serverId)->where('user_id', $userId)
            ->whereIn('type', ['install_panel', 'update_panel'])->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() > 0) {
            $blockers[] = 'A Panel update is already active for this server.';
        }

        return [
            'ready' => $artifact !== null && $currentVersion !== null && $currentVersion !== '' && $blockers === [],
            'blockers' => array_values(array_unique($blockers)),
            'current_version' => $currentVersion,
            'target_version' => $artifact?->version,
            'target_tag' => $artifact?->tag,
        ];
    }

    public function queueForUser(int $serverId, int $userId, ?string $ipAddress = null): int
    {
        $state = $this->pageStateForUser($serverId, $userId);
        if (! $state['ready'] || ! is_string($state['target_version']) || ! is_string($state['current_version'])) {
            throw new NonRetryableJobException((string) ($state['blockers'][0] ?? 'The Panel update is not ready.'));
        }
        return $this->queueUpdate(
            $serverId, $userId, $state['current_version'], $state['target_version'], 'manual', null, $ipAddress,
        );
    }

    public function scheduleAutomaticForUser(int $serverId, int $userId, string $availableAtUtc): int
    {
        $this->assertBaseReady($serverId, $userId);
        $component = $this->requiredInstalledComponent($serverId, $userId);
        if (! (bool) $component['auto_update']) {
            throw new NonRetryableJobException('Automatic Panel updates are disabled.');
        }
        $artifact = $this->releases->latest();
        $oldVersion = is_string($component['installed_version'] ?? null) ? trim($component['installed_version']) : '';
        if ($oldVersion === '' || ! version_compare($artifact->version, $oldVersion, '>')) {
            throw new NonRetryableJobException('No newer verified Panel release is available.');
        }

        return $this->queueUpdate(
            $serverId, $userId, $oldVersion, $artifact->version, 'automatic', $availableAtUtc, null,
        );
    }

    private function queueUpdate(
        int $serverId,
        int $userId,
        string $oldVersion,
        string $targetVersion,
        string $trigger,
        ?string $availableAtUtc,
        ?string $ipAddress,
    ): int {
        $this->database->transBegin();
        try {
            $locked = $this->database->query(
                'SELECT id FROM servers WHERE id = ? AND user_id = ? AND is_enabled = 1 FOR UPDATE',
                [$serverId, $userId],
            )->getRowArray();
            if (! is_array($locked)) {
                throw new NonRetryableJobException('The server does not exist, is disabled, or does not belong to the account.');
            }
            if ($this->database->table('provisioning_jobs')->where('server_id', $serverId)->where('user_id', $userId)
                ->whereIn('type', ['install_panel', 'update_panel'])->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() > 0) {
                throw new NonRetryableJobException('A Panel update is already active for this server.');
            }
            $historyId = $this->history->createQueued(
                $userId, $serverId, 'panel', $oldVersion, $targetVersion, $trigger,
            );
            $jobId = $this->queue->enqueuePanelUpdate(
                $userId, $serverId, $historyId, $ipAddress, $availableAtUtc,
            );
            $this->history->attachJob($historyId, $jobId);
            $this->audit->record($userId, 'panel.update_queued', 'server', $serverId, $ipAddress, [
                'history_id' => $historyId, 'job_id' => $jobId,
                'old_version' => $oldVersion, 'target_version' => $targetVersion,
                'trigger' => $trigger, 'available_at' => $availableAtUtc,
            ]);
            if (! $this->database->transCommit()) {
                throw new JobException('The Panel update transaction failed.');
            }

            return $jobId;
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    /** @param array<string, mixed> $job */
    public function execute(array $job, JobExecutionContext $context): void
    {
        $payload = $this->decodePayload((string) ($job['payload_json'] ?? ''));
        $serverId = (int) $job['server_id'];
        $userId = (int) $job['user_id'];
        $history = $this->history->requiredForJob((int) $job['id'], $userId, $serverId, 'panel');
        if ((int) $history['id'] !== $payload['history_id']) {
            throw new NonRetryableJobException('The Panel job references the wrong update history record.');
        }
        $automatic = (string) $history['trigger_type'] === 'automatic';
        $targetVersion = (string) $history['target_version'];
        try {
            $server = $this->assertBaseReady($serverId, $userId);
            if ($automatic && ! (bool) $this->requiredInstalledComponent($serverId, $userId)['auto_update']) {
                throw new NonRetryableJobException('Automatic Panel updates were disabled before execution.');
            }
            $releaseCheck = $this->releaseMonitor->checkComponent('panel');
            if ($automatic && in_array($releaseCheck['status'], ['failed', 'rate_limited', 'deferred'], true)) {
                throw new JobException('The latest Panel release could not be revalidated. The automatic update is deferred.');
            }
            $artifact = $this->releases->latest();
            if (! hash_equals($targetVersion, $artifact->version)) {
                if (! $automatic) {
                    throw new NonRetryableJobException(
                        'The verified Panel release changed after confirmation. Open the server and confirm the new target version.',
                    );
                }
                $targetVersion = $artifact->version;
                $this->history->replaceTarget((int) $history['id'], $targetVersion);
                $context->log('info', 'The automatic Panel target was revalidated to ' . $targetVersion . '.');
            }
            $this->history->markRunning(
                (int) $history['id'],
                is_string($history['old_version'] ?? null) ? $history['old_version'] : null,
                $targetVersion,
            );
            $driver = $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);
            $domain = $this->servers->primaryDomainForUser($serverId, $userId);
            if ($domain === null) {
                throw new NonRetryableJobException('The Panel domain is missing.');
            }
            $session = $this->ssh->connectVerifiedForUser($serverId, $userId);
        } catch (Throwable $exception) {
            $willRetry = $this->willRetryAutomatically($job, $automatic, $exception);
            if ($willRetry) {
                $this->history->defer((int) $history['id'], $exception->getMessage());
            } else {
                $this->history->fail((int) $history['id'], $exception->getMessage());
            }
            if ($automatic && ! $willRetry) {
                $this->suspendAutomaticUpdates($serverId, $userId, $exception->getMessage());
            }
            throw $exception;
        }
        $mutationStarted = false;
        $maintenanceStarted = false;
        $historyStarted = true;
        $finalVersion = null;
        $backupPath = '/var/lib/pelican/.pdm-backups/panel-' . (int) $history['id'];

        try {
            $runner = new PanelRemoteCommandRunner(
                $session,
                $this->redactor,
                $this->servers->revealSudoPasswordForExecution($serverId, $userId),
            );
            $observed = $this->versionDetector->inspect($session);
            $panel = $observed['panel'];
            if ($panel['state'] !== 'installed' || $panel['service_status'] !== 'active') {
                throw new NonRetryableJobException('Panel update requires a complete installation with an active queue service.');
            }
            $oldVersion = is_string($panel['version']) ? trim($panel['version']) : '';
            if ($oldVersion === '') {
                throw new NonRetryableJobException('The actual Panel version could not be read over SSH.');
            }
            if (version_compare($oldVersion, $targetVersion, '>')) {
                throw new NonRetryableJobException('The installed Panel is newer than the target. Downgrading is blocked.');
            }

            $this->history->markRunning((int) $history['id'], $oldVersion, $targetVersion);
            if (in_array($releaseCheck['status'], ['failed', 'rate_limited', 'deferred'], true)) {
                $context->log('warning', 'The GitHub check could not update the cache; the confirmed release was verified from the latest cache.');
            }

            $this->runStep($context, 'revalidate', 'Revalidating Panel, OS, database tools, and disk', fn (): string => $runner->privileged(
                $this->preflightScript($targetVersion), 180,
            ));

            if (version_compare($oldVersion, $targetVersion, '==')) {
                foreach (['backup', 'maintenance', 'release', 'dependencies', 'database', 'runtime', 'permissions'] as $step) {
                    $context->step($step, 'skipped', 'The actual Panel version already matches the confirmed target.');
                }
            } else {
                $this->runStep($context, 'backup', 'Creating application and database backups', fn (): string => $runner->privileged(
                    $this->backupScript($backupPath), 1_800,
                ));
                $this->history->setBackupPath((int) $history['id'], $backupPath);
                $this->markComponentRunning($serverId, $userId, $targetVersion);
                $mutationStarted = true;

                $this->runStep($context, 'maintenance', 'Putting Panel into maintenance mode', function () use ($runner, &$maintenanceStarted): string {
                    $maintenanceStarted = true;

                    return $runner->privileged($this->maintenanceScript(), 120);
                });
                $this->runStep($context, 'release', 'Downloading, SHA-256-verifying, and extracting the release', fn (): string => $runner->privileged(
                    $this->releaseScript($artifact->downloadUrl, $artifact->sha256), 900,
                ));
                $this->runStep($context, 'dependencies', 'Installing locked production dependencies with Composer install', fn (): string => $runner->privileged(
                    $this->dependenciesScript(), 1_800,
                ));
                $this->runStep($context, 'database', 'Running Panel migrations and seeders', fn (): string => $runner->privileged(
                    $this->databaseMigrationScript(), 1_200,
                ));
                $this->runStep($context, 'permissions', 'Restoring secure ownership and file permissions', fn (): string => $runner->privileged(
                    $this->permissionsScript($driver->webUser()), 300,
                ));
                $this->runStep($context, 'runtime', 'Clearing caches, restarting the queue, and bringing Panel online', function () use ($runner, $targetVersion, &$maintenanceStarted): string {
                    $output = $runner->privileged($this->runtimeScript($targetVersion), 300);
                    $maintenanceStarted = false;

                    return $output;
                });
            }

            $this->runStep($context, 'healthcheck', 'Verifying Nginx, the queue, HTTPS, and the actual final version', fn (): string => $runner->privileged(
                $this->healthScript($domain), 180,
            ));
            $finalObservation = $this->versionDetector->inspect($session);
            $finalVersion = is_string($finalObservation['panel']['version']) ? $finalObservation['panel']['version'] : null;
            if ($finalObservation['panel']['state'] !== 'installed'
                || $finalObservation['panel']['service_status'] !== 'active'
                || $finalVersion === null
                || ! hash_equals($targetVersion, $finalVersion)) {
                throw new JobException('Panel did not pass the final discovery, service, and version checks.');
            }
            $this->componentStates->observe($serverId, $userId, $finalObservation);
            $now = gmdate('Y-m-d H:i:s');
            $this->components->where('server_id', $serverId)->where('component', 'panel')->set([
                'status' => 'installed', 'installed' => 1, 'target_version' => $targetVersion,
                'installed_version' => $finalVersion, 'latest_version' => $targetVersion,
                'service_status' => 'active', 'health_status' => 'healthy', 'last_error' => null,
                'last_update_at' => $now, 'updated_at' => $now,
                'auto_update_next_at' => null,
            ])->update();
            $this->audit->record($userId, 'panel.updated', 'server', $serverId, null, [
                'old_version' => $oldVersion, 'target_version' => $targetVersion,
                'final_version' => $finalVersion, 'backup_path' => version_compare($oldVersion, $targetVersion, '==') ? null : $backupPath,
                'sha256_verified' => true,
            ]);
            $this->history->complete((int) $history['id'], $finalVersion);
        } catch (Throwable $exception) {
            if ($maintenanceStarted) {
                try {
                    $runner->privileged('cd /var/www/pelican && php artisan up || true; systemctl restart pelican-queue.service || true', 180);
                    $context->log('warning', 'Panel was taken out of maintenance mode after the failure. The backup was preserved for controlled recovery.');
                } catch (Throwable $recoveryException) {
                    $context->log('error', 'Could not bring Panel online automatically after the failure: ' . $this->redactor->redact($recoveryException->getMessage()));
                }
            }
            $safeError = mb_substr($this->redactor->redact($exception->getMessage()), 0, 4_000, 'UTF-8');
            if ($historyStarted) {
                $willRetry = ! $mutationStarted && $this->willRetryAutomatically($job, $automatic, $exception);
                if ($willRetry) {
                    $this->history->defer((int) $history['id'], $safeError);
                } else {
                    $this->history->fail((int) $history['id'], $safeError, $finalVersion);
                }
                if ($automatic && ! $willRetry) {
                    $this->suspendAutomaticUpdates($serverId, $userId, $safeError);
                }
            }
            if ($mutationStarted) {
                $this->components->where('server_id', $serverId)->where('component', 'panel')->set([
                    'status' => 'update_failed', 'health_status' => 'critical', 'last_error' => $safeError,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ])->update();
                throw new NonRetryableJobException(
                    'The Panel update stopped after remote changes began. Automatic retry is blocked; review the job and backup.',
                    previous: $exception,
                );
            }
            throw $exception;
        } finally {
            $session->close();
        }
    }

    /** @return array<string, mixed> */
    private function assertBaseReady(int $serverId, int $userId): array
    {
        $server = $this->servers->executionRecordForUser($serverId, $userId);
        if (! (bool) $server['is_enabled'] || ! in_array((string) $server['ssh_status'], ['trusted', 'connected'], true)) {
            throw new NonRetryableJobException('The server and SSH fingerprint must be enabled and verified.');
        }
        if (! in_array((string) ($server['deployment_role'] ?? ''), ['panel', 'panel_node'], true)) {
            throw new NonRetryableJobException('The server role must be Panel or Panel + Node.');
        }
        if ((string) $server['preflight_status'] !== 'passed') {
            throw new NonRetryableJobException('A successful read-only preflight is required.');
        }
        $this->drivers->for((string) $server['detected_os'], (string) $server['detected_os_version']);

        return $server;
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
        $this->components->where('server_id', $serverId)->where('user_id', $userId)->where('component', 'panel')->set([
            'auto_update' => 0, 'auto_update_next_at' => null, 'last_error' => $safeReason,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ])->update();
        $this->audit->record($userId, 'component.auto_update_suspended', 'server', $serverId, null, [
            'component' => 'panel', 'reason' => $safeReason,
        ]);
    }

    /** @return array<string, mixed> */
    private function requiredInstalledComponent(int $serverId, int $userId): array
    {
        $component = $this->componentStates->rawStatus($serverId, $userId, 'panel');
        if (! is_array($component) || ! (bool) $component['installed']) {
            throw new NonRetryableJobException('A complete existing Panel installation must be observed first.');
        }

        return $component;
    }

    /** @return array{history_id:int} */
    private function decodePayload(string $encoded): array
    {
        try {
            $payload = json_decode($encoded, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new NonRetryableJobException('The Panel update job has an invalid payload.', previous: $exception);
        }
        $historyId = filter_var($payload['history_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_array($payload) || ($payload['schema'] ?? null) !== 1 || $historyId === false) {
            throw new NonRetryableJobException('The Panel update job is missing valid history.');
        }

        return ['history_id' => (int) $historyId];
    }

    /** @param callable():string $operation */
    private function runStep(JobExecutionContext $context, string $key, string $message, callable $operation): void
    {
        if ($context->cancellationRequested()) {
            throw new NonRetryableJobException('The Panel update was cancelled before the next step.');
        }
        $context->step($key, 'running', $message . '…');
        $context->heartbeat(2_400);
        $output = trim($operation());
        if ($output !== '') {
            $context->log('info', mb_substr($output, -4_000, null, 'UTF-8'), $key);
        }
        $context->step($key, 'completed', $message . ' completed.');
    }

    private function markComponentRunning(int $serverId, int $userId, string $targetVersion): void
    {
        if (! $this->components->where('server_id', $serverId)->where('user_id', $userId)->where('component', 'panel')->set([
            'status' => 'updating', 'target_version' => $targetVersion, 'health_status' => 'warning',
            'last_error' => null, 'updated_at' => gmdate('Y-m-d H:i:s'),
        ])->update()) {
            throw new JobException('The Panel component could not be marked as updating.');
        }
    }

    private function preflightScript(string $targetVersion): string
    {
        $target = PanelRemoteCommandRunner::shellQuote($targetVersion);

        $script = <<<'BASH'
test -f /var/www/pelican/artisan
test -f /var/www/pelican/composer.json
test -f /var/www/pelican/.env
command -v php >/dev/null
command -v composer >/dev/null
command -v curl >/dev/null
command -v tar >/dev/null
command -v sha256sum >/dev/null
command -v systemctl >/dev/null
command -v nginx >/dev/null
dump_command="$(command -v mariadb-dump || command -v mysqldump || true)"
test -n "$dump_command"
available="$(df -PB1 /var/www/pelican | awk 'NR == 2 {print $4}')"
test "$available" -ge 2147483648
printf 'Target %s, ledig disk %s bytes\n' __TARGET__ "$available"
BASH;

        return str_replace('__TARGET__', $target, $script);
    }

    private function backupScript(string $backupPath): string
    {
        $backup = PanelRemoteCommandRunner::shellQuote($backupPath);

        $script = <<<'BASH'
backup=__BACKUP__
install -d -m 0700 "$backup"
tar --warning=no-file-changed \
    --exclude='./storage/logs/*' \
    --exclude='./storage/framework/cache/*' \
    --exclude='./storage/framework/sessions/*' \
    --exclude='./storage/framework/views/*' \
    --exclude='./node_modules' \
    -C /var/www/pelican -czf "$backup/panel-files.tar.gz" .
db_config="$(mktemp)"
db_name_file="$(mktemp)"
cleanup() { rm -f "$db_config" "$db_name_file"; }
trap cleanup EXIT
cd /var/www/pelican
php -- "$db_config" "$db_name_file" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$connection = config('database.connections.' . config('database.default'));
if (! is_array($connection) || ($connection['driver'] ?? null) !== 'mysql') {
    fwrite(STDERR, "Only MySQL/MariaDB backup is supported.\n");
    exit(70);
}
$quote = static fn (mixed $value): string => '"' . str_replace(
    ["\\", '"', "\r", "\n"], ["\\\\", '\\"', '', '\\n'], (string) $value,
) . '"';
$lines = ['[client]'];
foreach (['host', 'port', 'username' => 'user', 'password', 'unix_socket' => 'socket'] as $source => $target) {
    if (is_int($source)) { $source = $target; }
    if (($connection[$source] ?? '') !== '') { $lines[] = $target . '=' . $quote($connection[$source]); }
}
file_put_contents($argv[1], implode("\n", $lines) . "\n", LOCK_EX);
chmod($argv[1], 0600);
file_put_contents($argv[2], (string) ($connection['database'] ?? ''), LOCK_EX);
chmod($argv[2], 0600);
PHP
database_name="$(cat "$db_name_file")"
if ! printf '%s' "$database_name" | grep -Eq '^[A-Za-z0-9_$-]+$'; then
    echo 'The database name cannot be used safely by the backup tool.' >&2
    exit 71
fi
dump_command="$(command -v mariadb-dump || command -v mysqldump)"
"$dump_command" --defaults-extra-file="$db_config" --single-transaction --quick --routines --events --databases "$database_name" \
    | gzip -9 > "$backup/panel-database.sql.gz"
test -s "$backup/panel-files.tar.gz"
test -s "$backup/panel-database.sql.gz"
(cd "$backup" && sha256sum panel-files.tar.gz panel-database.sql.gz > SHA256SUMS)
chmod 0600 "$backup"/*
printf 'Backup saved to %s\n' "$backup"
BASH;

        return str_replace('__BACKUP__', $backup, $script);
    }

    private function maintenanceScript(): string
    {
        return <<<'BASH'
cd /var/www/pelican
php artisan down --retry=60
BASH;
    }

    private function releaseScript(string $url, string $sha256): string
    {
        $url = PanelRemoteCommandRunner::shellQuote($url);
        $sha = PanelRemoteCommandRunner::shellQuote($sha256);

        $script = <<<'BASH'
archive="$(mktemp --suffix=.tar.gz)"
trap 'rm -f "$archive"' EXIT
curl --fail --show-error --location --proto '=https' --tlsv1.2 __URL__ --output "$archive"
printf '%s  %s\n' __SHA__ "$archive" | sha256sum --check --status
if tar -tzf "$archive" | grep -Eq '(^/|(^|/)\.\.(/|$))'; then
    echo 'Release-arkivet inneholder en utrygg sti.' >&2
    exit 72
fi
tar -xzf "$archive" -C /var/www/pelican
BASH;

        return str_replace(['__URL__', '__SHA__'], [$url, $sha], $script);
    }

    private function dependenciesScript(): string
    {
        return <<<'BASH'
cd /var/www/pelican
chmod -R 755 storage bootstrap/cache
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction
php artisan storage:link || test -L public/storage
BASH;
    }

    private function databaseMigrationScript(): string
    {
        return <<<'BASH'
cd /var/www/pelican
php artisan optimize:clear
php artisan filament:optimize
php artisan migrate --seed --force
BASH;
    }

    private function runtimeScript(string $targetVersion): string
    {
        $target = PanelRemoteCommandRunner::shellQuote($targetVersion);

        $script = <<<'BASH'
cd /var/www/pelican
printf '%s\n' __TARGET__ > .pdm-release
chmod 0644 .pdm-release
php artisan queue:restart
systemctl restart pelican-queue.service
php artisan up
BASH;

        return str_replace('__TARGET__', $target, $script);
    }

    private function permissionsScript(string $webUser): string
    {
        $user = PanelRemoteCommandRunner::shellQuote($webUser);

        $script = <<<'BASH'
chown -R __USER__:__USER__ /var/www/pelican
find /var/www/pelican/storage /var/www/pelican/bootstrap/cache -type d -exec chmod 0755 {} +
find /var/www/pelican/storage /var/www/pelican/bootstrap/cache -type f -exec chmod 0644 {} +
BASH;

        return str_replace('__USER__', $user, $script);
    }

    private function healthScript(string $domain): string
    {
        $domain = PanelRemoteCommandRunner::shellQuote($domain);

        $script = <<<'BASH'
nginx -t
systemctl is-active --quiet pelican-queue.service
domain=__DOMAIN__
status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' \
    --resolve "${domain}:443:127.0.0.1" --connect-timeout 10 --max-time 30 "https://${domain}/")"
case "$status" in 2??|3??) ;; *) echo "Unexpected local HTTPS status: $status" >&2; exit 73;; esac
printf 'Queue active, Nginx valid, lokal HTTPS %s\n' "$status"
BASH;

        return str_replace('__DOMAIN__', $domain, $script);
    }
}
