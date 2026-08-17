<?php

declare(strict_types=1);

namespace App\Provisioning\OS;

final class OperatingSystemSupportPolicy
{
    /** @var array<string, list<string>> */
    private const SUPPORTED = [
        'ubuntu'   => ['22.04', '24.04', '26.04'],
        'debian'   => ['11', '12', '13'],
        'almalinux' => ['8', '9', '10'],
        'rocky'    => ['8', '9', '10'],
        'centos'   => ['10'],
    ];

    public function supports(string $distributionId, string $versionId): bool
    {
        $distributionId = strtolower(trim($distributionId));
        $versionId       = trim($versionId);

        if (! isset(self::SUPPORTED[$distributionId])) {
            return false;
        }

        return in_array($versionId, self::SUPPORTED[$distributionId], true)
            || in_array(strtok($versionId, '.') ?: $versionId, self::SUPPORTED[$distributionId], true);
    }

    /** @return array<string, list<string>> */
    public function supportedMatrix(): array
    {
        return self::SUPPORTED;
    }
}
