<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

final class AlmaLinuxPanelDriver extends AbstractRpmPanelDriver
{
    protected function distribution(): string { return 'almalinux'; }
    protected function supportedVersions(): array { return ['8', '9', '10']; }
}
