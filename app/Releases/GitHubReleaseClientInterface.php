<?php

declare(strict_types=1);

namespace App\Releases;

interface GitHubReleaseClientInterface
{
    public function listReleases(string $repository, ?string $etag = null): GitHubReleaseResponse;
}
