<?php

declare(strict_types=1);

namespace App\Services;

final class PelicanVersionComparator
{
    private const PATTERN = '/\A\d+(?:\.\d+)+(?:[-+][0-9A-Za-z.-]+)?\z/';

    public function normalize(?string $version): ?string
    {
        if ($version === null) {
            return null;
        }
        $version = preg_replace('/\Av(?=\d)/i', '', trim($version)) ?? '';

        return $version !== '' && strlen($version) <= 191 && preg_match(self::PATTERN, $version) === 1
            ? $version
            : null;
    }

    public function compare(?string $installed, ?string $latest): ?int
    {
        $installed = $this->normalize($installed);
        $latest = $this->normalize($latest);

        return $installed === null || $latest === null ? null : version_compare($installed, $latest);
    }

    public function updateAvailable(?string $installed, ?string $latest): bool
    {
        return $this->compare($installed, $latest) === -1;
    }
}
