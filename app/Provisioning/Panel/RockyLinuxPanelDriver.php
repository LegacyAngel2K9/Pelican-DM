<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

final class RockyLinuxPanelDriver extends AbstractRpmPanelDriver
{
    protected function distribution(): string { return 'rocky'; }
    protected function supportedVersions(): array { return ['8', '9', '10']; }
}
