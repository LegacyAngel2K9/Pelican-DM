<?php

declare(strict_types=1);

namespace App\Entities;

final readonly class PreflightResult
{
    /** @param array<string, mixed> $observations */
    public function __construct(
        public string $runId,
        public string $status,
        public bool $supported,
        public string $os,
        public string $version,
        public array $observations,
        public ?string $message = null,
    ) {
    }
}
