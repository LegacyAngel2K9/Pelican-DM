<?php

declare(strict_types=1);

namespace App\Releases;

use CodeIgniter\HTTP\CURLRequest;
use JsonException;
use RuntimeException;
use Throwable;

final readonly class GitHubReleaseClient implements GitHubReleaseClientInterface
{
    private const ALLOWED_REPOSITORIES = [
        'pelican/panel',
        'pelican/wings',
        // Retained for previously persisted metadata and GitHub's legacy redirects.
        'pelican-dev/panel',
        'pelican-dev/wings',
    ];
    private const API_ROOT = 'https://api.github.com';
    private const MAX_PAGES = 10;

    public function __construct(private CURLRequest $http, private ?string $apiToken = null)
    {
        if ($apiToken !== null && ($apiToken === '' || preg_match('/[\r\n]/', $apiToken) === 1)) {
            throw new RuntimeException('GitHub API token configuration is invalid.');
        }
    }

    public function listReleases(string $repository, ?string $etag = null): GitHubReleaseResponse
    {
        if (! in_array($repository, self::ALLOWED_REPOSITORIES, true)) {
            throw new RuntimeException('GitHub repository is not allowed.');
        }

        $url = self::API_ROOT . '/repos/' . $repository . '/releases?per_page=100&page=1';
        $releases = [];
        $firstEtag = null;
        $rateLimit = null;
        $remaining = null;
        $reset = null;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $headers = [
                'Accept'               => 'application/vnd.github+json',
                'User-Agent'           => 'Pelican-Deployment-Manager',
                'X-GitHub-Api-Version' => \Config\Github::API_VERSION,
            ];

            if ($page === 1 && $etag !== null && $etag !== '') {
                $headers['If-None-Match'] = $etag;
            }

            if ($this->apiToken !== null) {
                $headers['Authorization'] = 'Bearer ' . $this->apiToken;
            }

            try {
                $response = $this->http->get($url, [
                    'headers'         => $headers,
                    'connect_timeout' => 5,
                    'timeout'         => 15,
                    'http_errors'     => false,
                    'allow_redirects' => ['max' => 3, 'strict' => true],
                    'verify'          => true,
                ]);
            } catch (Throwable $exception) {
                throw new RuntimeException('GitHub API request failed.', previous: $exception);
            }

            $status = $response->getStatusCode();
            $currentEtag = $this->cleanHeader($response->getHeaderLine('ETag'));
            $firstEtag ??= $currentEtag;
            $rateLimit = $this->integerHeader($response->getHeaderLine('X-RateLimit-Limit')) ?? $rateLimit;
            $pageRemaining = $this->integerHeader($response->getHeaderLine('X-RateLimit-Remaining'));
            $remaining = $pageRemaining === null ? $remaining : ($remaining === null ? $pageRemaining : min($remaining, $pageRemaining));
            $reset = $this->integerHeader($response->getHeaderLine('X-RateLimit-Reset')) ?? $reset;
            $retryAfter = $this->integerHeader($response->getHeaderLine('Retry-After'));

            if ($status === 304 && $page === 1) {
                return new GitHubReleaseResponse(304, [], $firstEtag ?? $etag, $rateLimit, $remaining, $reset, $retryAfter);
            }

            if ($status !== 200) {
                return new GitHubReleaseResponse($status, [], $firstEtag ?? $etag, $rateLimit, $remaining, $reset, $retryAfter);
            }

            try {
                $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('GitHub returned invalid release JSON.', previous: $exception);
            }

            if (! is_array($decoded) || ! array_is_list($decoded)) {
                throw new RuntimeException('GitHub returned an invalid release collection.');
            }

            foreach ($decoded as $release) {
                if (is_array($release)) {
                    $releases[] = $release;
                }
            }

            $next = $this->nextPage($response->getHeaderLine('Link'), $repository);
            if ($next === null) {
                return new GitHubReleaseResponse(200, $releases, $firstEtag, $rateLimit, $remaining, $reset, $retryAfter);
            }

            $url = $next;
        }

        throw new RuntimeException('GitHub release pagination exceeded the safety limit.');
    }

    private function cleanHeader(string $value): ?string
    {
        $value = trim($value);

        return $value === '' || preg_match('/[\r\n]/', $value) === 1 ? null : mb_substr($value, 0, 255, 'UTF-8');
    }

    private function integerHeader(string $value): ?int
    {
        $value = trim($value);

        return preg_match('/^\d{1,12}$/', $value) === 1 ? (int) $value : null;
    }

    private function nextPage(string $linkHeader, string $repository): ?string
    {
        if (preg_match('/<([^>]+)>;\s*rel="next"/', $linkHeader, $matches) !== 1) {
            return null;
        }

        $url = $matches[1];
        $parts = parse_url($url);
        $expectedPath = '/repos/' . $repository . '/releases';

        if (($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? null) !== 'api.github.com' || ($parts['path'] ?? null) !== $expectedPath) {
            throw new RuntimeException('GitHub returned an unsafe pagination URL.');
        }

        return $url;
    }
}
