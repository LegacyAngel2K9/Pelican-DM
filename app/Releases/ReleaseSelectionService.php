<?php

declare(strict_types=1);

namespace App\Releases;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;

final class ReleaseSelectionService
{
    /**
     * @param list<array<string,mixed>> $releases
     * @return list<array{github_release_id:int,tag:string,version:string,name:?string,html_url:string,is_prerelease:int,is_draft:int,published_at:string,raw_metadata:string}>
     */
    public function published(array $releases, ?string $component = null): array
    {
        $published = [];

        foreach ($releases as $release) {
            $normalized = $this->normalize($release, $component);
            if ($normalized !== null) {
                $published[] = $normalized;
            }
        }

        usort($published, static function (array $left, array $right): int {
            $byPublished = strcmp($right['published_at'], $left['published_at']);

            return $byPublished !== 0 ? $byPublished : $right['github_release_id'] <=> $left['github_release_id'];
        });

        return $published;
    }

    /**
     * @param list<array{github_release_id:int,tag:string,version:string,name:?string,html_url:string,is_prerelease:int,is_draft:int,published_at:string,raw_metadata:string}> $published
     * @return array{github_release_id:int,tag:string,version:string,name:?string,html_url:string,is_prerelease:int,is_draft:int,published_at:string,raw_metadata:string}|null
     */
    public function latest(array $published): ?array
    {
        return $published[0] ?? null;
    }

    /** @param array<string,mixed> $release @return array{github_release_id:int,tag:string,version:string,name:?string,html_url:string,is_prerelease:int,is_draft:int,published_at:string,raw_metadata:string}|null */
    private function normalize(array $release, ?string $component): ?array
    {
        if ((bool) ($release['draft'] ?? true) || ! is_numeric($release['id'] ?? null)) {
            return null;
        }

        $githubId = (int) $release['id'];
        $tag = is_string($release['tag_name'] ?? null) ? trim($release['tag_name']) : '';
        $url = is_string($release['html_url'] ?? null) ? trim($release['html_url']) : '';
        $publishedAt = is_string($release['published_at'] ?? null) ? trim($release['published_at']) : '';

        if ($githubId <= 0 || $tag === '' || $publishedAt === '' || mb_strlen($tag, 'UTF-8') > 191 || ! $this->safeReleaseUrl($url, $component)) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $publishedAt) !== 1) {
            return null;
        }

        try {
            $published = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $publishedAt, new DateTimeZone('UTC'));
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($published === false || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                return null;
            }
            $raw = json_encode($release, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable | JsonException) {
            return null;
        }

        $name = is_string($release['name'] ?? null) ? trim($release['name']) : null;
        $name = $name === '' ? null : mb_substr($name, 0, 500, 'UTF-8');

        return [
            'github_release_id' => $githubId,
            'tag'               => $tag,
            'version'           => preg_replace('/^[vV](?=\d)/', '', $tag) ?? $tag,
            'name'              => $name,
            'html_url'          => $url,
            'is_prerelease'     => ($release['prerelease'] ?? false) === true ? 1 : 0,
            'is_draft'          => 0,
            'published_at'      => $published->format('Y-m-d H:i:s'),
            'raw_metadata'      => $raw,
        ];
    }

    private function safeReleaseUrl(string $url, ?string $component): bool
    {
        if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        $expectedPaths = $component === null
            ? ['/pelican/', '/pelican-dev/']
            : ['/pelican/' . $component . '/releases/', '/pelican-dev/' . $component . '/releases/'];
        $path = (string) ($parts['path'] ?? '');
        $allowedPath = false;
        foreach ($expectedPaths as $expectedPath) {
            if (str_starts_with($path, $expectedPath)) {
                $allowedPath = true;
                break;
            }
        }

        return ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'github.com'
            && $allowedPath;
    }
}
