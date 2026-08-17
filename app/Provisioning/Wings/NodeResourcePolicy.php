<?php

declare(strict_types=1);

namespace App\Provisioning\Wings;

use App\Entities\ServerException;

final class NodeResourcePolicy
{
    private const BYTES_PER_MIB = 1_048_576;

    /** @param array<string, mixed> $preflight */
    public function calculate(array $preflight): NodeResourcePlan
    {
        $memoryBytes = filter_var(
            $preflight['resources']['memory']['MemTotal_bytes'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => self::BYTES_PER_MIB]],
        );
        if ($memoryBytes === false) {
            throw new ServerException('Preflight does not contain valid total RAM. Run a new read-only preflight.');
        }

        $disk = $this->filesystemForPath(
            is_array($preflight['storage']['disks'] ?? null) ? $preflight['storage']['disks'] : [],
            NodeResourcePlan::VOLUMES_PATH,
        );
        $diskBytes = filter_var($disk['total_bytes'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => self::BYTES_PER_MIB],
        ]);
        if ($diskBytes === false) {
            throw new ServerException('Preflight is missing the total capacity of the Pelican volumes filesystem.');
        }

        $memoryMiB = intdiv((int) $memoryBytes, self::BYTES_PER_MIB);
        $diskMiB = intdiv((int) $diskBytes, self::BYTES_PER_MIB);
        $memoryLimitMiB = intdiv($memoryMiB * NodeResourcePlan::ALLOCATION_PERCENT, 100);
        $diskLimitMiB = intdiv($diskMiB * NodeResourcePlan::ALLOCATION_PERCENT, 100);

        if ($memoryLimitMiB < 1 || $diskLimitMiB < 1) {
            throw new ServerException('The server resources are too small to create a Pelican node.');
        }

        return new NodeResourcePlan(
            (string) ($preflight['run_id'] ?? ''),
            (string) ($preflight['observed_at'] ?? ''),
            (int) $memoryBytes,
            $memoryMiB,
            $memoryLimitMiB,
            $memoryMiB - $memoryLimitMiB,
            (int) $diskBytes,
            $diskMiB,
            $diskLimitMiB,
            $diskMiB - $diskLimitMiB,
            (string) ($disk['filesystem'] ?? 'unknown'),
            (string) ($disk['mount_point'] ?? ''),
        );
    }

    /**
     * @param list<mixed> $disks
     * @return array<string, mixed>
     */
    private function filesystemForPath(array $disks, string $path): array
    {
        $matches = [];
        foreach ($disks as $disk) {
            if (! is_array($disk)) {
                continue;
            }

            $mountPoint = rtrim((string) ($disk['mount_point'] ?? ''), '/');
            $mountPoint = $mountPoint === '' ? '/' : $mountPoint;
            $containsPath = $mountPoint === '/'
                || $path === $mountPoint
                || str_starts_with($path, $mountPoint . '/');

            if ($containsPath) {
                $matches[] = $disk + ['_mount_length' => strlen($mountPoint)];
            }
        }

        if ($matches === []) {
            throw new ServerException('Could not find the filesystem containing ' . $path . '. Run a new preflight.');
        }

        usort($matches, static fn (array $left, array $right): int => (int) $right['_mount_length'] <=> (int) $left['_mount_length']);

        return $matches[0];
    }
}
