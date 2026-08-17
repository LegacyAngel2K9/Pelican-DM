<?php

declare(strict_types=1);

namespace App\Services;

use App\Cloudflare\Api\CloudflareApiClientInterface;
use App\Cloudflare\Api\CloudflareApiException;
use App\Entities\JobException;
use App\Entities\NonRetryableJobException;
use App\Jobs\JobExecutionContext;
use App\Models\CloudflareZoneModel;
use App\Models\DnsOperationModel;
use App\Models\DnsRecordModel;
use App\Models\SslCertificateModel;
use App\Provisioning\Panel\PanelRemoteCommandRunner;
use App\Provisioning\Panel\PanelOperatingSystemDriverRegistry;
use App\Provisioning\Ssl\CertbotCertificateScript;
use App\Provisioning\Wings\WingsOperatingSystemDriverRegistry;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Throwable;

final readonly class DnsSslManagementService
{
    private const ACTIVE_JOB_STATUSES = ['pending', 'scheduled', 'queued', 'running', 'retrying'];
    private const HTTPS_PROXY_PORTS = [443, 2053, 2083, 2087, 2096, 8443];

    public function __construct(
        private DnsOperationModel $operations,
        private DnsRecordModel $records,
        private SslCertificateModel $certificates,
        private CloudflareZoneModel $zones,
        private BaseConnection $database,
        private ServerService $servers,
        private CloudflareAccountService $accounts,
        private CloudflareApiClientInterface $api,
        private SshHostKeyService $ssh,
        private PanelOperatingSystemDriverRegistry $panelDrivers,
        private WingsOperatingSystemDriverRegistry $wingsDrivers,
        private SecretRedactionService $redactor,
        private JobQueueService $queue,
        private AuditService $audit,
    ) {
    }

    /** @return array<string,mixed> */
    public function pageStateForUser(int $serverId, int $userId): array
    {
        $server = $this->servers->findForUser($serverId, $userId);
        $domain = $this->normalizeDomain((string) ($server['domain'] ?? ''));
        $addresses = $this->desiredRecords($serverId, $userId, $domain);
        $blockers = [];
        $warnings = [];
        $account = null;
        $zone = null;
        if ($domain === '') {
            $blockers[] = 'A primary domain is required.';
        }
        if ($server['cloudflare_account_id'] === null) {
            $blockers[] = 'Select a Cloudflare account on the server for automatic DNS.';
        } else {
            $account = $this->accounts->findForUser((int) $server['cloudflare_account_id'], $userId);
            if ($account['connection_status'] !== 'connected') {
                $blockers[] = 'The Cloudflare token and zone permissions must first be tested under Credentials.';
            }
            $zone = $domain === '' ? null : $this->matchingZone((int) $account['id'], $userId, $domain);
            if (! is_array($zone)) {
                $blockers[] = 'No validated Cloudflare zone matches the server domain.';
            } elseif ((string) $zone['dns_write_status'] !== 'allowed') {
                $warnings[] = 'DNS read access is verified. DNS Write is only attempted after you explicitly confirm an actual DNS or Certbot operation.';
            }
        }
        if ($addresses === []) {
            $blockers[] = 'Preflight has not detected any active public IPv4/IPv6 addresses.';
        }
        $latest = $this->latestOperation($serverId, $userId);
        if (is_array($latest) && $latest['job_id'] !== null
            && $this->database->table('provisioning_jobs')->where('id', $latest['job_id'])
                ->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() === 1) {
            $blockers[] = 'A DNS/SSL job is already active for this server.';
        }

        $components = $this->installedComponents($serverId, $userId);
        return [
            'ready' => $blockers === [], 'blockers' => array_values(array_unique($blockers)),
            'warnings' => array_values(array_unique($warnings)),
            'domain' => $domain === '' ? null : $domain, 'account' => $account, 'zone' => $zone,
            'origin_host' => (string) $server['host'],
            'desired_records' => $addresses, 'proxy_allowed' => $this->proxyAllowed($server, $components),
            'proxy_reason' => $this->proxyAllowed($server, $components) ? null
                : 'Node hostnames must be DNS only because Wings HTTPS and SFTP cannot both be proxied through standard Cloudflare ports.',
            'certificates' => $this->certificateRows($serverId, $userId), 'latest_operation' => $latest,
            'ssl_ready' => $components !== [],
            'ssl_challenge' => $server['cloudflare_account_id'] === null ? 'Let’s Encrypt HTTP-01' : 'Let’s Encrypt via Cloudflare DNS-01',
        ];
    }

    public function queueDnsForUser(
        int $serverId,
        int $userId,
        bool $proxied,
        bool $verifyRenewal,
        ?string $ipAddress = null,
    ): int {
        $state = $this->pageStateForUser($serverId, $userId);
        if (! $state['ready']) {
            throw new NonRetryableJobException(implode(' ', $state['blockers']));
        }
        if ($proxied && ! $state['proxy_allowed']) {
            throw new NonRetryableJobException((string) $state['proxy_reason']);
        }
        $accountId = (int) $state['account']['id'];
        $zone = $state['zone'];
        $token = $this->accounts->revealTokenForExecution($accountId, $userId);
        $remote = $this->api->listRecords($token, (string) $zone['zone_identifier'], (string) $state['domain']);
        $this->assertNoUnsafeConflicts($remote, $state['desired_records'], $serverId, $proxied);
        $payload = json_encode($state['desired_records'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $existing = $this->operations->where('server_id', $serverId)->where('user_id', $userId)
            ->whereIn('status', ['queued', 'executing', 'error'])->orderBy('id', 'DESC')->first();
        if (is_array($existing)) {
            $jobId = $existing['job_id'] === null ? null : (int) $existing['job_id'];
            if ($jobId !== null && $this->database->table('provisioning_jobs')->where('id', $jobId)
                ->whereIn('status', self::ACTIVE_JOB_STATUSES)->countAllResults() === 1) {
                return $jobId;
            }
            if ((int) $existing['cloudflare_account_id'] !== $accountId || (int) $existing['cloudflare_zone_id'] !== (int) $zone['id']) {
                throw new NonRetryableJobException('The existing DNS operation references a different Cloudflare account or zone.');
            }
            $jobId = $this->queue->enqueueDnsOperation($userId, $serverId, (int) $existing['id'], $ipAddress);
            $this->operations->update((int) $existing['id'], [
                'job_id' => $jobId, 'domain' => $state['domain'], 'status' => 'queued', 'proxied' => $proxied ? 1 : 0,
                'verify_renewal' => $verifyRenewal ? 1 : 0, 'desired_records_json' => $payload,
                'propagation_status' => 'pending', 'last_error' => null, 'completed_at' => null,
            ]);
            return $jobId;
        }

        $this->database->transBegin();
        try {
            $operationId = $this->operations->insert([
                'user_id' => $userId, 'server_id' => $serverId, 'cloudflare_account_id' => $accountId,
                'cloudflare_zone_id' => (int) $zone['id'], 'domain' => $state['domain'], 'status' => 'queued',
                'proxied' => $proxied ? 1 : 0, 'verify_renewal' => $verifyRenewal ? 1 : 0,
                'desired_records_json' => $payload, 'propagation_status' => 'pending',
            ], true);
            if ($operationId === false) {
                throw new JobException('The DNS operation could not be saved.');
            }
            $operationId = (int) $operationId;
            $jobId = $this->queue->enqueueDnsOperation($userId, $serverId, $operationId, $ipAddress);
            $this->operations->update($operationId, ['job_id' => $jobId]);
            $this->audit->record($userId, 'dns.operation_queued', 'dns_operation', $operationId, $ipAddress, [
                'server_id' => $serverId, 'domain' => $state['domain'], 'proxied' => $proxied,
                'record_count' => count($state['desired_records']), 'verify_renewal' => $verifyRenewal,
            ]);
            if (! $this->database->transCommit()) {
                throw new JobException('The DNS operation transaction failed.');
            }
            return $jobId;
        } catch (Throwable $exception) {
            $this->database->transRollback();
            throw $exception instanceof JobException ? $exception : new JobException('The DNS operation could not be queued.', previous: $exception);
        }
    }

    public function queueSslConfigurationForUser(
        int $serverId,
        int $userId,
        string $acmeEmail,
        bool $verifyRenewal,
        ?string $ipAddress = null,
    ): int
    {
        $server = $this->servers->findForUser($serverId, $userId);
        if ((string) $server['ssh_status'] !== 'connected' && (string) $server['ssh_status'] !== 'trusted') {
            throw new NonRetryableJobException('Verified SSH is required for SSL checks.');
        }
        if ($this->installedComponents($serverId, $userId) === []) {
            throw new NonRetryableJobException('An installed component for the selected server role is required for SSL setup.');
        }
        if ($this->normalizeDomain((string) ($server['domain'] ?? '')) === '') {
            throw new NonRetryableJobException('A primary domain is required for SSL setup.');
        }
        $acmeEmail = strtolower(trim($acmeEmail));
        if (filter_var($acmeEmail, FILTER_VALIDATE_EMAIL) === false || strlen($acmeEmail) > 254) {
            throw new NonRetryableJobException('Enter a valid email address for Let’s Encrypt.');
        }

        $domain = $this->normalizeDomain((string) $server['domain']);

        return $this->queue->enqueueSslConfiguration(
            $userId,
            $serverId,
            $acmeEmail,
            $domain,
            $verifyRenewal,
            $ipAddress,
        );
    }

    public function executeDns(array $job, JobExecutionContext $context): void
    {
        $payload = $this->decodePayload((string) ($job['payload_json'] ?? ''), 'operation_id');
        $operationId = (int) $payload['operation_id'];
        $serverId = (int) $job['server_id'];
        $userId = (int) $job['user_id'];
        $operation = $this->operations->where('id', $operationId)->where('server_id', $serverId)
            ->where('user_id', $userId)->first();
        if (! is_array($operation)) {
            throw new NonRetryableJobException('The DNS operation does not exist or does not belong to the job.');
        }
        $server = $this->servers->findForUser($serverId, $userId);
        $domain = $this->normalizeDomain((string) $operation['domain']);
        $zone = $this->zones->where('id', (int) $operation['cloudflare_zone_id'])
            ->where('cloudflare_account_id', (int) $operation['cloudflare_account_id'])->where('user_id', $userId)->first();
        if (! is_array($zone) || ! $this->domainInZone($domain, (string) $zone['name'])) {
            throw new NonRetryableJobException('The Cloudflare zone no longer matches the domain.');
        }
        $desired = $this->desiredRecords($serverId, $userId, $domain);
        if ($desired === []) {
            throw new NonRetryableJobException('No active public IP addresses are available at execution time.');
        }
        $proxied = (bool) $operation['proxied'];
        $components = $this->installedComponents($serverId, $userId);
        if ($proxied && ! $this->proxyAllowed($server, $components)) {
            throw new NonRetryableJobException("Cloudflare proxying is not allowed for this node's ports.");
        }
        $token = $this->accounts->revealTokenForExecution((int) $operation['cloudflare_account_id'], $userId);
        $cloudflareAccount = $this->accounts->findForUser((int) $operation['cloudflare_account_id'], $userId);
        try {
            $this->runStep($context, 'revalidate', 'Revalidating the token, zone, permissions, and conflicts', function () use ($token, $cloudflareAccount, $zone, $domain, $desired, $serverId, $proxied): string {
                $verified = $this->api->verifyToken($token, $cloudflareAccount['account_identifier']);
                if ($verified['status'] !== 'active') {
                    throw new NonRetryableJobException('The Cloudflare token is not active.');
                }
                $remote = $this->api->listRecords($token, (string) $zone['zone_identifier'], $domain);
                $this->assertNoUnsafeConflicts($remote, $desired, $serverId, $proxied);
                return 'The token, zone, and existing records were verified without changes.';
            });
            $this->operations->update($operationId, [
                'status' => 'executing', 'desired_records_json' => json_encode($desired, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'last_error' => null,
            ]);
            $this->runStep($context, 'records', 'Creating or synchronizing manager-owned A/AAAA records', function () use (
                $context, $token, $zone, $domain, $desired, $serverId, $userId, $operationId, $proxied,
            ): string {
                $remote = $this->api->listRecords($token, (string) $zone['zone_identifier'], $domain);
                $this->assertNoUnsafeConflicts($remote, $desired, $serverId, $proxied);
                $this->operations->update($operationId, ['mutation_started_at' => gmdate('Y-m-d H:i:s')]);
                return $this->reconcileRecords($context, $token, $zone, $remote, $desired, $serverId, $userId, $operationId, $proxied);
            });
            $this->runStep($context, 'propagation', 'Checking DNS propagation', function () use ($context, $domain, $desired, $proxied): string {
                $this->waitForPropagation($context, $domain, $desired, $proxied);
                return 'DNS lookup returns the expected address family.';
            });
            if ($components === []) {
                $context->step('origin_tls', 'skipped', 'No installed Panel/Wings component; origin TLS will be checked after installation.');
                $context->step('renewal', 'skipped', 'No installed component or certificate is ready for a renewal test yet.');
            } else {
                $this->inspectAndPersistSsl($serverId, $userId, $context, (bool) $operation['verify_renewal']);
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->operations->update($operationId, [
                'status' => 'completed', 'propagation_status' => 'verified', 'completed_at' => $now, 'last_error' => null,
            ]);
            $this->audit->record($userId, 'dns.operation_completed', 'dns_operation', $operationId, null, [
                'domain' => $domain, 'record_count' => count($desired), 'proxied' => $proxied,
            ]);
        } catch (Throwable $exception) {
            $safe = mb_substr($this->redactor->redact($exception->getMessage()), 0, 4_000, 'UTF-8');
            $this->operations->update($operationId, ['status' => 'error', 'last_error' => $safe]);
            throw $exception;
        }
    }

    public function executeSslConfiguration(array $job, JobExecutionContext $context): void
    {
        $payload = $this->decodePayload((string) ($job['payload_json'] ?? ''), 'acme_email');
        $serverId = (int) $job['server_id'];
        $userId = (int) $job['user_id'];
        $server = $this->servers->findForUser($serverId, $userId);
        $domain = $this->stableSslDomain($payload, (string) ($server['domain'] ?? ''));
        $acmeEmail = strtolower(trim((string) ($payload['acme_email'] ?? '')));
        if (filter_var($acmeEmail, FILTER_VALIDATE_EMAIL) === false || strlen($acmeEmail) > 254) {
            throw new NonRetryableJobException('The SSL job has an invalid Let’s Encrypt email address.');
        }
        $components = $this->installedComponents($serverId, $userId);
        if ($domain === '' || $components === []) {
            throw new NonRetryableJobException('A domain and installed component for the selected server role are required for SSL setup.');
        }

        $cloudflareToken = $this->cloudflareToken($server, $userId, $domain);
        $usesPanel = in_array('panel', $components, true);
        $distribution = (string) ($server['detected_os'] ?? '');
        $version = (string) ($server['detected_os_version'] ?? '');
        if ($usesPanel) {
            $driver = $this->panelDrivers->for($distribution, $version);
            $packages = $driver->certificatePackageInstallationScript($cloudflareToken !== null);
            $httpAuthenticator = 'nginx';
        } else {
            $driver = $this->wingsDrivers->for($distribution, $version);
            $packages = $driver->certificatePackageScript($cloudflareToken !== null);
            $httpAuthenticator = 'standalone';
        }

        $session = $this->ssh->connectVerifiedForUser($serverId, $userId);
        try {
            $runner = new PanelRemoteCommandRunner(
                $session,
                $this->redactor,
                $this->servers->revealSudoPasswordForExecution($serverId, $userId),
                array_values(array_filter([$cloudflareToken], 'is_string')),
            );
            $certificate = CertbotCertificateScript::issue(
                $domain,
                $acmeEmail,
                $httpAuthenticator,
                $cloudflareToken,
            );
            $renewal = CertbotCertificateScript::renewal();
            $serviceReload = $usesPanel
                ? CertbotCertificateScript::installForNginx($domain)
                : "if systemctl list-unit-files wings.service >/dev/null 2>&1; then systemctl try-restart wings.service; fi";
            $challenge = $cloudflareToken === null ? 'HTTP-01' : 'Cloudflare DNS-01';
            $this->runStep($context, 'certificate', 'Configuring Let’s Encrypt with ' . $challenge, fn (): string => $runner->privileged(
                $packages . "\n" . $certificate . "\n" . $serviceReload . "\n" . $renewal,
                1_200,
            ));
        } finally {
            $session->close();
        }

        $this->inspectAndPersistSsl($serverId, $userId, $context, (bool) ($payload['verify_renewal'] ?? false));
    }

    /** @param list<array<string,mixed>> $remote @param list<array{type:string,name:string,content:string}> $desired */
    private function assertNoUnsafeConflicts(array $remote, array $desired, int $serverId, bool $proxied): void
    {
        $wanted = [];
        foreach ($desired as $record) {
            $wanted[$record['type'] . '|' . strtolower($record['content'])] = true;
        }
        foreach ($remote as $record) {
            if (in_array($record['type'], ['CNAME', 'NS'], true)) {
                throw new NonRetryableJobException('An existing ' . $record['type'] . ' record with the same name blocks automatic DNS.');
            }
            if (! in_array($record['type'], ['A', 'AAAA'], true) || $this->managerOwned($record, $serverId)) {
                continue;
            }
            $key = $record['type'] . '|' . strtolower($record['content']);
            if (! isset($wanted[$key]) || (bool) $record['proxied'] !== $proxied) {
                throw new NonRetryableJobException('An existing A/AAAA record is not manager-owned and differs from the plan. Automatic overwriting is blocked.');
            }
        }
    }

    /** @param list<array<string,mixed>> $remote @param list<array{type:string,name:string,content:string}> $desired */
    private function reconcileRecords(
        JobExecutionContext $context, string $token, array $zone, array $remote, array $desired,
        int $serverId, int $userId, int $operationId, bool $proxied,
    ): string {
        $comment = $this->ownershipComment($serverId);
        $wanted = [];
        foreach ($desired as $record) {
            $wanted[$record['type'] . '|' . strtolower($record['content'])] = $record;
        }
        $satisfied = [];
        $changes = 0;
        foreach ($remote as $record) {
            if (! in_array($record['type'], ['A', 'AAAA'], true)) {
                continue;
            }
            $key = $record['type'] . '|' . strtolower($record['content']);
            if (isset($wanted[$key])) {
                if ($this->managerOwned($record, $serverId)
                    && ((bool) $record['proxied'] !== $proxied || (int) $record['ttl'] !== 1 || $record['comment'] !== $comment)) {
                    $record = $this->api->updateRecord($token, (string) $zone['zone_identifier'], $record['id'], [
                        'type' => $record['type'], 'name' => $wanted[$key]['name'], 'content' => $record['content'],
                        'ttl' => 1, 'proxied' => $proxied, 'comment' => $comment,
                    ]);
                    $changes++;
                }
                $satisfied[$key] = true;
                $this->persistRecord($record, $zone, $serverId, $userId, $operationId, $this->managerOwned($record, $serverId));
                continue;
            }
            if ($this->managerOwned($record, $serverId)) {
                $context->heartbeat();
                $this->api->deleteRecord($token, (string) $zone['zone_identifier'], $record['id']);
                $this->records->where('cloudflare_account_id', (int) $zone['cloudflare_account_id'])
                    ->where('remote_record_identifier', $record['id'])->set(['status' => 'removed'])->update();
                $changes++;
            }
        }
        foreach ($wanted as $key => $record) {
            if (isset($satisfied[$key])) {
                continue;
            }
            $context->heartbeat();
            $created = $this->api->createRecord($token, (string) $zone['zone_identifier'], [
                'type' => $record['type'], 'name' => $record['name'], 'content' => $record['content'],
                'ttl' => 1, 'proxied' => $proxied, 'comment' => $comment,
            ]);
            $this->persistRecord($created, $zone, $serverId, $userId, $operationId, true);
            $changes++;
        }
        return $changes . ' manager-owned DNS changes completed.';
    }

    private function inspectAndPersistSsl(int $serverId, int $userId, JobExecutionContext $context, bool $verifyRenewal): void
    {
        $server = $this->servers->findForUser($serverId, $userId);
        $domain = $this->normalizeDomain((string) ($server['domain'] ?? ''));
        $components = $this->installedComponents($serverId, $userId);
        if ($domain === '' || $components === []) {
            throw new NonRetryableJobException('A domain and installed Panel/Wings component are required for SSL checks.');
        }
        $session = $this->ssh->connectVerifiedForUser($serverId, $userId);
        try {
            $runner = new PanelRemoteCommandRunner(
                $session, $this->redactor, $this->servers->revealSudoPasswordForExecution($serverId, $userId),
            );
            $metadata = [];
            $this->runStep($context, 'origin_tls', 'Reading the origin certificate and verifying HTTPS', function () use (
                $context, $runner, $domain, $serverId, $userId, $components, &$metadata,
            ): string {
                $metadata = $this->parseCertificate($runner->privileged($this->certificateInspectionScript($domain), 90));
                foreach ($components as $component) {
                    $this->verifyOriginTls($serverId, $userId, $domain, $component, $runner, $context);
                }
                return 'The origin certificate, hostname, validity, and external TLS have been verified.';
            });
            if ($verifyRenewal) {
                $this->runStep($context, 'renewal', 'Running a targeted Certbot renewal dry run', function () use ($context, $runner, $domain): string {
                    $context->heartbeat(1_300);
                    return $runner->privileged(
                        CertbotCertificateScript::renewalDryRun($domain),
                        1_200,
                    );
                });
                $metadata['last_dry_run_at'] = gmdate('Y-m-d H:i:s');
            } else {
                $context->step('renewal', 'skipped', 'The renewal dry run was not explicitly selected; timer status was still checked.');
            }
            foreach ($components as $component) {
                $this->persistCertificate($serverId, $userId, $domain, $component, $metadata);
            }
        } finally {
            $session->close();
        }
    }

    /** @return array<string,mixed> */
    private function parseCertificate(string $output): array
    {
        $values = [];
        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $values[$key] = $value;
            }
        }
        foreach (['issuer_b64', 'subject_b64', 'not_before_b64', 'not_after_b64', 'fingerprint'] as $required) {
            if (! isset($values[$required]) || $values[$required] === '') {
                throw new JobException('The origin certificate returned incomplete metadata.');
            }
        }
        $decoded = [];
        foreach (['issuer_b64', 'subject_b64', 'not_before_b64', 'not_after_b64'] as $key) {
            $value = base64_decode($values[$key], true);
            if (! is_string($value) || $value === '') {
                throw new JobException('The origin certificate returned invalid encoded metadata.');
            }
            $decoded[$key] = $value;
        }
        try {
            $validFrom = new DateTimeImmutable($decoded['not_before_b64']);
            $expiry = new DateTimeImmutable($decoded['not_after_b64']);
        } catch (Throwable) {
            throw new JobException('The origin certificate validity date is invalid.');
        }
        $fingerprint = strtolower(str_replace(':', '', (string) $values['fingerprint']));
        if (preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) !== 1 || $expiry <= new DateTimeImmutable('now')) {
            throw new JobException('The origin certificate has expired or has an invalid fingerprint.');
        }
        return [
            'issuer' => $decoded['issuer_b64'],
            'subject' => $decoded['subject_b64'], 'fingerprint' => $fingerprint,
            'valid_from' => $validFrom->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'expiry' => $expiry->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'auto_renew' => ($values['auto_renew'] ?? 'no') === 'yes',
            'renewal_mechanism' => (string) ($values['renewal_mechanism'] ?? 'unknown'), 'last_dry_run_at' => null,
        ];
    }

    private function certificateInspectionScript(string $domain): string
    {
        $script = <<<'BASH'
domain=__DOMAIN__
cert="/etc/letsencrypt/live/${domain}/fullchain.pem"
test -s "$cert"
openssl x509 -in "$cert" -noout -checkhost "$domain"
issuer="$(openssl x509 -in "$cert" -noout -issuer | sed 's/^issuer=//')"
subject="$(openssl x509 -in "$cert" -noout -subject | sed 's/^subject=//')"
not_before="$(openssl x509 -in "$cert" -noout -startdate | sed 's/^notBefore=//')"
not_after="$(openssl x509 -in "$cert" -noout -enddate | sed 's/^notAfter=//')"
fingerprint="$(openssl x509 -in "$cert" -noout -fingerprint -sha256 | sed 's/^sha256 Fingerprint=//;s/^SHA256 Fingerprint=//')"
mechanism='none'
if systemctl is-enabled --quiet certbot.timer 2>/dev/null; then mechanism='certbot.timer'; fi
if systemctl is-enabled --quiet pelican-certbot-renew.timer 2>/dev/null; then mechanism='pelican-certbot-renew.timer'; fi
test -s "/etc/letsencrypt/renewal/${domain}.conf"
printf 'issuer_b64='; printf '%s' "$issuer" | base64 | tr -d '\n'; printf '\n'
printf 'subject_b64='; printf '%s' "$subject" | base64 | tr -d '\n'; printf '\n'
printf 'not_before_b64='; printf '%s' "$not_before" | base64 | tr -d '\n'; printf '\n'
printf 'not_after_b64='; printf '%s' "$not_after" | base64 | tr -d '\n'; printf '\n'
printf 'fingerprint=%s\n' "$fingerprint"
printf 'auto_renew=%s\n' "$([ "$mechanism" = 'none' ] && echo no || echo yes)"
printf 'renewal_mechanism=%s\n' "$mechanism"
BASH;
        return str_replace('__DOMAIN__', PanelRemoteCommandRunner::shellQuote($domain), $script);
    }

    private function verifyOriginTls(
        int $serverId,
        int $userId,
        string $domain,
        string $component,
        PanelRemoteCommandRunner $runner,
        JobExecutionContext $context,
    ): void {
        $port = $component === 'panel' ? 443 : $this->wingsPort($serverId, $userId);
        $path = $component === 'panel' ? '/' : '/api/system';
        $addresses = $this->desiredRecords($serverId, $userId, $domain);
        foreach ($addresses as $address) {
            $ip = $address['content'];
            $handle = curl_init('https://' . $domain . ':' . $port . $path);
            if ($handle === false) {
                throw new JobException('The origin HTTPS client could not be initialized.');
            }
            $resolved = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $receivedBytes = 0;
            $tooLarge = false;
            curl_setopt_array($handle, [
                CURLOPT_NOBODY => false, CURLOPT_RETURNTRANSFER => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $domain, $port, $resolved)],
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$receivedBytes, &$tooLarge): int {
                    $receivedBytes += strlen($chunk);
                    if ($receivedBytes > 1_048_576) {
                        $tooLarge = true;
                        return 0;
                    }
                    return strlen($chunk);
                },
            ]);
            $result = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $errorNumber = curl_errno($handle);
            $error = curl_error($handle);
            curl_close($handle);
            $validStatus = $component === 'wings' ? ($status >= 200 && $status < 300) || in_array($status, [401, 403], true)
                : $status >= 200 && $status < 500;
            if ($result === false && in_array($errorNumber, [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT], true)) {
                try {
                    $runner->privileged($this->localOriginTlsProbeScript($domain, $port, $path, $ip, $component), 45);
                    $context->log(
                        'warning',
                        'The manager network could not reach ' . $ip . ':' . $port
                        . '; the hostname, certificate, and HTTPS were instead verified locally on the server at the same address.',
                        'origin_tls',
                    );
                    continue;
                } catch (Throwable $fallbackException) {
                    $error .= '; the local server check failed: ' . $this->redactor->redact($fallbackException->getMessage());
                }
            }
            if ($result === false || ! $validStatus) {
                $reason = $tooLarge ? 'the response exceeded 1 MiB' : ($error ?: 'HTTP ' . $status);
                throw new JobException('Origin HTTPS check failed for ' . $component . ' via ' . $ip . ': ' . $reason);
            }
        }
    }

    private function localOriginTlsProbeScript(
        string $domain,
        int $port,
        string $path,
        string $ip,
        string $component,
    ): string {
        $resolved = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $resolve = PanelRemoteCommandRunner::shellQuote($domain . ':' . $port . ':' . $resolved);
        $url = PanelRemoteCommandRunner::shellQuote('https://' . $domain . ':' . $port . $path);
        $accepted = $component === 'wings' ? '2??|401|403' : '2??|3??|4??';

        return <<<BASH
code="\$(curl --noproxy '*' --silent --show-error --max-time 15 --output /dev/null --write-out '%{http_code}' --resolve {$resolve} {$url})"
case "\$code" in {$accepted}) ;; *) echo "Origin returned HTTP \$code." >&2; exit 59;; esac
BASH;
    }

    private function persistCertificate(int $serverId, int $userId, string $domain, string $component, array $metadata): void
    {
        $expiry = new DateTimeImmutable($metadata['expiry'], new DateTimeZone('UTC'));
        $status = $expiry->getTimestamp() <= time() + 30 * 86400 ? 'expiring' : 'valid';
        $fields = [
            'user_id' => $userId, 'server_id' => $serverId, 'domain' => $domain, 'component' => $component,
            'ssl_provider' => 'letsencrypt', 'certificate_issuer' => $metadata['issuer'],
            'certificate_subject' => $metadata['subject'], 'fingerprint_sha256' => $metadata['fingerprint'],
            'valid_from' => $metadata['valid_from'], 'certificate_expiry' => $metadata['expiry'],
            'auto_renew' => $metadata['auto_renew'] ? 1 : 0, 'renewal_mechanism' => $metadata['renewal_mechanism'],
            'status' => $status, 'last_checked_at' => gmdate('Y-m-d H:i:s'),
            'last_dry_run_at' => $metadata['last_dry_run_at'], 'last_error' => null,
        ];
        $existing = $this->certificates->where('server_id', $serverId)->where('domain', $domain)->where('component', $component)->first();
        $ok = is_array($existing) ? $this->certificates->update((int) $existing['id'], $fields) : $this->certificates->insert($fields, true);
        if ($ok === false) {
            throw new JobException('The SSL certificate status could not be saved.');
        }
    }

    private function persistRecord(array $record, array $zone, int $serverId, int $userId, int $operationId, bool $managed): void
    {
        $fields = [
            'user_id' => $userId, 'server_id' => $serverId,
            'cloudflare_account_id' => (int) $zone['cloudflare_account_id'], 'cloudflare_zone_id' => (int) $zone['id'],
            'dns_operation_id' => $operationId, 'remote_record_identifier' => $record['id'],
            'type' => $record['type'], 'name' => $record['name'], 'content' => $record['content'],
            'ttl' => $record['ttl'], 'proxied' => $record['proxied'] ? 1 : 0, 'managed_by_app' => $managed ? 1 : 0,
            'remote_comment' => $record['comment'], 'status' => 'active', 'observed_at' => gmdate('Y-m-d H:i:s'),
        ];
        $existing = $this->records->where('cloudflare_account_id', (int) $zone['cloudflare_account_id'])
            ->where('remote_record_identifier', $record['id'])->first();
        $ok = is_array($existing) ? $this->records->update((int) $existing['id'], $fields) : $this->records->insert($fields, true);
        if ($ok === false) {
            throw new JobException('The DNS record snapshot could not be saved.');
        }
    }

    /** @return list<array{type:string,name:string,content:string}> */
    private function desiredRecords(int $serverId, int $userId, string $domain): array
    {
        if ($domain === '') {
            return [];
        }
        $rows = $this->database->table('server_ip_addresses')->select('family,address')
            ->where('server_id', $serverId)->where('user_id', $userId)->where('is_active', 1)->where('is_public', 1)
            ->orderBy('family', 'ASC')->orderBy('address', 'ASC')->get()->getResultArray();
        $desired = [];
        foreach ($rows as $row) {
            $type = $row['family'] === 'ipv4' ? 'A' : ($row['family'] === 'ipv6' ? 'AAAA' : null);
            $flag = $type === 'A' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
            if ($type !== null && filter_var($row['address'], FILTER_VALIDATE_IP, $flag) !== false) {
                $desired[$type . '|' . strtolower((string) $row['address'])] = [
                    'type' => $type, 'name' => $domain, 'content' => strtolower((string) $row['address']),
                ];
            }
        }
        return array_values($desired);
    }

    private function matchingZone(int $accountId, int $userId, string $domain): ?array
    {
        $rows = $this->zones->where('cloudflare_account_id', $accountId)->where('user_id', $userId)
            ->where('is_active', 1)->where('status', 'active')->findAll();
        $match = null;
        foreach ($rows as $row) {
            if (is_array($row) && $this->domainInZone($domain, (string) $row['name'])
                && (! is_array($match) || strlen((string) $row['name']) > strlen((string) $match['name']))) {
                $match = $row;
            }
        }
        return $match;
    }

    private function domainInZone(string $domain, string $zone): bool
    {
        return $domain === $zone || str_ends_with($domain, '.' . $zone);
    }

    /** @return list<string> */
    private function installedComponents(int $serverId, int $userId): array
    {
        $server = $this->database->table('servers')->select('deployment_role')->where('id', $serverId)
            ->where('user_id', $userId)->get()->getRowArray();
        $allowed = match ((string) ($server['deployment_role'] ?? '')) {
            'panel' => ['panel'],
            'node' => ['wings'],
            'panel_node' => ['panel', 'wings'],
            default => [],
        };
        if ($allowed === []) {
            return [];
        }
        $rows = $this->database->table('server_components')->select('component')->where('server_id', $serverId)
            ->where('user_id', $userId)->where('installed', 1)->whereIn('component', $allowed)->get()->getResultArray();
        return array_values(array_map(static fn (array $row): string => (string) $row['component'], $rows));
    }

    private function proxyAllowed(array $server, array $components): bool
    {
        if (in_array('wings', $components, true) || in_array((string) $server['deployment_role'], ['node', 'panel_node'], true)) {
            return false;
        }
        return in_array(443, self::HTTPS_PROXY_PORTS, true);
    }

    private function wingsPort(int $serverId, int $userId): int
    {
        $row = $this->database->table('pelican_panel_nodes')->select('daemon_listen_port')
            ->where('matched_server_id', $serverId)->where('user_id', $userId)->orderBy('observed_at', 'DESC')->get()->getRowArray();
        $port = filter_var($row['daemon_listen_port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        return $port === false ? 8080 : (int) $port;
    }

    private function waitForPropagation(JobExecutionContext $context, string $domain, array $desired, bool $proxied): void
    {
        $wantedFamilies = array_values(array_unique(array_column($desired, 'type')));
        for ($attempt = 1; $attempt <= 18; $attempt++) {
            $context->heartbeat(180);
            $found = dns_get_record($domain, DNS_A | DNS_AAAA);
            $values = [];
            $families = [];
            foreach (is_array($found) ? $found : [] as $record) {
                if (isset($record['ip'])) {
                    $values[] = strtolower((string) $record['ip']); $families[] = 'A';
                }
                if (isset($record['ipv6'])) {
                    $values[] = strtolower((string) $record['ipv6']); $families[] = 'AAAA';
                }
            }
            $ok = $proxied
                ? array_diff($wantedFamilies, array_unique($families)) === []
                : array_diff(array_map(static fn (array $r): string => strtolower($r['content']), $desired), $values) === [];
            if ($ok) {
                return;
            }
            if ($attempt < 18) {
                sleep(10);
            }
        }
        throw new JobException('DNS propagation was not verified within three minutes. The job can be retried safely.');
    }

    private function managerOwned(array $record, int $serverId): bool
    {
        return hash_equals($this->ownershipComment($serverId), (string) ($record['comment'] ?? ''));
    }

    private function ownershipComment(int $serverId): string
    {
        return 'Managed by Pelican Deployment Manager server=' . $serverId;
    }

    /** @return list<array<string,mixed>> */
    private function certificateRows(int $serverId, int $userId): array
    {
        $rows = $this->certificates->where('server_id', $serverId)->where('user_id', $userId)->orderBy('component', 'ASC')->findAll();
        return array_values(array_map(static fn (array $row): array => [
            'component' => (string) $row['component'], 'provider' => (string) $row['ssl_provider'],
            'issuer' => (string) $row['certificate_issuer'], 'expiry' => (string) $row['certificate_expiry'],
            'auto_renew' => (bool) $row['auto_renew'], 'renewal_mechanism' => $row['renewal_mechanism'],
            'status' => (string) $row['status'], 'last_checked_at' => (string) $row['last_checked_at'],
            'last_dry_run_at' => $row['last_dry_run_at'],
        ], array_filter($rows, 'is_array')));
    }

    private function latestOperation(int $serverId, int $userId): ?array
    {
        $row = $this->operations->where('server_id', $serverId)->where('user_id', $userId)->orderBy('id', 'DESC')->first();
        return is_array($row) ? [
            'id' => (int) $row['id'], 'job_id' => $row['job_id'] === null ? null : (int) $row['job_id'],
            'status' => (string) $row['status'], 'domain' => (string) $row['domain'],
            'propagation_status' => (string) $row['propagation_status'], 'last_error' => $row['last_error'],
        ] : null;
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        if ($domain === '') {
            return '';
        }
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : $domain;
        if (! is_string($ascii) || strlen($ascii) > 253 || preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $ascii) !== 1) {
            throw new NonRetryableJobException('The server primary domain is invalid.');
        }
        return $ascii;
    }

    /** @param array<string,mixed> $payload */
    private function stableSslDomain(array $payload, string $currentDomain): string
    {
        $queuedDomain = $this->normalizeDomain((string) ($payload['domain'] ?? ''));
        $currentDomain = $this->normalizeDomain($currentDomain);
        if ($queuedDomain === '') {
            throw new NonRetryableJobException(
                'The SSL job is missing a locked certificate domain. Queue the SSL setup again.',
            );
        }
        if ($currentDomain === '' || ! hash_equals($queuedDomain, $currentDomain)) {
            throw new NonRetryableJobException(
                'The server primary domain changed after the SSL job was queued. '
                . 'No certificate change was made; queue the job again for the current domain.',
            );
        }

        return $queuedDomain;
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

        $account = $this->accounts->findForUser((int) $accountId, $userId);
        $token = $this->accounts->revealTokenForExecution((int) $accountId, $userId);
        $verified = $this->api->verifyToken($token, $account['account_identifier']);
        if ($verified['status'] !== 'active') {
            throw new NonRetryableJobException('The Cloudflare token is not active. SSL setup was stopped before changing the server.');
        }
        foreach ($this->api->listZones($token, $account['account_identifier']) as $zone) {
            if ($zone['status'] === 'active' && $this->domainInZone($domain, $zone['name'])) {
                try {
                    $this->api->listRecords($token, $zone['id'], $domain);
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

    /** @return array<string,mixed> */
    private function decodePayload(string $json, string $required): array
    {
        try {
            $payload = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new NonRetryableJobException('The DNS/SSL job payload is invalid.', previous: $exception);
        }
        if (! is_array($payload) || ($payload['schema'] ?? null) !== 1 || ! array_key_exists($required, $payload)) {
            throw new NonRetryableJobException('The DNS/SSL job is missing valid operation data.');
        }
        return $payload;
    }

    /** @param callable():string $operation */
    private function runStep(JobExecutionContext $context, string $key, string $message, callable $operation): void
    {
        if ($context->cancellationRequested()) {
            throw new NonRetryableJobException('The DNS/SSL operation was cancelled.');
        }
        $context->step($key, 'running', $message . '…');
        $context->heartbeat(180);
        $output = trim($operation());
        if ($output !== '') {
            $context->log('info', mb_substr($output, -4_000, null, 'UTF-8'), $key);
        }
        $context->step($key, 'completed', $message . ' completed.');
    }
}
