<?php

declare(strict_types=1);

namespace App\Releases;

final readonly class GitHubReleaseResponse
{
    /** @param list<array<string,mixed>> $releases */
    public function __construct(
        public int $statusCode,
        public array $releases,
        public ?string $etag,
        public ?int $rateLimit,
        public ?int $rateLimitRemaining,
        public ?int $rateLimitReset,
        public ?int $retryAfterSeconds,
    ) {
    }
}
