<?php

declare(strict_types=1);

namespace App\Services;

use App\Cloudflare\Api\CloudflareApiClientInterface;
use App\Cloudflare\Api\CloudflareApiException;
use App\Entities\CredentialException;
use App\Models\CloudflareAccountModel;
use App\Models\CloudflareZoneModel;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final readonly class CloudflareConnectionService
{
    public function __construct(
        private CloudflareAccountModel $accounts,
        private CloudflareZoneModel $zones,
        private BaseConnection $database,
        private CloudflareAccountService $credentials,
        private CloudflareApiClientInterface $api,
        private SecretRedactionService $redactor,
        private AuditService $audit,
    ) {
    }

    /** @return array{zone_count:int,dns_write_status:string} */
    public function validateForUser(int $accountId, int $userId, ?string $ipAddress = null): array
    {
        $account = $this->credentials->findForUser($accountId, $userId);
        $token = $this->credentials->revealTokenForExecution($accountId, $userId);
        $transactionStarted = false;
        $connectionStatusOnFailure = 'failed';
        try {
            $verified = $this->api->verifyToken($token, $account['account_identifier']);
            if ($verified['status'] !== 'active') {
                throw new CredentialException('The Cloudflare API token is ' . $verified['status'] . '.');
            }
            $remoteZones = $this->api->listZones($token, $account['account_identifier']);
            if ($remoteZones === []) {
                throw new CredentialException('The token can be verified but has no visible active zones. Zone Read is missing or the Account ID selects the wrong account.');
            }
            foreach ($remoteZones as &$zone) {
                // A write probe would have to mutate DNS. Verify safe read access here;
                // Cloudflare/Certbot enforces DNS Edit during an explicitly confirmed operation.
                try {
                    $this->api->listRecords($token, $zone['id'], $zone['name']);
                } catch (CloudflareApiException $exception) {
                    $connectionStatusOnFailure = 'missing_permissions';
                    throw new CredentialException(
                        'The token is active and can list zones, but lacks Zone:DNS:Edit/Read for the zone resources. '
                        . 'Account DNS Settings and DNS View are not the same as Zone DNS. Select Zone → DNS → Edit and the correct zones in the token resource scope.',
                        previous: $exception,
                    );
                }
                $zone['dns_write_status'] = 'unverified';
            }
            unset($zone);
            $writeStatus = 'unverified';
            $now = gmdate('Y-m-d H:i:s');

            $this->database->transBegin();
            $transactionStarted = true;
            $seen = [];
            foreach ($remoteZones as $zone) {
                $seen[] = $zone['id'];
                $fields = [
                    'user_id' => $userId, 'cloudflare_account_id' => $accountId,
                    'zone_identifier' => $zone['id'], 'account_identifier' => $zone['account_id'],
                    'name' => $zone['name'], 'status' => $zone['status'], 'paused' => $zone['paused'] ? 1 : 0,
                    'dns_write_status' => $zone['dns_write_status'], 'is_active' => 1, 'observed_at' => $now,
                ];
                $existing = $this->zones->where('cloudflare_account_id', $accountId)
                    ->where('zone_identifier', $zone['id'])->first();
                $ok = is_array($existing) ? $this->zones->update((int) $existing['id'], $fields) : $this->zones->insert($fields, true);
                if ($ok === false) {
                    throw new CredentialException('The Cloudflare zones could not be saved.');
                }
            }
            $this->zones->where('cloudflare_account_id', $accountId)->whereNotIn('zone_identifier', $seen)
                ->set(['is_active' => 0, 'updated_at' => $now])->update();
            if (! $this->accounts->update($accountId, [
                'token_identifier' => $verified['id'], 'token_status' => $verified['status'],
                'token_expires_at' => $this->normalizeDate($verified['expires_on']),
                'accessible_zone_count' => count($remoteZones), 'dns_write_status' => $writeStatus,
                'connection_status' => 'connected',
                'last_validated_at' => $now, 'last_validation_error' => null,
            ])) {
                throw new CredentialException('The Cloudflare validation could not be saved.');
            }
            $this->audit->record($userId, 'cloudflare_account.validated', 'cloudflare_account', $accountId, $ipAddress, [
                'zone_count' => count($remoteZones), 'dns_write_status' => $writeStatus,
            ]);
            if (! $this->database->transCommit()) {
                throw new CredentialException('The Cloudflare validation transaction failed.');
            }
            $transactionStarted = false;

            return ['zone_count' => count($remoteZones), 'dns_write_status' => $writeStatus];
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->transRollback();
            }
            $message = mb_substr($this->redactor->redact($exception->getMessage()), 0, 2_000, 'UTF-8');
            $this->accounts->update($accountId, [
                'connection_status' => $connectionStatusOnFailure, 'last_validated_at' => gmdate('Y-m-d H:i:s'),
                'last_validation_error' => $message,
            ]);
            if ($exception instanceof CredentialException) {
                throw $exception;
            }
            throw new CredentialException('Cloudflare validation failed: ' . $message, previous: $exception);
        }
    }

    /** @return list<array<string,mixed>> */
    public function zonesForUser(int $accountId, int $userId): array
    {
        $this->credentials->findForUser($accountId, $userId);
        $rows = $this->zones->where('cloudflare_account_id', $accountId)->where('user_id', $userId)
            ->where('is_active', 1)->orderBy('name', 'ASC')->findAll();
        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'status' => (string) $row['status'],
            'dns_write_status' => (string) $row['dns_write_status'], 'observed_at' => (string) $row['observed_at'],
        ], array_filter($rows, 'is_array')));
    }

    private function normalizeDate(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            throw new CredentialException('The Cloudflare token expiration date is invalid.');
        }
    }
}
