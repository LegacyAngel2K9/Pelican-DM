<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\CredentialException;
use App\Entities\CredentialNotFoundException;
use App\Models\CloudflareAccountModel;
use App\Security\EncryptionService;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final readonly class CloudflareAccountService
{
    public function __construct(
        private CloudflareAccountModel $accounts,
        private BaseConnection $database,
        private EncryptionService $encryption,
        private AuditService $audit,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        $rows = $this->accounts->where('user_id', $userId)->orderBy('name', 'ASC')->findAll();

        return array_values(array_map(
            fn (array $row): array => $this->safeRecord($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /** @return array<string, mixed> */
    public function findForUser(int $accountId, int $userId): array
    {
        return $this->safeRecord($this->ownedRecord($accountId, $userId));
    }

    public function create(
        int $userId,
        string $name,
        string $apiToken,
        ?string $ipAddress = null,
        ?string $accountIdentifier = null,
    ): int
    {
        $name     = $this->validateName($name);
        $apiToken = $this->validateToken($apiToken);
        $accountIdentifier = $this->validateAccountIdentifier($accountIdentifier);
        $this->database->transBegin();

        try {
            $accountId = $this->accounts->insert([
                'user_id'             => $userId,
                'name'                => $name,
                'account_identifier'  => $accountIdentifier,
                'api_token_ciphertext' => $this->encryption->encrypt($apiToken, 'cloudflare_accounts.pending.api_token'),
                'connection_status'   => 'unvalidated',
            ], true);

            if ($accountId === false) {
                throw new CredentialException('The Cloudflare account could not be created. Make sure the name is unique.');
            }

            $accountId = (int) $accountId;

            if (! $this->accounts->update($accountId, [
                'api_token_ciphertext' => $this->encryption->encrypt($apiToken, $this->context($accountId)),
            ])) {
                throw new CredentialException('The Cloudflare token could not be stored securely.');
            }

            $this->audit->record($userId, 'cloudflare_account.created', 'cloudflare_account', $accountId, $ipAddress);

            if (! $this->database->transCommit()) {
                throw new CredentialException('The Cloudflare transaction failed.');
            }

            return $accountId;
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('The Cloudflare account could not be created.', previous: $exception);
        }
    }

    public function update(
        int $accountId,
        int $userId,
        string $name,
        ?string $apiToken,
        ?string $ipAddress = null,
        ?string $accountIdentifier = null,
    ): void {
        $existing = $this->ownedRecord($accountId, $userId);
        $accountIdentifier = $this->validateAccountIdentifier($accountIdentifier);
        $tokenReplaced = $apiToken !== null && $apiToken !== '';
        $scopeChanged = ($existing['account_identifier'] ?? null) !== $accountIdentifier;
        $fields = [
            'name'               => $this->validateName($name),
            'account_identifier' => $accountIdentifier,
        ];

        if ($tokenReplaced) {
            $fields['api_token_ciphertext'] = $this->encryption->encrypt($this->validateToken($apiToken), $this->context($accountId));
        }
        if ($tokenReplaced || $scopeChanged) {
            $fields += [
                'token_identifier'     => null,
                'token_status'         => null,
                'token_expires_at'     => null,
                'accessible_zone_count' => 0,
                'dns_write_status'     => 'untested',
                'connection_status'    => 'unvalidated',
                'last_validated_at'    => null,
                'last_validation_error' => null,
            ];
        }

        $this->database->transBegin();

        try {
            if (! $this->accounts->update($accountId, $fields)) {
                throw new CredentialException('The Cloudflare account could not be updated. Make sure the name is unique.');
            }
            if ($tokenReplaced || $scopeChanged) {
                $this->database->table('cloudflare_zones')->where('cloudflare_account_id', $accountId)
                    ->set(['is_active' => 0, 'updated_at' => gmdate('Y-m-d H:i:s')])->update();
            }

            $this->audit->record($userId, 'cloudflare_account.updated', 'cloudflare_account', $accountId, $ipAddress, [
                'token_replaced' => $tokenReplaced,
                'account_scope_changed' => $scopeChanged,
            ]);

            if (! $this->database->transCommit()) {
                throw new CredentialException('The Cloudflare transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('The Cloudflare account could not be updated.', previous: $exception);
        }
    }

    public function delete(int $accountId, int $userId, ?string $ipAddress = null): void
    {
        $this->ownedRecord($accountId, $userId);
        $this->database->transBegin();

        try {
            $this->audit->record($userId, 'cloudflare_account.deleted', 'cloudflare_account', $accountId, $ipAddress);

            if (! $this->accounts->delete($accountId) || ! $this->database->transCommit()) {
                throw new CredentialException('The Cloudflare account could not be deleted.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('The Cloudflare account could not be deleted.', previous: $exception);
        }
    }

    public function revealTokenForExecution(int $accountId, int $userId): string
    {
        $record = $this->ownedRecord($accountId, $userId);

        return $this->encryption->decrypt((string) $record['api_token_ciphertext'], $this->context($accountId));
    }

    /** @return array<string, mixed> */
    private function ownedRecord(int $accountId, int $userId): array
    {
        $record = $this->accounts->where('id', $accountId)->where('user_id', $userId)->first();

        if (! is_array($record)) {
            throw new CredentialNotFoundException();
        }

        return $record;
    }

    /** @return array<string, mixed> */
    private function safeRecord(array $record): array
    {
        return [
            'id'                    => (int) $record['id'],
            'name'                  => (string) $record['name'],
            'account_identifier'    => isset($record['account_identifier']) && $record['account_identifier'] !== null
                ? (string) $record['account_identifier']
                : null,
            'token_masked'          => '************',
            'token_status'          => $record['token_status'] === null ? null : (string) $record['token_status'],
            'token_expires_at'      => $record['token_expires_at'] === null ? null : (string) $record['token_expires_at'],
            'accessible_zone_count' => (int) ($record['accessible_zone_count'] ?? 0),
            'dns_write_status'      => (string) ($record['dns_write_status'] ?? 'untested'),
            'connection_status'     => (string) $record['connection_status'],
            'last_validated_at'     => $record['last_validated_at'] === null ? null : (string) $record['last_validated_at'],
            'last_validation_error' => $record['last_validation_error'] === null ? null : (string) $record['last_validation_error'],
            'created_at'            => (string) $record['created_at'],
            'updated_at'            => (string) $record['updated_at'],
        ];
    }

    private function validateName(string $name): string
    {
        $name = trim($name);

        if (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 120) {
            throw new CredentialException('The account name must contain between 2 and 120 characters.');
        }

        return $name;
    }

    private function validateToken(string $apiToken): string
    {
        $apiToken = trim($apiToken);

        if (strlen($apiToken) < 20 || strlen($apiToken) > 4096 || preg_match('/\s/', $apiToken)) {
            throw new CredentialException('The Cloudflare API token has an invalid format.');
        }

        return $apiToken;
    }

    private function validateAccountIdentifier(?string $accountIdentifier): ?string
    {
        $accountIdentifier = trim((string) $accountIdentifier);

        if ($accountIdentifier === '') {
            return null;
        }

        if (! preg_match('/\A[a-f0-9]{32}\z/i', $accountIdentifier)) {
            throw new CredentialException('The Cloudflare Account ID must be a 32-character identifier.');
        }

        return strtolower($accountIdentifier);
    }

    private function context(int $accountId): string
    {
        return sprintf('cloudflare_accounts.%d.api_token', $accountId);
    }
}
