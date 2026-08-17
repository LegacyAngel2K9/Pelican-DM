<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\ServerException;
use App\Entities\ServerNotFoundException;
use App\Models\ServerIpAddressModel;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final readonly class ServerIpAddressService
{
    public function __construct(
        private ServerIpAddressModel $addresses,
        private BaseConnection $database,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function listActiveForUser(int $serverId, int $userId): array
    {
        $this->assertOwnedServer($serverId, $userId);
        $rows = $this->addresses
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->where('is_active', 1)
            ->orderBy('family', 'ASC')
            ->orderBy('is_public', 'DESC')
            ->orderBy('interface_name', 'ASC')
            ->orderBy('address', 'ASC')
            ->findAll();

        return array_values(array_map(
            static fn (array $row): array => [
                'id'             => (int) $row['id'],
                'family'         => (string) $row['family'],
                'address'        => (string) $row['address'],
                'prefix_length'  => $row['prefix_length'] === null ? null : (int) $row['prefix_length'],
                'interface_name' => (string) $row['interface_name'],
                'scope'          => (string) $row['scope'],
                'is_public'      => (bool) $row['is_public'],
                'first_seen_at'  => (string) $row['first_seen_at'],
                'last_seen_at'   => (string) $row['last_seen_at'],
            ],
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @param list<array{family:string,address:string,prefix_length:int|null,interface_name:string,scope:string,is_public:bool}> $detected
     */
    public function synchronize(int $serverId, int $userId, array $detected, string $observedAt): void
    {
        $this->assertOwnedServer($serverId, $userId);
        $deduplicated = [];

        foreach ($detected as $address) {
            $family = (string) ($address['family'] ?? '');
            $value  = $this->normalizeAddress((string) ($address['address'] ?? ''), $family);
            $interface = mb_substr(trim((string) ($address['interface_name'] ?? '')), 0, 64, 'UTF-8');
            $prefix = $address['prefix_length'] ?? null;

            if (! is_int($prefix) || $prefix < 0 || ($family === 'ipv4' && $prefix > 32) || ($family === 'ipv6' && $prefix > 128)) {
                $prefix = null;
            }

            $key = $family . '|' . $value . '|' . $interface;
            $deduplicated[$key] = [
                'family'         => $family,
                'address'        => $value,
                'prefix_length'  => $prefix,
                'interface_name' => $interface,
                'scope'          => mb_substr(trim((string) ($address['scope'] ?? 'unknown')), 0, 24, 'UTF-8') ?: 'unknown',
                'is_public'      => ! empty($address['is_public']) ? 1 : 0,
            ];
        }

        $this->database->transBegin();

        try {
            $existingRows = $this->addresses->where('server_id', $serverId)->findAll();
            $existing = [];

            foreach ($existingRows as $row) {
                if (is_array($row)) {
                    $existing[(string) $row['family'] . '|' . (string) $row['address'] . '|' . (string) $row['interface_name']] = $row;
                }
            }

            foreach ($deduplicated as $key => $address) {
                if (isset($existing[$key])) {
                    if (! $this->addresses->update((int) $existing[$key]['id'], $address + [
                        'is_active'    => 1,
                        'last_seen_at' => $observedAt,
                        'removed_at'   => null,
                    ])) {
                        throw new ServerException('The detected IP address could not be updated.');
                    }

                    continue;
                }

                if ($this->addresses->insert($address + [
                    'server_id'     => $serverId,
                    'user_id'       => $userId,
                    'is_active'     => 1,
                    'first_seen_at' => $observedAt,
                    'last_seen_at'  => $observedAt,
                ], true) === false) {
                    throw new ServerException('The detected IP address could not be saved.');
                }
            }

            foreach ($existing as $key => $row) {
                if (! isset($deduplicated[$key]) && (int) $row['is_active'] === 1) {
                    if (! $this->addresses->update((int) $row['id'], [
                        'is_active'  => 0,
                        'removed_at' => $observedAt,
                    ])) {
                        throw new ServerException('The obsolete IP address could not be marked inactive.');
                    }
                }
            }

            if (! $this->database->transCommit()) {
                throw new ServerException('IP address synchronization failed.');
            }
        } catch (Throwable $exception) {
            $this->database->transRollback();

            if ($exception instanceof ServerException) {
                throw $exception;
            }

            throw new ServerException('IP address synchronization failed.', previous: $exception);
        }
    }

    private function assertOwnedServer(int $serverId, int $userId): void
    {
        $row = $this->database->table('servers')
            ->select('id')
            ->where('id', $serverId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        if (! is_array($row)) {
            throw new ServerNotFoundException();
        }
    }

    private function normalizeAddress(string $address, string $family): string
    {
        $expectedFlag = match ($family) {
            'ipv4' => FILTER_FLAG_IPV4,
            'ipv6' => FILTER_FLAG_IPV6,
            default => throw new ServerException('Invalid IP family from preflight.'),
        };

        if (filter_var($address, FILTER_VALIDATE_IP, $expectedFlag) === false) {
            throw new ServerException('Invalid IP address from preflight.');
        }

        $binary = inet_pton($address);
        $normalized = $binary === false ? false : inet_ntop($binary);

        if (! is_string($normalized)) {
            throw new ServerException('The IP address could not be normalized.');
        }

        return strtolower($normalized);
    }
}
