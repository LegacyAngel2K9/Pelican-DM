<?php

declare(strict_types=1);

namespace App\Provisioning\Wings;

use App\Entities\NonRetryableJobException;

final readonly class WingsOperatingSystemDriverRegistry
{
    /** @param list<WingsOperatingSystemDriverInterface> $drivers */
    public function __construct(private array $drivers)
    {
    }

    public static function defaults(): self
    {
        return new self([
            new AptWingsDriver('ubuntu', ['22.04', '24.04', '26.04']),
            new AptWingsDriver('debian', ['11', '12', '13']),
            new RpmWingsDriver(),
        ]);
    }

    public function for(string $distribution, string $version): WingsOperatingSystemDriverInterface
    {
        foreach ($this->drivers as $driver) {
            if ($driver->supports($distribution, $version)) {
                return $driver;
            }
        }

        throw new NonRetryableJobException('No Wings driver supports this operating system and version.');
    }
}
