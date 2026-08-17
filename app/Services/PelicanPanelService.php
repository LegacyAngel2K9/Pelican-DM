<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\CredentialException;
use App\Entities\CredentialNotFoundException;
use App\Models\PelicanPanelModel;
use App\Security\EncryptionService;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final readonly class PelicanPanelService
{
    public function __construct(
        private PelicanPanelModel $panels,
        private BaseConnection $database,
        private EncryptionService $encryption,
        private AuditService $audit,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        $rows = $this->panels->where('user_id', $userId)->orderBy('name', 'ASC')->findAll();

        return array_values(array_map(
            fn (array $row): array => $this->safeRecord($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /** @return array<string, mixed> */
    public function findForUser(int $panelId, int $userId): array
    {
        return $this->safeRecord($this->ownedRecord($panelId, $userId));
    }

    public function create(
        int $userId,
        string $name,
        string $baseUrl,
        string $applicationApiKey,
        ?string $ipAddress = null,
    ): int {
        $name              = $this->validateName($name);
        $baseUrl           = $this->validateBaseUrl($baseUrl);
        $applicationApiKey = $this->validateApiKey($applicationApiKey);
        $this->database->transBegin();

        try {
            $panelId = $this->panels->insert([
                'user_id'                        => $userId,
                'name'                           => $name,
                'base_url'                       => $baseUrl,
                'application_api_key_ciphertext' => $this->encryption->encrypt($applicationApiKey, 'pelican_panels.pending.application_api_key'),
                'connection_status'              => 'unvalidated',
            ], true);

            if ($panelId === false) {
                throw new CredentialException('Pelican Panel could not be registered. Make sure the name is unique.');
            }

            $panelId = (int) $panelId;

            if (! $this->panels->update($panelId, [
                'application_api_key_ciphertext' => $this->encryption->encrypt($applicationApiKey, $this->context($panelId)),
            ])) {
                throw new CredentialException('The Pelican API key could not be stored securely.');
            }

            $this->audit->record($userId, 'pelican_panel.created', 'pelican_panel', $panelId, $ipAddress);

            if (! $this->database->transCommit()) {
                throw new CredentialException('The Pelican Panel transaction failed.');
            }

            return $panelId;
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('Pelican Panel could not be registered.', previous: $exception);
        }
    }

    public function update(
        int $panelId,
        int $userId,
        string $name,
        string $baseUrl,
        ?string $applicationApiKey,
        ?string $ipAddress = null,
    ): void {
        $record  = $this->ownedRecord($panelId, $userId);
        $baseUrl = $this->validateBaseUrl($baseUrl);
        $fields  = [
            'name'     => $this->validateName($name),
            'base_url' => $baseUrl,
        ];

        $resetValidation = $baseUrl !== (string) $record['base_url'];

        if ($applicationApiKey !== null && $applicationApiKey !== '') {
            $fields['application_api_key_ciphertext'] = $this->encryption->encrypt(
                $this->validateApiKey($applicationApiKey),
                $this->context($panelId),
            );
            $resetValidation = true;
        }

        if ($resetValidation) {
            $fields += [
                'connection_status'      => 'unvalidated',
                'tls_status'             => 'unknown',
                'observed_version'       => null,
                'permissions_json'       => null,
                'matched_server_id'      => null,
                'matched_server_source'  => 'none',
                'last_validated_at'      => null,
                'last_validation_error'  => null,
            ];
        }

        $this->database->transBegin();

        try {
            if (! $this->panels->update($panelId, $fields)) {
                throw new CredentialException('Pelican Panel could not be updated. Make sure the name is unique.');
            }

            if ($resetValidation) {
                $this->database->table('pelican_panel_nodes')->where('pelican_panel_id', $panelId)->delete();
            }

            $this->audit->record($userId, 'pelican_panel.updated', 'pelican_panel', $panelId, $ipAddress, [
                'api_key_replaced' => array_key_exists('application_api_key_ciphertext', $fields),
                'url_changed'      => $baseUrl !== (string) $record['base_url'],
            ]);

            if (! $this->database->transCommit()) {
                throw new CredentialException('The Pelican Panel transaction failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('Pelican Panel could not be updated.', previous: $exception);
        }
    }

    public function delete(int $panelId, int $userId, ?string $ipAddress = null): void
    {
        $this->ownedRecord($panelId, $userId);
        $this->database->transBegin();

        try {
            $this->audit->record($userId, 'pelican_panel.deleted', 'pelican_panel', $panelId, $ipAddress);

            if (! $this->panels->delete($panelId) || ! $this->database->transCommit()) {
                throw new CredentialException('Pelican Panel could not be deleted.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof CredentialException) {
                throw $exception;
            }

            throw new CredentialException('Pelican Panel could not be deleted.', previous: $exception);
        }
    }

    public function revealApiKeyForExecution(int $panelId, int $userId): string
    {
        $record = $this->ownedRecord($panelId, $userId);

        return $this->encryption->decrypt((string) $record['application_api_key_ciphertext'], $this->context($panelId));
    }

    /** @return array<string, mixed> */
    private function ownedRecord(int $panelId, int $userId): array
    {
        $record = $this->panels->where('id', $panelId)->where('user_id', $userId)->first();

        if (! is_array($record)) {
            throw new CredentialNotFoundException();
        }

        return $record;
    }

    /** @return array<string, mixed> */
    private function safeRecord(array $record): array
    {
        $permissions = [
            'nodes_read'        => 'not_tested',
            'nodes_write'       => 'not_tested',
            'allocations_read'  => 'not_tested',
            'allocations_write' => 'not_tested',
        ];
        if (isset($record['permissions_json']) && is_string($record['permissions_json'])) {
            $decoded = json_decode($record['permissions_json'], true);
            if (is_array($decoded)) {
                foreach ($permissions as $key => $default) {
                    if (isset($decoded[$key]) && in_array($decoded[$key], ['granted', 'missing', 'not_tested'], true)) {
                        $permissions[$key] = $decoded[$key];
                    }
                }
            }
        }

        return [
            'id'                    => (int) $record['id'],
            'name'                  => (string) $record['name'],
            'base_url'              => (string) $record['base_url'],
            'api_key_masked'        => '************',
            'connection_status'     => (string) $record['connection_status'],
            'tls_status'            => (string) ($record['tls_status'] ?? 'unknown'),
            'observed_version'      => $record['observed_version'] === null ? null : (string) $record['observed_version'],
            'permissions'           => $permissions,
            'matched_server_id'     => ! isset($record['matched_server_id']) || $record['matched_server_id'] === null ? null : (int) $record['matched_server_id'],
            'matched_server_source' => isset($record['matched_server_source']) ? (string) $record['matched_server_source'] : 'none',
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
            throw new CredentialException('The Panel name must contain between 2 and 120 characters.');
        }

        return $name;
    }

    private function validateBaseUrl(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts   = parse_url($baseUrl);

        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false
            || ! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ! isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65_535))
            || strlen($baseUrl) > 2048) {
            throw new CredentialException('The Panel URL must be a valid HTTPS address without a query or fragment.');
        }

        return $baseUrl;
    }

    private function validateApiKey(string $applicationApiKey): string
    {
        $applicationApiKey = trim($applicationApiKey);

        if (strlen($applicationApiKey) < 20 || strlen($applicationApiKey) > 4096 || preg_match('/\s/', $applicationApiKey)) {
            throw new CredentialException('The Pelican Application API key has an invalid format.');
        }

        return $applicationApiKey;
    }

    private function context(int $panelId): string
    {
        return sprintf('pelican_panels.%d.application_api_key', $panelId);
    }
}
