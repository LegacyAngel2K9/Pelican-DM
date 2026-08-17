<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PelicanLatestVersionModel;
use App\Models\PelicanReleaseModel;
use App\Models\ReleaseCheckModel;
use App\Releases\GitHubReleaseClientInterface;
use App\Releases\GitHubReleaseResponse;
use App\Releases\ReleaseSelectionService;
use App\Security\SecretRedactionService;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final readonly class ReleaseMonitorService
{
    /** @var array<string,string> */
    private const REPOSITORIES = [
        'panel' => 'pelican/panel',
        'wings' => 'pelican/wings',
    ];

    public function __construct(
        private PelicanReleaseModel $releases,
        private PelicanLatestVersionModel $latest,
        private ReleaseCheckModel $checks,
        private BaseConnection $db,
        private GitHubReleaseClientInterface $client,
        private ReleaseSelectionService $selector,
        private SecretRedactionService $redactor,
    ) {
    }

    /** @return array<string,array{component:string,status:string,latest_tag:?string,checked_at:string,message:string}> */
    public function checkAll(): array
    {
        $results = [];

        // GitHub recommends serial requests to avoid secondary rate limits.
        foreach (array_keys(self::REPOSITORIES) as $component) {
            $results[$component] = $this->checkComponent($component);
        }

        return $results;
    }

    /** @return array{component:string,status:string,latest_tag:?string,checked_at:string,message:string} */
    public function checkComponent(string $component): array
    {
        $repository = self::REPOSITORIES[$component] ?? null;
        if ($repository === null) {
            throw new \InvalidArgumentException('Unknown Pelican component.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $blockedUntil = $this->blockedUntil($component, $now);
        if ($blockedUntil !== null) {
            $etag = $this->latestEtag($component);
            $this->recordCheck($component, 'deferred', null, $etag, null, 0, null, $blockedUntil, 'The GitHub rate limit is active; the check was deferred.', $now);

            return $this->result($component, 'deferred', $now, 'Deferred until ' . $blockedUntil . ' UTC.');
        }

        $etag = $this->latestEtag($component);

        try {
            $response = $this->client->listReleases($repository, $etag);
        } catch (Throwable $exception) {
            $message = $this->safeError($exception->getMessage());
            $this->recordCheck($component, 'failed', null, $etag, null, 0, null, null, $message, $now);

            return $this->result($component, 'failed', $now, $message);
        }

        $resetAt = $this->epochDate($response->rateLimitReset);
        $retryAt = $this->retryDate($response, $now);

        if ($this->isRateLimited($response)) {
            $this->recordCheck($component, 'rate_limited', $response, $response->etag ?? $etag, $resetAt, 0, $retryAt, $retryAt, 'GitHub rate limit reached.', $now);

            return $this->result($component, 'rate_limited', $now, 'The last known version has been retained.');
        }

        if ($response->statusCode === 304) {
            $known = $this->latest->find($component);
            if (! is_array($known)) {
                $message = 'GitHub returned 304, but the local latest release cache is missing.';
                $this->recordCheck($component, 'failed', $response, $response->etag ?? $etag, $resetAt, 0, $retryAt, null, $message, $now);

                return $this->result($component, 'failed', $now, $message);
            }

            $this->latest->update($component, ['checked_at' => $now, 'updated_at' => $now]);
            $this->recordCheck($component, 'not_modified', $response, $response->etag ?? $etag, $resetAt, 0, $retryAt, null, null, $now);

            return $this->result($component, 'not_modified', $now, 'No new published release.');
        }

        if ($response->statusCode !== 200) {
            $message = 'The GitHub API returned HTTP ' . $response->statusCode . '.';
            $this->recordCheck($component, 'failed', $response, $response->etag ?? $etag, $resetAt, 0, $retryAt, null, $message, $now);

            return $this->result($component, 'failed', $now, $message);
        }

        $published = $this->selector->published($response->releases, $component);
        $selected = $this->selector->latest($published);
        if ($selected === null) {
            $message = 'GitHub returned no valid published releases.';
            $this->recordCheck($component, 'failed', $response, $response->etag ?? $etag, $resetAt, 0, $retryAt, null, $message, $now);

            return $this->result($component, 'failed', $now, $message);
        }

        try {
            $this->persistPublished($component, $published, $selected['github_release_id'], $response, $resetAt, $retryAt, $now);
        } catch (Throwable $exception) {
            $message = $this->safeError('Release data could not be saved. ' . $exception->getMessage());
            $this->recordCheck($component, 'failed', $response, $response->etag ?? $etag, $resetAt, 0, $retryAt, null, $message, $now);

            return $this->result($component, 'failed', $now, $message);
        }

        return $this->result($component, 'updated', $now, 'The latest published release is ' . $selected['tag'] . '.');
    }

    /** @return array<string,array<string,mixed>|null> */
    public function latestByComponent(): array
    {
        $rows = $this->db->table('pelican_latest_versions latest')
            ->select('latest.component, latest.release_id, latest.version, latest.tag, latest.checked_at, release.name, release.html_url, release.is_prerelease, release.published_at')
            ->join('pelican_releases release', 'release.id = latest.release_id')
            ->get()
            ->getResultArray();
        $result = ['panel' => null, 'wings' => null];

        foreach ($rows as $row) {
            $component = (string) ($row['component'] ?? '');
            if (! array_key_exists($component, $result)) {
                continue;
            }
            $row['release_id'] = (int) $row['release_id'];
            $row['is_prerelease'] = (bool) $row['is_prerelease'];
            $result[$component] = $row;
        }

        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function recentChecks(int $limit = 30): array
    {
        $rows = $this->checks->orderBy('checked_at', 'DESC')->orderBy('id', 'DESC')->findAll(max(1, min(100, $limit)));

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['http_status'] = $row['http_status'] === null ? null : (int) $row['http_status'];
            $row['rate_limit_remaining'] = $row['rate_limit_remaining'] === null ? null : (int) $row['rate_limit_remaining'];
            $row['error_message'] = $row['error_message'] === null ? null : $this->safeError((string) $row['error_message']);
            unset($row['etag']);
        }
        unset($row);

        return $rows;
    }

    /** @param list<array<string,mixed>> $published */
    private function persistPublished(string $component, array $published, int $selectedGithubId, GitHubReleaseResponse $response, ?string $resetAt, ?string $retryAt, string $now): void
    {
        $this->db->transBegin();

        try {
            $selectedId = null;

            foreach ($published as $release) {
                $existing = $this->releases
                    ->where('component', $component)
                    ->where('github_release_id', $release['github_release_id'])
                    ->first();
                $data = ['component' => $component] + $release;

                if (is_array($existing)) {
                    $releaseId = (int) $existing['id'];
                    unset($data['component']);
                    $this->releases->update($releaseId, $data);
                } else {
                    $data['discovered_at'] = $now;
                    $inserted = $this->releases->insert($data, true);
                    if ($inserted === false) {
                        throw new \RuntimeException('The release record could not be created.');
                    }
                    $releaseId = (int) $inserted;
                }

                if ((int) $release['github_release_id'] === $selectedGithubId) {
                    $selectedId = $releaseId;
                }
            }

            if ($selectedId === null) {
                throw new \RuntimeException('The selected release was not persisted.');
            }

            $selected = $this->releases->find($selectedId);
            if (! is_array($selected)) {
                throw new \RuntimeException('The selected release could not be read back.');
            }

            $latestData = [
                'release_id' => $selectedId,
                'version'    => (string) $selected['version'],
                'tag'        => (string) $selected['tag'],
                'checked_at' => $now,
                'updated_at' => $now,
            ];

            if (is_array($this->latest->find($component))) {
                $this->latest->update($component, $latestData);
            } else {
                $this->latest->insert(['component' => $component] + $latestData);
            }

            $this->recordCheck($component, 'success', $response, $response->etag, $resetAt, count($published), $retryAt, null, null, $now);

            if (! $this->db->transCommit()) {
                throw new \RuntimeException('The release transaction could not complete.');
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function latestEtag(string $component): ?string
    {
        $row = $this->db->table('release_checks')
            ->select('etag')
            ->where('component', $component)
            ->where('etag IS NOT NULL', null, false)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return is_array($row) && is_string($row['etag']) && $row['etag'] !== '' ? $row['etag'] : null;
    }

    private function blockedUntil(string $component, string $now): ?string
    {
        $row = $this->checks->where('component', $component)->orderBy('id', 'DESC')->first();
        if (! is_array($row)) {
            return null;
        }

        $until = $row['retry_after_at'] ?? null;

        return is_string($until) && $until > $now ? $until : null;
    }

    private function isRateLimited(GitHubReleaseResponse $response): bool
    {
        return $response->statusCode === 429
            || ($response->statusCode === 403 && ($response->rateLimitRemaining === 0 || $response->retryAfterSeconds !== null));
    }

    private function epochDate(?int $epoch): ?string
    {
        return $epoch !== null && $epoch > 0 ? gmdate('Y-m-d H:i:s', $epoch) : null;
    }

    private function retryDate(GitHubReleaseResponse $response, string $now): ?string
    {
        $timestamps = [];
        if ($response->rateLimitRemaining === 0 && $response->rateLimitReset !== null) {
            $timestamps[] = $response->rateLimitReset;
        }
        if ($response->retryAfterSeconds !== null) {
            $timestamps[] = strtotime($now . ' UTC') + max(1, $response->retryAfterSeconds);
        }

        return $timestamps === [] ? null : gmdate('Y-m-d H:i:s', max($timestamps));
    }

    private function recordCheck(string $component, string $status, ?GitHubReleaseResponse $response, ?string $etag, ?string $resetAt, int $releaseCount, ?string $retryAt, ?string $blockedUntil, ?string $error, string $now): void
    {
        $retryAt = $blockedUntil ?? $retryAt;
        $inserted = $this->checks->insert([
            'component'            => $component,
            'status'               => $status,
            'http_status'          => $response?->statusCode,
            'etag'                 => $etag,
            'rate_limit_limit'     => $response?->rateLimit,
            'rate_limit_remaining' => $response?->rateLimitRemaining,
            'rate_limit_reset_at'  => $resetAt,
            'retry_after_at'       => $retryAt,
            'release_count'        => $releaseCount,
            'error_message'        => $error === null ? null : $this->safeError($error),
            'checked_at'           => $now,
            'created_at'           => $now,
        ], true);

        if ($inserted === false) {
            throw new \RuntimeException('The release check could not be saved.');
        }
    }

    /** @return array{component:string,status:string,latest_tag:?string,checked_at:string,message:string} */
    private function result(string $component, string $status, string $checkedAt, string $message): array
    {
        $latest = $this->latest->find($component);

        return [
            'component'  => $component,
            'status'     => $status,
            'latest_tag' => is_array($latest) ? (string) $latest['tag'] : null,
            'checked_at' => $checkedAt,
            'message'    => $this->safeError($message),
        ];
    }

    private function safeError(string $message): string
    {
        return mb_substr($this->redactor->redact($message), 0, 4000, 'UTF-8');
    }
}
