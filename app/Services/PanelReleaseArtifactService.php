<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\NonRetryableJobException;
use App\Entities\PanelReleaseArtifact;
use CodeIgniter\Database\BaseConnection;
use JsonException;

final readonly class PanelReleaseArtifactService
{
    public function __construct(private BaseConnection $db)
    {
    }

    public function latest(): PanelReleaseArtifact
    {
        $row = $this->db->table('pelican_latest_versions latest')
            ->select('latest.release_id, latest.tag, latest.version, release.raw_metadata')
            ->join('pelican_releases release', 'release.id = latest.release_id')
            ->where('latest.component', 'panel')
            ->get()
            ->getRowArray();

        if (! is_array($row)) {
            throw new NonRetryableJobException('No verified Panel release is available. Run pelican:check-releases first.');
        }

        try {
            $metadata = json_decode((string) $row['raw_metadata'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NonRetryableJobException('The stored Panel release has invalid metadata.');
        }

        if (! is_array($metadata) || ! is_array($metadata['assets'] ?? null)) {
            throw new NonRetryableJobException('The Panel release is missing verifiable assets.');
        }

        foreach ($metadata['assets'] as $asset) {
            if (! is_array($asset) || ($asset['name'] ?? null) !== 'panel.tar.gz') {
                continue;
            }

            $url = is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : '';
            $digest = is_string($asset['digest'] ?? null) ? $asset['digest'] : '';
            $tag = (string) $row['tag'];
            $expectedPrefixes = [
                'https://github.com/pelican/panel/releases/download/' . rawurlencode($tag) . '/',
                'https://github.com/pelican-dev/panel/releases/download/' . rawurlencode($tag) . '/',
            ];
            $safeUrl = false;
            foreach ($expectedPrefixes as $expectedPrefix) {
                if (str_starts_with($url, $expectedPrefix)) {
                    $safeUrl = true;
                    break;
                }
            }

            if (! $safeUrl || preg_match('/^sha256:([a-f0-9]{64})$/', $digest, $matches) !== 1) {
                throw new NonRetryableJobException('The Panel asset is missing a safe URL or SHA-256 digest.');
            }

            return new PanelReleaseArtifact((int) $row['release_id'], $tag, (string) $row['version'], $url, $matches[1]);
        }

        throw new NonRetryableJobException('The Panel release is missing panel.tar.gz.');
    }
}
