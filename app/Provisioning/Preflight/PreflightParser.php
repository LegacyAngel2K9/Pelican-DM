<?php

declare(strict_types=1);

namespace App\Provisioning\Preflight;

final class PreflightParser
{
    /** @return array<string, string> */
    public function parseOsRelease(string $output): array
    {
        $values = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (! preg_match('/\A([A-Z][A-Z0-9_]*)=(.*)\z/', trim($line), $matches)) {
                continue;
            }

            $value = trim($matches[2]);

            if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
                || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }

            $values[strtolower($matches[1])] = str_replace(['\\"', "\\'"], ['"', "'"], $value);
        }

        return $values;
    }

    /** @return array<string, string> */
    public function splitSections(string $output): array
    {
        $sections = [];
        $current  = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/\APDM_SECTION:([a-z0-9_]+)\z/', trim($line), $matches)) {
                $current = $matches[1];
                $sections[$current] = '';
                continue;
            }

            if ($current !== null) {
                $sections[$current] .= $line . "\n";
            }
        }

        return array_map('trim', $sections);
    }

    /** @return array<string, string> */
    public function parseKeyValues(string $output): array
    {
        $values = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);

            if (preg_match('/\A[a-zA-Z0-9_]+\z/', $key)) {
                $values[$key] = trim($value);
            }
        }

        return $values;
    }

    /** @return array<string, int> */
    public function parseMemory(string $output): array
    {
        $memory = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/\A(MemTotal|MemAvailable|SwapTotal|SwapFree):\s+(\d+)\s+kB\z/', trim($line), $matches)) {
                $memory[$matches[1] . '_bytes'] = (int) $matches[2] * 1024;
            }
        }

        return $memory;
    }

    /** @return list<array<string, int|string>> */
    public function parseDisks(string $output): array
    {
        $disks = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $index => $line) {
            if ($index === 0 && str_starts_with($line, 'Filesystem')) {
                continue;
            }

            $parts = preg_split('/\s+/', trim($line), 7);

            if (! is_array($parts) || count($parts) < 7 || ! ctype_digit($parts[2])) {
                continue;
            }

            $disks[] = [
                'filesystem' => $parts[0],
                'type'       => $parts[1],
                'total_bytes' => (int) $parts[2],
                'used_bytes' => ctype_digit($parts[3]) ? (int) $parts[3] : 0,
                'available_bytes' => ctype_digit($parts[4]) ? (int) $parts[4] : 0,
                'use_percent' => $parts[5],
                'mount_point' => $parts[6],
            ];
        }

        return $disks;
    }

    /**
     * @return list<array{family:string,address:string,prefix_length:int|null,interface_name:string,scope:string,is_public:bool}>
     */
    public function parseNetworkAddresses(string $output, string $family): array
    {
        $flag = match ($family) {
            'ipv4' => FILTER_FLAG_IPV4,
            'ipv6' => FILTER_FLAG_IPV6,
            default => throw new \InvalidArgumentException('IP family must be ipv4 or ipv6.'),
        };
        $addresses = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $interface = '';
            $prefix    = null;
            $scope     = 'unknown';
            $candidate = null;

            if (preg_match('/\A\d+:\s+(\S+)\s+inet6?\s+([0-9a-f:.]+)\/(\d+)/i', $line, $matches)) {
                $interface = mb_substr($matches[1], 0, 64, 'UTF-8');
                $candidate = $matches[2];
                $prefix    = (int) $matches[3];

                if (preg_match('/\bscope\s+(\S+)/i', $line, $scopeMatch)) {
                    $scope = strtolower($scopeMatch[1]);
                }
            } else {
                foreach (preg_split('/\s+/', $line) ?: [] as $token) {
                    $withoutPrefix = explode('/', $token, 2)[0];

                    if (filter_var($withoutPrefix, FILTER_VALIDATE_IP, $flag) !== false) {
                        $candidate = $withoutPrefix;
                        break;
                    }
                }
            }

            if ($candidate === null || filter_var($candidate, FILTER_VALIDATE_IP, $flag) === false) {
                continue;
            }

            $binary = inet_pton($candidate);
            $normalized = $binary === false ? false : inet_ntop($binary);

            if (! is_string($normalized)) {
                continue;
            }

            $normalized = strtolower($normalized);
            $key = $family . '|' . $normalized . '|' . $interface;
            $addresses[$key] = [
                'family'         => $family,
                'address'        => $normalized,
                'prefix_length'  => $prefix,
                'interface_name' => $interface,
                'scope'          => $scope,
                'is_public'      => filter_var(
                    $normalized,
                    FILTER_VALIDATE_IP,
                    $flag | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
                ) !== false,
            ];
        }

        return array_values($addresses);
    }

    /** @return list<string> */
    public function nonEmptyLines(string $output, int $limit = 500): array
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $output) ?: []),
            static fn (string $line): bool => $line !== '',
        ));

        return array_slice($lines, 0, $limit);
    }
}
