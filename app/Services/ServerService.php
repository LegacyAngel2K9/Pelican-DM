<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\CredentialNotFoundException;
use App\Entities\ServerException;
use App\Entities\ServerNotFoundException;
use App\Models\CloudflareAccountModel;
use App\Models\ServerDomainModel;
use App\Models\ServerFingerprintModel;
use App\Models\ServerModel;
use App\Models\SshCredentialModel;
use App\Security\EncryptionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeZone;
use Throwable;

final readonly class ServerService
{
    /** @var array<string, string> */
    public const DEPLOYMENT_ROLES = [
        'panel'      => 'Panel',
        'node'       => 'Node',
        'panel_node' => 'Panel + Node',
    ];

    public function __construct(
        private ServerModel $servers,
        private ServerDomainModel $domains,
        private ServerFingerprintModel $fingerprints,
        private ServerIpAddressService $ipAddresses,
        private SshCredentialModel $credentials,
        private CloudflareAccountModel $cloudflareAccounts,
        private BaseConnection $database,
        private EncryptionService $encryption,
        private AuditService $audit,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        $rows = $this->servers->where('user_id', $userId)->orderBy('name', 'ASC')->findAll();

        return array_values(array_map(
            fn (array $row): array => $this->safeRecord($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /** @return array<string, mixed> */
    public function findForUser(int $serverId, int $userId): array
    {
        return $this->safeRecord($this->ownedRecord($serverId, $userId));
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(int $userId, array $input, ?string $ipAddress = null): int
    {
        $fields = $this->validatedFields($userId, $input);
        $domain = $this->validateDomain((string) ($input['domain'] ?? ''), true);
        $sudoPassword = $this->validateSudoPassword((string) ($input['sudo_password'] ?? ''));
        $this->database->transBegin();

        try {
            $serverId = $this->servers->insert($fields + [
                'user_id'                  => $userId,
                'sudo_password_ciphertext' => $sudoPassword === null
                    ? null
                    : $this->encryption->encrypt($sudoPassword, 'servers.pending.sudo_password'),
                'status'                   => 'unprovisioned',
                'ssh_status'               => 'unverified',
                'preflight_status'         => 'not_run',
            ], true);

            if ($serverId === false) {
                throw new ServerException('The server could not be created. Make sure the name is unique.');
            }

            $serverId = (int) $serverId;

            if ($sudoPassword !== null && ! $this->servers->update($serverId, [
                'sudo_password_ciphertext' => $this->encryption->encrypt($sudoPassword, $this->sudoContext($serverId)),
            ])) {
                throw new ServerException('The sudo password could not be stored securely.');
            }

            $this->savePrimaryDomain($serverId, $userId, $domain);
            $this->audit->record($userId, 'server.created', 'server', $serverId, $ipAddress, [
                'host'            => $fields['host'],
                'deployment_role' => $fields['deployment_role'],
                'status'          => 'unprovisioned',
            ]);

            if (! $this->database->transCommit()) {
                throw new ServerException('The server transaction failed.');
            }

            return $serverId;
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof ServerException || $exception instanceof CredentialNotFoundException) {
                throw $exception;
            }

            throw new ServerException('The server could not be created.', previous: $exception);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    public function update(int $serverId, int $userId, array $input, ?string $ipAddress = null): void
    {
        $existing = $this->ownedRecord($serverId, $userId);
        $fields   = $this->validatedFields($userId, $input);
        $domain   = $this->validateDomain((string) ($input['domain'] ?? ''), true);
        $sudoPassword = $this->validateSudoPassword((string) ($input['sudo_password'] ?? ''));

        if ($sudoPassword !== null) {
            $fields['sudo_password_ciphertext'] = $this->encryption->encrypt($sudoPassword, $this->sudoContext($serverId));
        } elseif (! empty($input['clear_sudo_password'])) {
            $fields['sudo_password_ciphertext'] = null;
        }

        $identityChanged = $fields['host'] !== (string) $existing['host']
            || (int) $fields['ssh_port'] !== (int) $existing['ssh_port'];

        $this->database->transBegin();

        try {
            if (! $this->servers->update($serverId, $fields)) {
                throw new ServerException('The server could not be updated. Make sure the name is unique.');
            }

            $this->savePrimaryDomain($serverId, $userId, $domain);

            if ($identityChanged) {
                $now = gmdate('Y-m-d H:i:s');
                $this->fingerprints
                    ->where('server_id', $serverId)
                    ->where('status', 'trusted')
                    ->set(['status' => 'revoked', 'revoked_at' => $now])
                    ->update();
                $this->servers->update($serverId, [
                    'ssh_status'        => 'unverified',
                    'last_ssh_check_at' => null,
                    'preflight_status'  => 'not_run',
                    'last_preflight_at' => null,
                ]);
            }

            $this->audit->record($userId, 'server.updated', 'server', $serverId, $ipAddress, [
                'network_identity_changed' => $identityChanged,
                'deployment_role_before'   => (string) ($existing['deployment_role'] ?? 'unassigned'),
                'deployment_role_after'    => $fields['deployment_role'],
            ]);

            if (! $this->database->transCommit()) {
                throw new ServerException('The server transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof ServerException || $exception instanceof CredentialNotFoundException) {
                throw $exception;
            }

            throw new ServerException('The server could not be updated.', previous: $exception);
        }
    }

    public function delete(int $serverId, int $userId, ?string $ipAddress = null): void
    {
        $this->ownedRecord($serverId, $userId);
        $this->database->transBegin();

        try {
            $this->audit->record($userId, 'server.deleted', 'server', $serverId, $ipAddress);

            if (! $this->servers->delete($serverId) || ! $this->database->transCommit()) {
                throw new ServerException('The server could not be deleted.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof ServerException) {
                throw $exception;
            }

            throw new ServerException('The server could not be deleted.', previous: $exception);
        }
    }

    public function updateDeploymentRole(
        int $serverId,
        int $userId,
        string $deploymentRole,
        ?string $ipAddress = null,
    ): void {
        $record = $this->ownedRecord($serverId, $userId);
        $deploymentRole = trim($deploymentRole);

        if (! array_key_exists($deploymentRole, self::DEPLOYMENT_ROLES)) {
            throw new ServerException('Select whether the server should be used as Panel, Node, or Panel + Node.');
        }

        if ((string) ($record['deployment_role'] ?? 'unassigned') === $deploymentRole) {
            return;
        }

        if (! $this->servers->update($serverId, ['deployment_role' => $deploymentRole])) {
            throw new ServerException('The server role could not be updated.');
        }

        $this->audit->record($userId, 'server.deployment_role_updated', 'server', $serverId, $ipAddress, [
            'before' => (string) ($record['deployment_role'] ?? 'unassigned'),
            'after'  => $deploymentRole,
        ]);
    }

    /** @return array<string, mixed> */
    public function executionRecordForUser(int $serverId, int $userId): array
    {
        return $this->ownedRecord($serverId, $userId);
    }

    public function revealSudoPasswordForExecution(int $serverId, int $userId): ?string
    {
        $record = $this->ownedRecord($serverId, $userId);
        $ciphertext = $record['sudo_password_ciphertext'] ?? null;

        return is_string($ciphertext) && $ciphertext !== ''
            ? $this->encryption->decrypt($ciphertext, $this->sudoContext($serverId))
            : null;
    }

    public function primaryDomainForUser(int $serverId, int $userId): ?string
    {
        $this->ownedRecord($serverId, $userId);
        $row = $this->domains->where('server_id', $serverId)->where('role', 'primary')->first();

        return is_array($row) ? (string) $row['domain'] : null;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validatedFields(int $userId, array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));

        if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 120) {
            throw new ServerException('The server name must contain between 2 and 120 characters.');
        }

        $host = $this->validateHost((string) ($input['host'] ?? ''));
        $deploymentRole = trim((string) ($input['deployment_role'] ?? ''));

        if (! array_key_exists($deploymentRole, self::DEPLOYMENT_ROLES)) {
            throw new ServerException('Select whether the server should be used as Panel, Node, or Panel + Node.');
        }

        $port = filter_var($input['ssh_port'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65_535],
        ]);

        if ($port === false) {
            throw new ServerException('The SSH port must be between 1 and 65535.');
        }

        $credentialId = filter_var($input['ssh_credential_id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($credentialId === false || ! is_array($this->credentials
            ->where('id', $credentialId)
            ->where('user_id', $userId)
            ->first())) {
            throw new ServerException('The selected SSH credential is invalid or belongs to another account.');
        }

        $cloudflareId = null;
        $cloudflareInput = trim((string) ($input['cloudflare_account_id'] ?? ''));

        if ($cloudflareInput !== '') {
            $cloudflareId = filter_var($cloudflareInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($cloudflareId === false || ! is_array($this->cloudflareAccounts
                ->where('id', $cloudflareId)
                ->where('user_id', $userId)
                ->first())) {
                throw new ServerException('The selected Cloudflare account is invalid or belongs to another account.');
            }
        }

        $timezone = trim((string) ($input['timezone'] ?? 'Europe/Oslo'));

        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new ServerException('Invalid IANA time zone.');
        }

        $notes = trim((string) ($input['notes'] ?? ''));

        if (mb_strlen($notes, 'UTF-8') > 10_000) {
            throw new ServerException('Notes cannot exceed 10000 characters.');
        }

        return [
            'name'                  => $name,
            'host'                  => $host,
            'ssh_port'              => (int) $port,
            'ssh_credential_id'     => (int) $credentialId,
            'cloudflare_account_id' => $cloudflareId === false ? null : $cloudflareId,
            'timezone'              => $timezone,
            'notes'                 => $notes === '' ? null : $notes,
            'deployment_role'       => $deploymentRole,
        ];
    }

    private function validateHost(string $host): string
    {
        $host = strtolower(rtrim(trim($host), '.'));

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        if (strlen($host) > 253 || ! preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z/', $host)) {
            throw new ServerException('Host must be a valid IP address or hostname without a protocol.');
        }

        return $host;
    }

    private function validateDomain(string $domain, bool $optional): ?string
    {
        $domain = strtolower(rtrim(trim($domain), '.'));

        if ($domain === '' && $optional) {
            return null;
        }

        if (strlen($domain) > 253 || ! str_contains($domain, '.')
            || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+\z/', $domain)) {
            throw new ServerException('Domain/FQDN is invalid. Use only a domain name without a protocol.');
        }

        return $domain;
    }

    private function validateSudoPassword(string $password): ?string
    {
        if ($password === '') {
            return null;
        }

        if (strlen($password) > 4096) {
            throw new ServerException('The sudo password is too long.');
        }

        return $password;
    }

    private function savePrimaryDomain(int $serverId, int $userId, ?string $domain): void
    {
        $existing = $this->domains->where('server_id', $serverId)->where('role', 'primary')->first();

        if ($domain === null) {
            if (is_array($existing)) {
                $this->domains->delete((int) $existing['id']);
            }

            return;
        }

        if (is_array($existing)) {
            if (! $this->domains->update((int) $existing['id'], ['domain' => $domain])) {
                throw new ServerException('The primary domain could not be updated.');
            }

            return;
        }

        if ($this->domains->insert([
            'server_id' => $serverId,
            'user_id'   => $userId,
            'domain'    => $domain,
            'role'      => 'primary',
        ], true) === false) {
            throw new ServerException('The primary domain could not be saved.');
        }
    }

    /** @return array<string, mixed> */
    private function ownedRecord(int $serverId, int $userId): array
    {
        $record = $this->servers->where('id', $serverId)->where('user_id', $userId)->first();

        if (! is_array($record)) {
            throw new ServerNotFoundException();
        }

        return $record;
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function safeRecord(array $record): array
    {
        $domain = $this->domains->where('server_id', (int) $record['id'])->where('role', 'primary')->first();
        $addresses = $this->ipAddresses->listActiveForUser((int) $record['id'], (int) $record['user_id']);

        return [
            'id'                    => (int) $record['id'],
            'name'                  => (string) $record['name'],
            'host'                  => (string) $record['host'],
            'ssh_port'              => (int) $record['ssh_port'],
            'ssh_credential_id'     => (int) $record['ssh_credential_id'],
            'has_sudo_password'     => is_string($record['sudo_password_ciphertext'] ?? null) && $record['sudo_password_ciphertext'] !== '',
            'domain'                => is_array($domain) ? (string) $domain['domain'] : null,
            'ip_addresses'          => $addresses,
            'ipv4_addresses'        => array_values(array_filter($addresses, static fn (array $address): bool => $address['family'] === 'ipv4')),
            'ipv6_addresses'        => array_values(array_filter($addresses, static fn (array $address): bool => $address['family'] === 'ipv6')),
            'cloudflare_account_id' => $record['cloudflare_account_id'] === null ? null : (int) $record['cloudflare_account_id'],
            'timezone'              => (string) $record['timezone'],
            'notes'                 => $record['notes'] === null ? null : (string) $record['notes'],
            'deployment_role'       => (string) ($record['deployment_role'] ?? 'unassigned'),
            'deployment_role_label' => self::DEPLOYMENT_ROLES[(string) ($record['deployment_role'] ?? '')] ?? 'Not selected',
            'status'                => (string) $record['status'],
            'is_enabled'            => (bool) $record['is_enabled'],
            'ssh_status'            => (string) $record['ssh_status'],
            'last_ssh_check_at'     => $record['last_ssh_check_at'] === null ? null : (string) $record['last_ssh_check_at'],
            'preflight_status'      => (string) $record['preflight_status'],
            'last_preflight_at'     => $record['last_preflight_at'] === null ? null : (string) $record['last_preflight_at'],
            'detected_os'           => $record['detected_os'] === null ? null : (string) $record['detected_os'],
            'detected_os_version'   => $record['detected_os_version'] === null ? null : (string) $record['detected_os_version'],
            'created_at'            => (string) $record['created_at'],
            'updated_at'            => (string) $record['updated_at'],
        ];
    }

    private function sudoContext(int $serverId): string
    {
        return sprintf('servers.%d.sudo_password', $serverId);
    }
}
