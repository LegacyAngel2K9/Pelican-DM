<?php

declare(strict_types=1);

namespace App\Pelican\Api;

interface PelicanPanelApiClientInterface
{
    /**
     * @param array<string, int|string> $query
     * @param array<string, mixed>|null $json
     */
    public function request(
        string $baseUrl,
        string $apiKey,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
    ): PelicanPanelApiResponse;
}
