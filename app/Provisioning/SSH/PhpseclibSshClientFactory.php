<?php

declare(strict_types=1);

namespace App\Provisioning\SSH;

use App\Entities\SshConnectionException;
use phpseclib3\Net\SSH2;
use Throwable;

final class PhpseclibSshClientFactory implements SshClientFactoryInterface
{
    public function connect(string $host, int $port, int $timeoutSeconds = 10): SshSessionInterface
    {
        try {
            return new PhpseclibSshSession(new SSH2($host, $port, $timeoutSeconds));
        } catch (Throwable $exception) {
            throw new SshConnectionException('Could not establish an SSH connection to the target server.', previous: $exception);
        }
    }
}
