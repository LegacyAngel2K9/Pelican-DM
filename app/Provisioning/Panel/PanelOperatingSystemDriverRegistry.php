<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

use App\Entities\NonRetryableJobException;

final readonly class PanelOperatingSystemDriverRegistry
{
    /** @var list<PanelOperatingSystemDriverInterface> */
    private array $drivers;

    /** @param list<PanelOperatingSystemDriverInterface>|null $drivers */
    public function __construct(?array $drivers = null)
    {
        $this->drivers = $drivers ?? [
            new UbuntuPanelDriver(),
            new DebianPanelDriver(),
            new AlmaLinuxPanelDriver(),
            new RockyLinuxPanelDriver(),
            new CentOsPanelDriver(),
        ];
    }

    public function for(string $distribution, string $version): PanelOperatingSystemDriverInterface
    {
        foreach ($this->drivers as $driver) {
            if ($driver->supports($distribution, $version)) {
                return $driver;
            }
        }

        throw new NonRetryableJobException(sprintf(
            'Panel installation does not support the detected OS %s %s.',
            trim($distribution),
            trim($version),
        ));
    }
}
