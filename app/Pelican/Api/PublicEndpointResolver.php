<?php

declare(strict_types=1);

namespace App\Pelican\Api;

use RuntimeException;

final class PublicEndpointResolver
{
    /** @return list<string> */
    public function resolve(string $host): array
    {
        $host = strtolower(rtrim($host, '.'));

        if ($host === '' || $host === 'localhost') {
            throw new RuntimeException('The Panel address cannot point to localhost or an empty host name.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            $addresses = [];
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    $address = $record['ip'] ?? $record['ipv6'] ?? null;
                    if (is_string($address)) {
                        $addresses[] = $address;
                    }
                }
            }

            $ipv4 = @gethostbynamel($host);
            if (is_array($ipv4)) {
                $addresses = [...$addresses, ...$ipv4];
            }
        }

        $addresses = array_values(array_unique(array_filter(
            $addresses,
            static fn (string $address): bool => filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) !== false,
        )));

        if ($addresses === []) {
            throw new RuntimeException('The Panel address did not resolve to a public IPv4 or IPv6 address.');
        }

        usort($addresses, static fn (string $left, string $right): int => (int) str_contains($left, ':') <=> (int) str_contains($right, ':'));

        return $addresses;
    }
}
