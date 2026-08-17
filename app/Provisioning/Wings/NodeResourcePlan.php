<?php

declare(strict_types=1);

namespace App\Provisioning\Wings;

final readonly class NodeResourcePlan
{
    public const VOLUMES_PATH = '/var/lib/pelican/volumes';
    public const ALLOCATION_PERCENT = 95;

    public function __construct(
        public string $preflightRunId,
        public string $observedAt,
        public int $memoryTotalBytes,
        public int $memoryTotalMiB,
        public int $memoryLimitMiB,
        public int $memoryReservedMiB,
        public int $diskTotalBytes,
        public int $diskTotalMiB,
        public int $diskLimitMiB,
        public int $diskReservedMiB,
        public string $diskFilesystem,
        public string $diskMountPoint,
    ) {
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'preflight_run_id' => $this->preflightRunId,
            'observed_at' => $this->observedAt,
            'volumes_path' => self::VOLUMES_PATH,
            'allocation_percent' => self::ALLOCATION_PERCENT,
            'memory_total_bytes' => $this->memoryTotalBytes,
            'memory_total_mib' => $this->memoryTotalMiB,
            'memory_limit_mib' => $this->memoryLimitMiB,
            'memory_reserved_mib' => $this->memoryReservedMiB,
            'memory_overallocate' => 0,
            'disk_total_bytes' => $this->diskTotalBytes,
            'disk_total_mib' => $this->diskTotalMiB,
            'disk_limit_mib' => $this->diskLimitMiB,
            'disk_reserved_mib' => $this->diskReservedMiB,
            'disk_overallocate' => 0,
            'disk_filesystem' => $this->diskFilesystem,
            'disk_mount_point' => $this->diskMountPoint,
            'cpu_limit' => 0,
        ];
    }
}
