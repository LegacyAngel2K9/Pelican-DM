<?php

declare(strict_types=1);

namespace App\Entities;

final readonly class PanelReleaseArtifact
{
    public function __construct(
        public int $releaseId,
        public string $tag,
        public string $version,
        public string $downloadUrl,
        public string $sha256,
    ) {
    }
}
