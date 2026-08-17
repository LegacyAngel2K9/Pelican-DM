<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\CredentialException;
use App\Entities\CredentialNotFoundException;
use App\Entities\SshAuthenticationType;
use App\Entities\SshCredentialMaterial;
use App\Models\SshCredentialModel;
use App\Security\EncryptionService;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final readonly class SshCredentialService
{
    public function __construct(
        private SshCredentialModel $credentials,
        private BaseConnection $database,
        private EncryptionService $encryption,
        private AuditService $audit,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        $rows = $this->credentials
            ->where('user_id', $userId)
            ->orderBy('name', 'ASC')
            ->findAll();

        return array_values(array_map(
            fn (array $row): array => $this->safeRecord($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function findForUser(int $credentialId, int $userId): array
    {
        return $this->safeRecord($this->ownedRecord($credentialId, $userId));
    }

    public function create(
        int $userId,
        string $name,
        string $username,
        int $port,
        string $authenticationType,
        ?string $password,
        ?string $privateKey,
        ?string $privateKeyPassphrase,
        ?string $ipAddress = null,
    ): int {
        $name     = $this->validateName($name);
        $username = $this->validateUsername($username);
        $port     = $this->validatePort($port);
        $type     = SshAuthenticationType::fromInput($authenticationType);

        $this->validateSecretCombination($type, $password, $privateKey, $privateKeyPassphrase, false);
        $this->database->transBegin();

        try {
            $credentialId = $this->credentials->insert([
                'user_id'      => $userId,
                'name'         => $name,
                'ssh_username' => $username,
                'ssh_port'     => $port,
                'auth_type'    => $type->value,
            ], true);

            if ($credentialId === false) {
                throw new CredentialException('The SSH credential could not be created. Make sure the name is unique.');
            }

            $credentialId = (int) $credentialId;
            $updated      = $this->credentials->update(
                $credentialId,
                $this->encryptedSecretFields($credentialId, $type, $password, $privateKey, $privateKeyPassphrase),
            );

            if (! $updated) {
                throw new CredentialException('The SSH credential could not be stored securely.');
            }

            $this->audit->record(
                $userId,
                'ssh_credential.created',
                'ssh_credential',
                $credentialId,
                $ipAddress,
                ['authentication_type' => $type->value],
            );

            if (! $this->database->transCommit()) {
                throw new CredentialException('The SSH credential transaction failed.');
            }

            return $credentialId;
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('The SSH credential could not be created.', previous: $exception);
        }
    }

    public function update(
        int $credentialId,
        int $userId,
        string $name,
        string $username,
        int $port,
        string $authenticationType,
        ?string $password,
        ?string $privateKey,
        ?string $privateKeyPassphrase,
        ?string $ipAddress = null,
    ): void {
        $record   = $this->ownedRecord($credentialId, $userId);
        $name     = $this->validateName($name);
        $username = $this->validateUsername($username);
        $port     = $this->validatePort($port);
        $type     = SshAuthenticationType::fromInput($authenticationType);
        $oldType  = SshAuthenticationType::from((string) $record['auth_type']);

        $password            = $this->preserveSecret($password, $record['password_ciphertext'] ?? null, $oldType === $type && $type === SshAuthenticationType::Password);
        $privateKey          = $this->preserveSecret($privateKey, $record['private_key_ciphertext'] ?? null, $oldType === $type && $type !== SshAuthenticationType::Password);
        $privateKeyPassphrase = $this->preserveSecret(
            $privateKeyPassphrase,
            $record['private_key_passphrase_ciphertext'] ?? null,
            $oldType === $type && $type === SshAuthenticationType::PrivateKeyWithPassphrase,
        );

        $this->validateSecretCombination($type, $password, $privateKey, $privateKeyPassphrase, true);
        $fields = [
            'name'         => $name,
            'ssh_username' => $username,
            'ssh_port'     => $port,
            'auth_type'    => $type->value,
        ];

        $fields += $this->updatedSecretFields(
            $credentialId,
            $type,
            $password,
            $privateKey,
            $privateKeyPassphrase,
            $record,
        );

        $this->database->transBegin();

        try {
            if (! $this->credentials->update($credentialId, $fields)) {
                throw new CredentialException('The SSH credential could not be updated. Make sure the name is unique.');
            }

            $this->audit->record(
                $userId,
                'ssh_credential.updated',
                'ssh_credential',
                $credentialId,
                $ipAddress,
                ['authentication_type' => $type->value],
            );

            if (! $this->database->transCommit()) {
                throw new CredentialException('The SSH credential transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('The SSH credential could not be updated.', previous: $exception);
        }
    }

    public function delete(int $credentialId, int $userId, ?string $ipAddress = null): void
    {
        $this->ownedRecord($credentialId, $userId);
        $this->database->transBegin();

        try {
            $this->audit->record($userId, 'ssh_credential.deleted', 'ssh_credential', $credentialId, $ipAddress);

            if (! $this->credentials->delete($credentialId) || ! $this->database->transCommit()) {
                throw new CredentialException('The SSH credential could not be deleted.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('The SSH credential could not be deleted.', previous: $exception);
        }
    }

    public function revealForExecution(int $credentialId, int $userId): SshCredentialMaterial
    {
        $record = $this->ownedRecord($credentialId, $userId);
        $type   = SshAuthenticationType::from((string) $record['auth_type']);

        return new SshCredentialMaterial(
            $credentialId,
            (string) $record['ssh_username'],
            (int) $record['ssh_port'],
            $type,
            $this->decryptNullable($record['password_ciphertext'] ?? null, $this->context($credentialId, 'password')),
            $this->decryptNullable($record['private_key_ciphertext'] ?? null, $this->context($credentialId, 'private_key')),
            $this->decryptNullable(
                $record['private_key_passphrase_ciphertext'] ?? null,
                $this->context($credentialId, 'private_key_passphrase'),
            ),
        );
    }

    /** @return array<string, mixed> */
    private function ownedRecord(int $credentialId, int $userId): array
    {
        $record = $this->credentials
            ->where('id', $credentialId)
            ->where('user_id', $userId)
            ->first();

        if (! is_array($record)) {
            throw new CredentialNotFoundException();
        }

        return $record;
    }

    /** @return array<string, mixed> */
    private function safeRecord(array $record): array
    {
        $type = SshAuthenticationType::from((string) $record['auth_type']);

        return [
            'id'                  => (int) $record['id'],
            'name'                => (string) $record['name'],
            'ssh_username'        => (string) $record['ssh_username'],
            'ssh_port'            => (int) $record['ssh_port'],
            'auth_type'           => $type->value,
            'auth_type_label'     => $type->label(),
            'secret_masked'       => '************',
            'created_at'          => (string) $record['created_at'],
            'updated_at'          => (string) $record['updated_at'],
        ];
    }

    private function validateName(string $name): string
    {
        $name = trim($name);

        if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 120) {
            throw new CredentialException('The credential name must contain between 2 and 120 characters.');
        }

        return $name;
    }

    private function validateUsername(string $username): string
    {
        $username = trim($username);

        if (! preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $username)) {
            throw new CredentialException('The SSH username contains invalid characters.');
        }

        return $username;
    }

    private function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65_535) {
            throw new CredentialException('The SSH port must be between 1 and 65535.');
        }

        return $port;
    }

    private function validateSecretCombination(
        SshAuthenticationType $type,
        ?string $password,
        ?string $privateKey,
        ?string $privateKeyPassphrase,
        bool $mayBePreserved,
    ): void {
        $hasPassword   = $this->hasSecret($password, $mayBePreserved);
        $hasPrivateKey = $this->hasSecret($privateKey, $mayBePreserved);
        $hasPassphrase = $this->hasSecret($privateKeyPassphrase, $mayBePreserved);

        if ($type === SshAuthenticationType::Password && (! $hasPassword || $hasPrivateKey || $hasPassphrase)) {
            throw new CredentialException('Password authentication requires only an SSH password.');
        }

        if ($type === SshAuthenticationType::PrivateKey && ($hasPassword || ! $hasPrivateKey || $hasPassphrase)) {
            throw new CredentialException('Private-key authentication requires a private key without a passphrase.');
        }

        if ($type === SshAuthenticationType::PrivateKeyWithPassphrase && ($hasPassword || ! $hasPrivateKey || ! $hasPassphrase)) {
            throw new CredentialException('Private key + passphrase requires both a key and a passphrase.');
        }

        if ($hasPassword && strlen((string) $password) > 4096) {
            throw new CredentialException('The SSH password is too long.');
        }

        if ($hasPassphrase && strlen((string) $privateKeyPassphrase) > 4096) {
            throw new CredentialException('The SSH passphrase is too long.');
        }

        if ($hasPrivateKey && $privateKey !== null) {
            $this->validatePrivateKey((string) $privateKey);
        }
    }

    private function validatePrivateKey(string $privateKey): void
    {
        if (strlen($privateKey) > 262_144
            || ! preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $privateKey)
            || ! preg_match('/-----END [A-Z0-9 ]*PRIVATE KEY-----/', $privateKey)) {
            throw new CredentialException('The SSH private key has an invalid format.');
        }
    }

    /** @return array<string, string|null> */
    private function encryptedSecretFields(
        int $credentialId,
        SshAuthenticationType $type,
        ?string $password,
        ?string $privateKey,
        ?string $privateKeyPassphrase,
    ): array {
        return [
            'password_ciphertext' => $type === SshAuthenticationType::Password
                ? $this->encryption->encrypt((string) $password, $this->context($credentialId, 'password'))
                : null,
            'private_key_ciphertext' => $type !== SshAuthenticationType::Password
                ? $this->encryption->encrypt((string) $privateKey, $this->context($credentialId, 'private_key'))
                : null,
            'private_key_passphrase_ciphertext' => $type === SshAuthenticationType::PrivateKeyWithPassphrase
                ? $this->encryption->encrypt((string) $privateKeyPassphrase, $this->context($credentialId, 'private_key_passphrase'))
                : null,
        ];
    }

    /** @return array<string, string|null> */
    private function updatedSecretFields(
        int $credentialId,
        SshAuthenticationType $type,
        ?string $password,
        ?string $privateKey,
        ?string $privateKeyPassphrase,
        array $record,
    ): array {
        $fields = $this->encryptedSecretFields(
            $credentialId,
            $type,
            $password === null ? '' : $password,
            $privateKey === null ? '' : $privateKey,
            $privateKeyPassphrase === null ? '' : $privateKeyPassphrase,
        );

        if ($type === SshAuthenticationType::Password && $password === null) {
            $fields['password_ciphertext'] = $record['password_ciphertext'];
        }

        if ($type !== SshAuthenticationType::Password && $privateKey === null) {
            $fields['private_key_ciphertext'] = $record['private_key_ciphertext'];
        }

        if ($type === SshAuthenticationType::PrivateKeyWithPassphrase && $privateKeyPassphrase === null) {
            $fields['private_key_passphrase_ciphertext'] = $record['private_key_passphrase_ciphertext'];
        }

        return $fields;
    }

    private function preserveSecret(?string $newValue, mixed $ciphertext, bool $canPreserve): ?string
    {
        if ($newValue !== null && $newValue !== '') {
            return $newValue;
        }

        return $canPreserve && is_string($ciphertext) && $ciphertext !== '' ? null : '';
    }

    private function hasSecret(?string $value, bool $mayBePreserved): bool
    {
        return $value === null ? $mayBePreserved : $value !== '';
    }

    private function decryptNullable(mixed $ciphertext, string $context): ?string
    {
        return is_string($ciphertext) && $ciphertext !== ''
            ? $this->encryption->decrypt($ciphertext, $context)
            : null;
    }

    private function context(int $credentialId, string $field): string
    {
        return sprintf('ssh_credentials.%d.%s', $credentialId, $field);
    }
}
