<?php

declare(strict_types=1);

namespace App\Provisioning\SSH;

use App\Entities\SshCommandResult;
use App\Entities\SshCredentialMaterial;

interface SshSessionInterface
{
    public function publicHostKey(): string;

    public function authenticate(SshCredentialMaterial $credential): void;

    public function execute(string $command, ?int $timeoutSeconds = null): SshCommandResult;

    public function close(): void;
}
