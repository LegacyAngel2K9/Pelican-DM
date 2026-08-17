<?php

declare(strict_types=1);

namespace App\Pelican\Api;

final readonly class PelicanPanelApiResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $statusCode,
        public string $body,
        public array $headers = [],
    ) {
    }
}
