<?php

declare(strict_types=1);

namespace App\Provisioning\Wings;

interface WingsOperatingSystemDriverInterface
{
    public function id(): string;

    public function supports(string $distribution, string $version): bool;

    public function dockerInstallationScript(): string;

    public function certificatePackageScript(bool $includeCloudflareDns = false): string;
}
