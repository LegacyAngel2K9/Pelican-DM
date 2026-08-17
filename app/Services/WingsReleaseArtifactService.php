<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\NonRetryableJobException;
use App\Entities\WingsReleaseArtifact;
use CodeIgniter\Database\BaseConnection;
use JsonException;

final readonly class WingsReleaseArtifactService
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function latest(string $architecture): WingsReleaseArtifact
    {
        $assetArchitecture = match (strtolower(trim($architecture))) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => throw new NonRetryableJobException('This installation workflow only supports Wings on x86_64/amd64 and arm64.'),
        };
        $row = $this->database->table('pelican_latest_versions latest')
            ->select('latest.release_id, latest.tag, latest.version, release.raw_metadata')
            ->join('pelican_releases release', 'release.id = latest.release_id')
            ->where('latest.component', 'wings')
            ->get()
            ->getRowArray();
        if (! is_array($row)) {
            throw new NonRetryableJobException('No verified Wings release is available. Run pelican:check-releases first.');
        }

        try {
            $metadata = json_decode((string) $row['raw_metadata'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NonRetryableJobException('The stored Wings release has invalid metadata.');
        }

        $assetName = 'wings_linux_' . $assetArchitecture;
        foreach (is_array($metadata['assets'] ?? null) ? $metadata['assets'] : [] as $asset) {
            if (! is_array($asset) || ($asset['name'] ?? null) !== $assetName) {
                continue;
            }
            $url = is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : '';
            $digest = is_string($asset['digest'] ?? null) ? $asset['digest'] : '';
            $tag = (string) $row['tag'];
            $expected = [
                'https://github.com/pelican/wings/releases/download/' . rawurlencode($tag) . '/' . $assetName,
                'https://github.com/pelican-dev/wings/releases/download/' . rawurlencode($tag) . '/' . $assetName,
            ];
            $safeUrl = false;
            foreach ($expected as $allowedUrl) {
                if (hash_equals($allowedUrl, $url)) {
                    $safeUrl = true;
                    break;
                }
            }
            if (! $safeUrl || preg_match('/\Asha256:([a-f0-9]{64})\z/', $digest, $matches) !== 1) {
                throw new NonRetryableJobException('The Wings asset is missing a safe URL or SHA-256 digest.');
            }

            return new WingsReleaseArtifact(
                (int) $row['release_id'],
                $tag,
                (string) $row['version'],
                $assetArchitecture,
                $url,
                $matches[1],
            );
        }

        throw new NonRetryableJobException('The Wings release is missing an asset for ' . $assetArchitecture . '.');
    }
}
