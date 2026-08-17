<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\HostKeyMismatchException;
use App\Entities\HostKeyNotTrustedException;
use App\Entities\ServerNotFoundException;
use App\Entities\SshConnectionException;
use App\Entities\SshHostKey;
use App\Models\ServerFingerprintModel;
use App\Models\ServerModel;
use App\Provisioning\SSH\SshClientFactoryInterface;
use App\Provisioning\SSH\SshSessionInterface;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final readonly class SshHostKeyService
{
    public function __construct(
        private ServerModel $servers,
        private ServerFingerprintModel $fingerprints,
        private BaseConnection $database,
        private SshCredentialService $credentials,
        private SshClientFactoryInterface $factory,
        private AuditService $audit,
    ) {
    }

    public function discoverForUser(int $serverId, int $userId): SshHostKey
    {
        $server  = $this->ownedServer($serverId, $userId);
        $session = $this->factory->connect((string) $server['host'], (int) $server['ssh_port']);

        try {
            return $this->parseHostKey($session->publicHostKey());
        } finally {
            $session->close();
        }
    }

    public function trustForUser(
        int $serverId,
        int $userId,
        string $expectedFingerprint,
        ?string $ipAddress = null,
    ): SshHostKey {
        $server = $this->ownedServer($serverId, $userId);
        $actual = $this->discoverForUser($serverId, $userId);

        if (! hash_equals($actual->fingerprintSha256, trim($expectedFingerprint))) {
            $this->audit->securityEvent('ssh.host_key_confirmation_mismatch', 'warning', $userId, $ipAddress, [
                'server_id' => $serverId,
                'host'      => $server['host'],
                'observed'  => $actual->fingerprintSha256,
            ]);

            throw new SshConnectionException('The fingerprint changed before confirmation. No key was trusted.');
        }

        $transactionOpen = true;
        $this->database->transBegin();

        try {
            $lock = $this->database->query(
                'SELECT id FROM servers WHERE id = ? AND user_id = ? FOR UPDATE',
                [$serverId, $userId],
            )->getRowArray();

            if (! is_array($lock)) {
                throw new ServerNotFoundException();
            }

            $trusted = $this->trustedRecord($serverId);

            if ($trusted !== null && ! hash_equals($this->keyMaterial((string) $trusted['public_key']), $this->keyMaterial($actual->publicKey))) {
                $this->recordMismatch($server, $userId, $actual, $ipAddress);

                if (! $this->database->transCommit()) {
                    throw new SshConnectionException('The SSH security event could not be saved.');
                }

                $transactionOpen = false;
                throw new HostKeyMismatchException();
            }

            $now = gmdate('Y-m-d H:i:s');

            if ($trusted === null) {
                $fingerprintId = $this->fingerprints->insert([
                    'server_id'             => $serverId,
                    'algorithm'             => $actual->algorithm,
                    'fingerprint_sha256'    => $actual->fingerprintSha256,
                    'public_key'            => $actual->publicKey,
                    'status'                => 'trusted',
                    'trusted_by_user_id'    => $userId,
                    'trusted_at'            => $now,
                    'last_seen_at'          => $now,
                    'created_at'            => $now,
                ], true);

                if ($fingerprintId === false) {
                    throw new SshConnectionException('The SSH fingerprint could not be saved.');
                }
            } else {
                $this->fingerprints->update((int) $trusted['id'], ['last_seen_at' => $now]);
            }

            $this->servers->update($serverId, ['ssh_status' => 'trusted', 'last_ssh_check_at' => $now]);
            $this->audit->record($userId, 'server.ssh_host_key_trusted', 'server', $serverId, $ipAddress, [
                'algorithm'   => $actual->algorithm,
                'fingerprint' => $actual->fingerprintSha256,
            ]);

            if (! $this->database->transCommit()) {
                throw new SshConnectionException('The SSH fingerprint transaction failed.');
            }

            $transactionOpen = false;

            return $actual;
        } catch (Throwable $exception) {
            if ($transactionOpen) {
                $this->database->transRollback();
            }

            throw $exception;
        }
    }

    public function connectVerifiedForUser(int $serverId, int $userId, ?string $ipAddress = null): SshSessionInterface
    {
        $server  = $this->ownedServer($serverId, $userId);
        $trusted = $this->trustedRecord($serverId);

        if ($trusted === null) {
            throw new HostKeyNotTrustedException();
        }

        $session = $this->factory->connect((string) $server['host'], (int) $server['ssh_port']);

        try {
            $actual = $this->parseHostKey($session->publicHostKey());

            if (! hash_equals($this->keyMaterial((string) $trusted['public_key']), $this->keyMaterial($actual->publicKey))) {
                $this->recordMismatch($server, $userId, $actual, $ipAddress);
                throw new HostKeyMismatchException();
            }

            $credential = $this->credentials->revealForExecution((int) $server['ssh_credential_id'], $userId);
            $session->authenticate($credential);
            $now = gmdate('Y-m-d H:i:s');
            $this->fingerprints->update((int) $trusted['id'], ['last_seen_at' => $now]);
            $this->servers->update($serverId, ['ssh_status' => 'connected', 'last_ssh_check_at' => $now]);

            return $session;
        } catch (Throwable $exception) {
            $session->close();
            $this->servers->update($serverId, [
                'ssh_status'          => $exception instanceof HostKeyMismatchException ? 'host_key_mismatch' : 'connection_failed',
                'last_ssh_check_at'   => gmdate('Y-m-d H:i:s'),
            ]);

            throw $exception;
        }
    }

    public function testConnectionForUser(int $serverId, int $userId, ?string $ipAddress = null): void
    {
        $session = $this->connectVerifiedForUser($serverId, $userId, $ipAddress);

        try {
            $this->audit->record($userId, 'server.ssh_connection_tested', 'server', $serverId, $ipAddress, [
                'result' => 'connected',
            ]);
        } finally {
            $session->close();
        }
    }

    /** @return array<string, mixed>|null */
    public function trustedForUser(int $serverId, int $userId): ?array
    {
        $this->ownedServer($serverId, $userId);
        $record = $this->trustedRecord($serverId);

        if ($record === null) {
            return null;
        }

        unset($record['public_key']);

        return $record;
    }

    public function parseHostKey(string $publicKey): SshHostKey
    {
        $parts = preg_split('/\s+/', trim($publicKey), 3);

        if (! is_array($parts) || count($parts) < 2 || ! preg_match('/\A[A-Za-z0-9@._+-]+\z/', $parts[0])) {
            throw new SshConnectionException('The SSH host key format is invalid.');
        }

        $binary = base64_decode($parts[1], true);

        if ($binary === false || $binary === '') {
            throw new SshConnectionException('The SSH host key data could not be validated.');
        }

        $normalized  = $parts[0] . ' ' . $parts[1];
        $fingerprint = 'SHA256:' . rtrim(base64_encode(hash('sha256', $binary, true)), '=');

        return new SshHostKey($parts[0], $fingerprint, $normalized);
    }

    /** @param array<string, mixed> $server */
    private function recordMismatch(array $server, int $userId, SshHostKey $actual, ?string $ipAddress): void
    {
        $this->audit->securityEvent('ssh.host_key_mismatch', 'critical', $userId, $ipAddress, [
            'server_id'            => (int) $server['id'],
            'host'                 => (string) $server['host'],
            'observed_algorithm'   => $actual->algorithm,
            'observed_fingerprint' => $actual->fingerprintSha256,
        ]);
    }

    /** @return array<string, mixed> */
    private function ownedServer(int $serverId, int $userId): array
    {
        $server = $this->servers->where('id', $serverId)->where('user_id', $userId)->first();

        if (! is_array($server)) {
            throw new ServerNotFoundException();
        }

        return $server;
    }

    /** @return array<string, mixed>|null */
    private function trustedRecord(int $serverId): ?array
    {
        $record = $this->fingerprints
            ->where('server_id', $serverId)
            ->where('status', 'trusted')
            ->orderBy('id', 'DESC')
            ->first();

        return is_array($record) ? $record : null;
    }

    private function keyMaterial(string $publicKey): string
    {
        $parts = preg_split('/\s+/', trim($publicKey), 3);

        return is_array($parts) && count($parts) >= 2 ? $parts[1] : trim($publicKey);
    }
}
