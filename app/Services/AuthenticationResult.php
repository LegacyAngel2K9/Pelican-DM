<?php

declare(strict_types=1);

namespace App\Services;

final readonly class AuthenticationResult
{
    public function __construct(
        public bool $successful,
        public string $message,
        public ?int $userId = null,
        public bool $throttled = false,
    ) {
    }
}
