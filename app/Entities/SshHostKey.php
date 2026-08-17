<?php

declare(strict_types=1);

namespace App\Entities;

final readonly class SshHostKey
{
    public function __construct(
        public string $algorithm,
        public string $fingerprintSha256,
        public string $publicKey,
    ) {
    }
}
