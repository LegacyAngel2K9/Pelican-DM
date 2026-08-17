<?php

declare(strict_types=1);

namespace App\Entities;

final readonly class SshCredentialMaterial
{
    public function __construct(
        public int $id,
        public string $username,
        public int $port,
        public SshAuthenticationType $authenticationType,
        public ?string $password,
        public ?string $privateKey,
        public ?string $privateKeyPassphrase,
    ) {
    }
}
