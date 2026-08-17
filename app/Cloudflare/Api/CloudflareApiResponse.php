<?php

declare(strict_types=1);

namespace App\Cloudflare\Api;

final readonly class CloudflareApiResponse
{
    /** @param array<string,string> $headers */
    public function __construct(public int $statusCode, public string $body, public array $headers = [])
    {
    }
}
