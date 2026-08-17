<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

final class CentOsPanelDriver extends AbstractRpmPanelDriver
{
    protected function distribution(): string { return 'centos'; }
    protected function supportedVersions(): array { return ['10']; }
}
