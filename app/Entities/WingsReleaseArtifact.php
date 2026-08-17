<?php

declare(strict_types=1);

namespace App\Entities;

final readonly class WingsReleaseArtifact
{
    public function __construct(
        public int $releaseId,
        public string $tag,
        public string $version,
        public string $architecture,
        public string $downloadUrl,
        public string $sha256,
    ) {
    }
}
