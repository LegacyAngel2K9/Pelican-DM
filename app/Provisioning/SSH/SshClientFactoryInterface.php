<?php

declare(strict_types=1);

namespace App\Provisioning\SSH;

interface SshClientFactoryInterface
{
    public function connect(string $host, int $port, int $timeoutSeconds = 10): SshSessionInterface;
}
