<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

interface PanelOperatingSystemDriverInterface
{
    public function id(): string;

    public function supports(string $distribution, string $version): bool;

    public function webUser(): string;

    public function phpFpmSocket(): string;

    public function nginxConfigurationPath(): string;

    public function packageInstallationScript(): string;

    public function certificatePackageInstallationScript(bool $includeCloudflareDns = false): string;

    public function nginxActivationScript(): string;
}
